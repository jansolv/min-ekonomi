<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;

/**
 * Deterministisk pensionsuttagsprognos enligt minPensions modell (Zero AI Math, 100 % bcmath).
 *
 * Principer:
 *   1. Tillväxtfas (från innevarande månad till payout_start_month):
 *      r_m = (1 + r_år)^(1/12) - 1, K_{t+1} = K_t * (1 + r_m)
 *   2. Uttagsfas (fr.o.m. payout_start_month):
 *      - Förmånsbestämd (DEFINED_BENEFIT, eller fallback endast om kapital <= 0):
 *        fixed_monthly_payout_sek som basbelopp vid dagens månad, uppräknat månadsvis med (1 + r_m)
 *        (0,00 % ger helt fast belopp).
 *      - Tidsbegränsat (FIXED_YEARS, kapitalbaserat):
 *        Varje månad k = 1..N räknas kvarvarande kapital först upp med (1 + r_m),
 *        utbetalningen beräknas som K_före / återstående_månader (sista månaden = hela K_före),
 *        och kvarvarande kapital = max(0, K_före - utbetalning) så saldot landar exakt på 0,00 kr.
 *      - Livsvarigt (LIFETIME, kapitalbaserat — delningstalsmodell):
 *        D = divisor_override (om satt) annars (1 - (1 + r_p)^-22) / r_p (eller 22 om r_p = 0)
 *        Första uttagsmånaden: P_1 = K_före / (D * 12).
 *        Efterföljande månader: både kvarvarande kapital och månadsutbetalningen räknas upp med (1 + r_m),
 *        och spårat kapital bottnar på 0,00 kr medan den livsvariga utbetalningen fortsätter.
 */
final class PensionPayoutProjectionService
{
    public const VALID_CATEGORIES = ['PUBLIC', 'OCCUPATIONAL', 'PRIVATE'];
    public const VALID_SUBTYPES = ['INCOME_PENSION', 'PREMIUM_PENSION', 'DEFINED_BENEFIT', 'TRADITIONAL', 'FUND', 'DEPOT'];
    public const VALID_DURATIONS = ['FIXED_YEARS', 'LIFETIME'];
    private const WORK_SCALE = 12;
    private const DEFAULT_REMAINING_YEARS = 22;

    private PDO $pdo;
    private AccountVisibilityService $visibility;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->visibility = new AccountVisibilityService($this->pdo);
    }

    /**
     * Sparar eller uppdaterar manuell uttags- och avkastningsplan för ett eget pensionskonto.
     * Endast ägaren får ändra planen (strikt AccountVisibilityService::canManageAccount).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveAccountPlan(TenantContext $ctx, int $accountId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        if ($accountId <= 0) {
            throw new InvalidArgumentException('Ogiltigt pensionskonto-ID.');
        }

        if (!CorporateActionEngine::hasTable($this->pdo, 'pension_account_plans')) {
            throw new RuntimeException('Tabellen pension_account_plans saknas. Kör migreringen 2026_12_31_pension_minpension_payout_plan.sql.', 500);
        }

        $aStmt = $this->pdo->prepare(
            'SELECT id, account_category, owner_user_id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1'
        );
        $aStmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $acc = $aStmt->fetch();
        if (!is_array($acc)) {
            throw new RuntimeException('Pensionskontot hittades inte.', 404);
        }
        if (strtoupper((string) $acc['account_category']) !== 'PENSION') {
            throw new InvalidArgumentException('Uttagsplan kan endast anges för pensionskonton (PENSION).');
        }
        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Endast kontots ägare får ändra uttagsplanen.', 403);
        }

        $category = strtoupper(trim((string) ($input['pension_category'] ?? 'OCCUPATIONAL')));
        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('Ogiltig pensionskategori (PUBLIC, OCCUPATIONAL eller PRIVATE).');
        }

        $subtype = strtoupper(trim((string) ($input['pension_subtype'] ?? 'FUND')));
        if (!in_array($subtype, self::VALID_SUBTYPES, true)) {
            throw new InvalidArgumentException('Ogiltig pensionssubtyp.');
        }

        $defaultRet = $subtype === 'INCOME_PENSION' ? '1.60' : '2.10';
        $retRaw = array_key_exists('expected_annual_return_pct', $input) && $input['expected_annual_return_pct'] !== '' && $input['expected_annual_return_pct'] !== null
            ? (string) $input['expected_annual_return_pct']
            : $defaultRet;
        $returnPct = DecimalMath::normalize($retRaw, 2);
        if (DecimalMath::compare($returnPct, '-10.00', 2) < 0 || DecimalMath::compare($returnPct, '25.00', 2) > 0) {
            throw new InvalidArgumentException('Förväntad årlig avkastning måste vara mellan −10,00 % och 25,00 %.');
        }

        $startMonthRaw = trim((string) ($input['payout_start_month'] ?? ''));
        $payoutStartMonth = null;
        if ($startMonthRaw !== '') {
            if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $startMonthRaw) !== 1) {
                throw new InvalidArgumentException('Uttagsstart måste ha formatet YYYY-MM (t.ex. 2028-06).');
            }
            $payoutStartMonth = $startMonthRaw;
        }

        $durationType = strtoupper(trim((string) ($input['payout_duration_type'] ?? 'LIFETIME')));
        if (!in_array($durationType, self::VALID_DURATIONS, true)) {
            throw new InvalidArgumentException('Ogiltig uttagslängd (FIXED_YEARS eller LIFETIME).');
        }

        $durationYears = null;
        if ($durationType === 'FIXED_YEARS') {
            $dyRaw = $input['payout_duration_years'] ?? null;
            if ($dyRaw === null || $dyRaw === '' || !is_numeric($dyRaw)) {
                throw new InvalidArgumentException('Ange antal uttagsår (1–60) för tidsbegränsat uttag.');
            }
            $dy = (int) $dyRaw;
            if ($dy < 1 || $dy > 60) {
                throw new InvalidArgumentException('Antal uttagsår måste vara mellan 1 och 60.');
            }
            $durationYears = $dy;
        }

        $divisorOverride = null;
        if (array_key_exists('divisor_override', $input) && $input['divisor_override'] !== null && trim((string) $input['divisor_override']) !== '') {
            $divisorOverride = DecimalMath::normalize((string) $input['divisor_override'], 2);
            if (DecimalMath::compare($divisorOverride, '1.00', 2) < 0 || DecimalMath::compare($divisorOverride, '60.00', 2) > 0) {
                throw new InvalidArgumentException('Manuellt delningstal måste vara mellan 1,00 och 60,00.');
            }
        }

        $fixedMonthly = null;
        if (array_key_exists('fixed_monthly_payout_sek', $input) && $input['fixed_monthly_payout_sek'] !== null && trim((string) $input['fixed_monthly_payout_sek']) !== '') {
            $fixedMonthly = DecimalMath::normalize((string) $input['fixed_monthly_payout_sek'], 2);
            if (DecimalMath::compare($fixedMonthly, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Fast månadsbelopp kan inte vara negativt.');
            }
        }

        $chk = $this->pdo->prepare('SELECT account_id FROM pension_account_plans WHERE account_id = :aid LIMIT 1');
        $chk->execute([':aid' => $accountId]);
        $exists = $chk->fetchColumn() !== false;

        if ($exists) {
            $this->pdo->prepare(
                'UPDATE pension_account_plans
                 SET pension_category = :cat,
                     pension_subtype = :sub,
                     expected_annual_return_pct = :ret,
                     payout_start_month = :start_m,
                     payout_duration_type = :dur_type,
                     payout_duration_years = :dur_yrs,
                     divisor_override = :div_ov,
                     fixed_monthly_payout_sek = :fixed_pmt
                 WHERE account_id = :aid AND family_id = :fid'
            )->execute([
                ':cat'       => $category,
                ':sub'       => $subtype,
                ':ret'       => $returnPct,
                ':start_m'   => $payoutStartMonth,
                ':dur_type'  => $durationType,
                ':dur_yrs'   => $durationYears,
                ':div_ov'    => $divisorOverride,
                ':fixed_pmt' => $fixedMonthly,
                ':aid'       => $accountId,
                ':fid'       => $familyId,
            ]);
        } else {
            $this->pdo->prepare(
                'INSERT INTO pension_account_plans (
                    account_id, family_id, pension_category, pension_subtype,
                    expected_annual_return_pct, payout_start_month,
                    payout_duration_type, payout_duration_years,
                    divisor_override, fixed_monthly_payout_sek
                 ) VALUES (
                    :aid, :fid, :cat, :sub,
                    :ret, :start_m,
                    :dur_type, :dur_yrs,
                    :div_ov, :fixed_pmt
                 )'
            )->execute([
                ':aid'       => $accountId,
                ':fid'       => $familyId,
                ':cat'       => $category,
                ':sub'       => $subtype,
                ':ret'       => $returnPct,
                ':start_m'   => $payoutStartMonth,
                ':dur_type'  => $durationType,
                ':dur_yrs'   => $durationYears,
                ':div_ov'    => $divisorOverride,
                ':fixed_pmt' => $fixedMonthly,
            ]);
        }

        if (CorporateActionEngine::hasTable($this->pdo, 'audit_logs')) {
            try {
                Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_ACCOUNT_PLAN_UPDATED', 'account', (string) $accountId, [
                    'pension_category'           => $category,
                    'pension_subtype'            => $subtype,
                    'expected_annual_return_pct' => $returnPct,
                    'payout_start_month'         => $payoutStartMonth,
                    'payout_duration_type'       => $durationType,
                    'payout_duration_years'      => $durationYears,
                    'divisor_override'           => $divisorOverride,
                    'fixed_monthly_payout_sek'   => $fixedMonthly,
                ]);
            } catch (\Throwable) {
            }
        }

        return [
            'account_id'                 => $accountId,
            'pension_category'           => $category,
            'pension_subtype'            => $subtype,
            'expected_annual_return_pct' => $returnPct,
            'payout_start_month'         => $payoutStartMonth,
            'payout_duration_type'       => $durationType,
            'payout_duration_years'      => $durationYears,
            'divisor_override'           => $divisorOverride,
            'fixed_monthly_payout_sek'   => $fixedMonthly,
        ];
    }

    /**
     * Beräknar komplett uttagsprognos för alla synliga pensionskonton (strikt AccountVisibilityService).
     *
     * @return array<string, mixed>
     */
    public function getProjection(
        int $familyId,
        int $userId,
        ?int $fromYear = null,
        ?int $toYear = null,
        ?int $ownerUserId = null,
        ?string $asOfYm = null
    ): array {
        $overview = (new PensionOverviewService($this->pdo))->getCurrentAccountBalances($familyId, $userId, $ownerUserId);
        $accounts = is_array($overview['accounts'] ?? null) ? $overview['accounts'] : [];
        $currentYm = ($asOfYm !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $asOfYm) === 1)
            ? $asOfYm
            : date('Y-m');
        $currentIdx = $this->ymToIndex($currentYm);

        $prepared = [];
        $unplanned = [];
        $earliestStartYear = null;
        /** @var array<string, string> $monthlyRateCache */
        $monthlyRateCache = [];
        /** @var array<string, string> $monthlyFactorCache */
        $monthlyFactorCache = [];
        /** @var array<string, string> $divisorCache */
        $divisorCache = [];

        // Steg 1: Extrahera & normalisera samtliga synliga pensionskonton samt hitta tidigaste uttagsår
        foreach ($accounts as $acc) {
            $aid = (int) $acc['id'];
            $cat = strtoupper((string) ($acc['pension_category'] ?? 'OCCUPATIONAL'));
            if (!in_array($cat, self::VALID_CATEGORIES, true)) {
                $cat = 'OCCUPATIONAL';
            }
            $sub = strtoupper((string) ($acc['pension_subtype'] ?? (!empty($acc['is_securities_account']) ? 'FUND' : 'TRADITIONAL')));
            if (!in_array($sub, self::VALID_SUBTYPES, true)) {
                $sub = 'FUND';
            }
            $defaultRet = $sub === 'INCOME_PENSION' ? '1.60' : '2.10';
            $returnPct = DecimalMath::normalize((string) ($acc['expected_annual_return_pct'] ?? $defaultRet), 2);
            $startYm = isset($acc['payout_start_month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $acc['payout_start_month']) === 1
                ? (string) $acc['payout_start_month']
                : null;
            $durType = strtoupper((string) ($acc['payout_duration_type'] ?? 'LIFETIME')) === 'FIXED_YEARS'
                ? 'FIXED_YEARS'
                : 'LIFETIME';
            $durYears = ($durType === 'FIXED_YEARS' && isset($acc['payout_duration_years']) && (int) $acc['payout_duration_years'] > 0)
                ? (int) $acc['payout_duration_years']
                : null;
            if ($durType === 'FIXED_YEARS' && $durYears === null) {
                $durType = 'LIFETIME';
            }
            $divOverride = isset($acc['divisor_override']) && $acc['divisor_override'] !== null && $acc['divisor_override'] !== ''
                ? DecimalMath::normalize((string) $acc['divisor_override'], 2)
                : null;
            $fixedMonthly = isset($acc['fixed_monthly_payout_sek']) && $acc['fixed_monthly_payout_sek'] !== null && $acc['fixed_monthly_payout_sek'] !== ''
                ? DecimalMath::normalize((string) $acc['fixed_monthly_payout_sek'], 2)
                : null;
            $currentCapital = DecimalMath::normalize((string) ($acc['total_value_sek'] ?? '0.00'), 2);
            $hasPositiveCapital = DecimalMath::compare($currentCapital, '0.00', 2) > 0;
            $hasPositiveFixed = $fixedMonthly !== null && DecimalMath::compare($fixedMonthly, '0.00', 2) > 0;

            // Prioritetsregel:
            // - DEFINED_BENEFIT använder alltid fast/uppräknat månadsbelopp.
            // - Kapitalbaserade konton med kapital > 0 beräknas ALLTID från kapital + avkastning
            //   (fixed_monthly_payout_sek används endast som fallback om kapital <= 0).
            $usesDefinedBenefit = ($sub === 'DEFINED_BENEFIT') || (!$hasPositiveCapital && $hasPositiveFixed);

            if (!isset($monthlyRateCache[$returnPct])) {
                $rYear = DecimalMath::div($returnPct, '100', self::WORK_SCALE);
                $rM = $this->computeMonthlyRate($rYear);
                $monthlyRateCache[$returnPct] = $rM;
                $monthlyFactorCache[$returnPct] = bcadd('1', $rM, self::WORK_SCALE);
            }

            $startIdx = null;
            $endIdx = null;
            $payoutEndMonth = null;
            if ($startYm !== null) {
                $startYear = (int) substr($startYm, 0, 4);
                if ($earliestStartYear === null || $startYear < $earliestStartYear) {
                    $earliestStartYear = $startYear;
                }
                $startIdx = $this->ymToIndex($startYm);
                if ($durType === 'FIXED_YEARS' && $durYears !== null) {
                    $nMonths = max(1, $durYears * 12);
                    $endIdx = $startIdx + $nMonths - 1;
                    $payoutEndMonth = $this->indexToYm($endIdx);
                }
            }

            $effectiveDivisor = null;
            if (!$usesDefinedBenefit && $startIdx !== null && $durType === 'LIFETIME') {
                if ($divOverride !== null && DecimalMath::compare($divOverride, '0', 2) > 0) {
                    $effectiveDivisor = $divOverride;
                } else {
                    $rpPct = match ($sub) {
                        'INCOME_PENSION'  => '1.60',
                        'PREMIUM_PENSION' => '1.75',
                        default           => $this->clampReturnForDivisor($returnPct),
                    };
                    if (!isset($divisorCache[$rpPct])) {
                        $divisorCache[$rpPct] = $this->computeStandardDivisor($rpPct, self::DEFAULT_REMAINING_YEARS);
                    }
                    $effectiveDivisor = $divisorCache[$rpPct];
                }
            }

            $prepared[] = [
                'account_id'                 => $aid,
                'display_name'               => (string) $acc['display_name'],
                'institution'                => (string) $acc['institution'],
                'account_number_masked'      => $acc['account_number_masked'] ?? null,
                'owner_user_id'              => $acc['owner_user_id'] ?? null,
                'owner_name'                 => $acc['owner_name'] ?? null,
                'is_owner'                   => !empty($acc['is_owner']),
                'current_value_sek'          => $currentCapital,
                'current_capital_sek'        => $currentCapital,
                'pension_category'           => $cat,
                'pension_subtype'            => $sub,
                'expected_annual_return_pct' => $returnPct,
                'payout_start_month'         => $startYm,
                'payout_duration_type'       => $durType,
                'payout_duration_years'      => $durYears,
                'divisor_override'           => $divOverride,
                'fixed_monthly_payout_sek'   => $fixedMonthly,
                'uses_defined_benefit'       => $usesDefinedBenefit,
                'effective_divisor'          => $effectiveDivisor,
                'payout_end_month'           => $payoutEndMonth,
                'monthly_rate'               => $monthlyRateCache[$returnPct],
                'monthly_factor'             => $monthlyFactorCache[$returnPct],
                'start_idx'                  => $startIdx,
                'end_idx'                    => $endIdx,
            ];
        }

        $currentYear = (int) substr($currentYm, 0, 4);
        $resolvedFromYear = ($fromYear !== null && $fromYear >= 1990 && $fromYear <= 2120)
            ? $fromYear
            : ($earliestStartYear ?? $currentYear);
        $resolvedToYear = ($toYear !== null && $toYear >= $resolvedFromYear && $toYear <= 2130)
            ? $toYear
            : ($resolvedFromYear + 25);
        // Begränsa spannet till max 50 år för snabb rendering
        if ($resolvedToYear - $resolvedFromYear > 50) {
            $resolvedToYear = $resolvedFromYear + 50;
        }

        $windowStartIdx = $this->ymToIndex(sprintf('%04d-01', $resolvedFromYear));
        $windowEndIdx = $this->ymToIndex(sprintf('%04d-12', $resolvedToYear));

        // Förbered månads- och årssummerings-buckets för valt tidsfönster
        $monthlyBuckets = [];
        $yearlyRemainingCap = [];
        for ($yr = $resolvedFromYear; $yr <= $resolvedToYear; $yr++) {
            $yearlyRemainingCap[$yr] = '0.00';
            for ($m = 1; $m <= 12; $m++) {
                $idx = $this->ymToIndex(sprintf('%04d-%02d', $yr, $m));
                $monthlyBuckets[$idx] = [
                    'ym'           => sprintf('%04d-%02d', $yr, $m),
                    'year'         => $yr,
                    'month'        => $m,
                    'public'       => '0.00',
                    'occupational' => '0.00',
                    'private'      => '0.00',
                ];
            }
        }

        // Steg 2: Månadsvis simulering per konto med exakt uppräkning av kvarvarande kapital (bcmath)
        $accountsPlanOut = [];
        foreach ($prepared as $p) {
            $startIdx = $p['start_idx'];
            $endIdx = $p['end_idx'];
            $cat = $p['pension_category'];
            $monthlyFactor = $p['monthly_factor'];
            $hasGrowth = bccomp($p['monthly_rate'], '0', self::WORK_SCALE) !== 0;
            $simStartIdx = min($currentIdx, $windowStartIdx);
            $simEndIdx = $windowEndIdx;

            $projectedStartCapital = null;
            $projectedEndCapital = null;
            $estimatedInitialPayout = null;

            if ($p['uses_defined_benefit']) {
                // Förmånsbestämd pension (eller 0-kapital-fallback):
                // Räkna upp basbeloppet månadsvis med (1 + r_m) från dagens månad (0 % = helt fast).
                $basePmt = $p['fixed_monthly_payout_sek'] ?? '0.00';
                $runningPmt = bcadd($basePmt, '0', self::WORK_SCALE);
                $projectedStartCapital = $startIdx !== null ? '0.00' : null;
                $projectedEndCapital = '0.00';

                if ($startIdx !== null) {
                    $loopStart = max($currentIdx, $startIdx <= $currentIdx ? $startIdx : $currentIdx);
                    for ($idx = $loopStart; $idx <= $simEndIdx; $idx++) {
                        if ($idx > $currentIdx && $hasGrowth) {
                            $runningPmt = bcmul($runningPmt, $monthlyFactor, self::WORK_SCALE);
                        }
                        if ($idx < $startIdx) {
                            continue;
                        }
                        $isActive = ($endIdx === null || $idx <= $endIdx);
                        if (!$isActive) {
                            continue;
                        }
                        $pmtRounded = DecimalMath::round($runningPmt, 2);
                        if ($idx === $startIdx) {
                            $estimatedInitialPayout = $pmtRounded;
                        }
                        if ($idx >= $windowStartIdx && $idx <= $windowEndIdx) {
                            if ($cat === 'PUBLIC') {
                                $monthlyBuckets[$idx]['public'] = bcadd($monthlyBuckets[$idx]['public'], $pmtRounded, 2);
                            } elseif ($cat === 'PRIVATE') {
                                $monthlyBuckets[$idx]['private'] = bcadd($monthlyBuckets[$idx]['private'], $pmtRounded, 2);
                            } else {
                                $monthlyBuckets[$idx]['occupational'] = bcadd($monthlyBuckets[$idx]['occupational'], $pmtRounded, 2);
                            }
                        }
                    }

                    // Om uttaget startar efter fönstrets slut: beräkna initial månadsutbetalning vid start
                    if ($startIdx > $simEndIdx) {
                        $monthsFromNow = max(0, $startIdx - $currentIdx);
                        if ($monthsFromNow > 0 && $hasGrowth) {
                            $factorToStart = $this->bcPowInt($monthlyFactor, $monthsFromNow, self::WORK_SCALE);
                            $estimatedInitialPayout = DecimalMath::round(bcmul($basePmt, $factorToStart, self::WORK_SCALE), 2);
                        } else {
                            $estimatedInitialPayout = DecimalMath::round($basePmt, 2);
                        }
                    } elseif ($estimatedInitialPayout === null) {
                        $estimatedInitialPayout = DecimalMath::round($basePmt, 2);
                    }
                }
            } else {
                // Kapitalbaserat konto (FUND, TRADITIONAL, PUBLIC, DEPOT m.fl.)
                $remCap = bcadd($p['current_capital_sek'], '0', self::WORK_SCALE);
                $lifetimePmtExact = null;
                $divisorMonths = ($p['effective_divisor'] !== null && DecimalMath::compare($p['effective_divisor'], '0', 4) > 0)
                    ? bcmul($p['effective_divisor'], '12', self::WORK_SCALE)
                    : null;

                if ($startIdx !== null && $startIdx <= $currentIdx) {
                    $projectedStartCapital = DecimalMath::round($remCap, 2);
                }

                $loopStart = max($currentIdx, $simStartIdx);
                for ($idx = $loopStart; $idx <= $simEndIdx; $idx++) {
                    $pmtRounded = '0.00';

                    if ($startIdx === null) {
                        // Oplanerat kapitalkonto: räkna enbart upp kapitalet
                        if ($idx > $currentIdx && $hasGrowth && bccomp($remCap, '0', self::WORK_SCALE) > 0) {
                            $remCap = bcmul($remCap, $monthlyFactor, self::WORK_SCALE);
                        }
                    } elseif ($idx < $startIdx) {
                        // Tillväxtfas före uttagsstart (K_nu växer med (1 + r_m) varje månad fram till uttagsstart)
                        if ($hasGrowth && bccomp($remCap, '0', self::WORK_SCALE) > 0) {
                            $remCap = bcmul($remCap, $monthlyFactor, self::WORK_SCALE);
                        }
                        if ($idx === $startIdx - 1) {
                            $projectedStartCapital = DecimalMath::round($remCap, 2);
                        }
                    } else {
                        // Uttagsfas (idx >= startIdx)
                        if ($p['payout_duration_type'] === 'FIXED_YEARS' && $endIdx !== null) {
                            if ($idx <= $endIdx) {
                                $remainingMonths = $endIdx - $idx + 1;
                                $capBefore = $hasGrowth
                                    ? bcmul($remCap, $monthlyFactor, self::WORK_SCALE)
                                    : $remCap;
                                if ($remainingMonths === 1) {
                                    $pmtRounded = bccomp($capBefore, '0', self::WORK_SCALE) > 0
                                        ? DecimalMath::round($capBefore, 2)
                                        : '0.00';
                                    $remCap = '0.000000000000';
                                } else {
                                    $pmtExact = bccomp($capBefore, '0', self::WORK_SCALE) > 0
                                        ? bcdiv($capBefore, (string) $remainingMonths, self::WORK_SCALE)
                                        : '0.000000000000';
                                    $pmtRounded = DecimalMath::round($pmtExact, 2);
                                    $afterPmt = bcsub($capBefore, $pmtRounded, self::WORK_SCALE);
                                    $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                                }
                                if ($idx === $startIdx) {
                                    $estimatedInitialPayout = $pmtRounded;
                                }
                            } else {
                                $pmtRounded = '0.00';
                                $remCap = '0.000000000000';
                            }
                        } else {
                            // LIFETIME (delningstalsmodell med månatlig uppräkning av kvarvarande kapital & utbetalning)
                            $capBefore = ($hasGrowth && bccomp($remCap, '0', self::WORK_SCALE) > 0)
                                ? bcmul($remCap, $monthlyFactor, self::WORK_SCALE)
                                : $remCap;
                            if ($lifetimePmtExact === null) {
                                $lifetimePmtExact = ($divisorMonths !== null && bccomp($capBefore, '0', self::WORK_SCALE) > 0)
                                    ? bcdiv($capBefore, $divisorMonths, self::WORK_SCALE)
                                    : '0.000000000000';
                                $pmtRounded = DecimalMath::round($lifetimePmtExact, 2);
                                $estimatedInitialPayout = $pmtRounded;
                            } else {
                                if ($hasGrowth) {
                                    $lifetimePmtExact = bcmul($lifetimePmtExact, $monthlyFactor, self::WORK_SCALE);
                                }
                                $pmtRounded = DecimalMath::round($lifetimePmtExact, 2);
                            }
                            $afterPmt = bcsub($capBefore, $pmtRounded, self::WORK_SCALE);
                            $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                        }
                    }

                    if ($idx >= $windowStartIdx && $idx <= $windowEndIdx) {
                        if ($startIdx !== null && bccomp($pmtRounded, '0', 2) > 0) {
                            if ($cat === 'PUBLIC') {
                                $monthlyBuckets[$idx]['public'] = bcadd($monthlyBuckets[$idx]['public'], $pmtRounded, 2);
                            } elseif ($cat === 'PRIVATE') {
                                $monthlyBuckets[$idx]['private'] = bcadd($monthlyBuckets[$idx]['private'], $pmtRounded, 2);
                            } else {
                                $monthlyBuckets[$idx]['occupational'] = bcadd($monthlyBuckets[$idx]['occupational'], $pmtRounded, 2);
                            }
                        }
                        // Spara kvarvarande kapital vid december (årets slut)
                        if (($idx % 12) === 11) {
                            $yrKey = intdiv($idx, 12);
                            if (isset($yearlyRemainingCap[$yrKey])) {
                                $yearlyRemainingCap[$yrKey] = bcadd($yearlyRemainingCap[$yrKey], DecimalMath::round($remCap, 2), 2);
                            }
                        }
                        if ($idx === $windowEndIdx) {
                            $projectedEndCapital = DecimalMath::round($remCap, 2);
                        }
                    }
                }

                // Om uttaget startar efter fönstrets slut: räkna fram kapital vid uttagsstart & initial månadsutbetalning
                if ($startIdx !== null && $startIdx > $simEndIdx) {
                    $extraMonths = max(0, $startIdx - $simEndIdx - 1);
                    $k0Exact = $remCap;
                    if ($extraMonths > 0 && $hasGrowth && bccomp($k0Exact, '0', self::WORK_SCALE) > 0) {
                        $factor = $this->bcPowInt($monthlyFactor, $extraMonths, self::WORK_SCALE);
                        $k0Exact = bcmul($k0Exact, $factor, self::WORK_SCALE);
                    }
                    $projectedStartCapital = DecimalMath::round($k0Exact, 2);
                    $capAtFirst = ($hasGrowth && bccomp($k0Exact, '0', self::WORK_SCALE) > 0)
                        ? bcmul($k0Exact, $monthlyFactor, self::WORK_SCALE)
                        : $k0Exact;
                    if ($p['payout_duration_type'] === 'FIXED_YEARS' && $p['payout_duration_years'] !== null) {
                        $nMonths = max(1, ((int) $p['payout_duration_years']) * 12);
                        $estimatedInitialPayout = DecimalMath::round(bcdiv($capAtFirst, (string) $nMonths, self::WORK_SCALE), 2);
                    } elseif ($divisorMonths !== null && bccomp($capAtFirst, '0', self::WORK_SCALE) > 0) {
                        $estimatedInitialPayout = DecimalMath::round(bcdiv($capAtFirst, $divisorMonths, self::WORK_SCALE), 2);
                    } else {
                        $estimatedInitialPayout = '0.00';
                    }
                }

                if ($projectedEndCapital === null) {
                    $projectedEndCapital = DecimalMath::round($remCap, 2);
                }
            }

            $outItem = [
                'account_id'                     => $p['account_id'],
                'display_name'                   => $p['display_name'],
                'institution'                    => $p['institution'],
                'account_number_masked'          => $p['account_number_masked'],
                'owner_user_id'                  => $p['owner_user_id'],
                'owner_name'                     => $p['owner_name'],
                'is_owner'                       => $p['is_owner'],
                'current_value_sek'              => $p['current_value_sek'],
                'current_capital_sek'            => $p['current_capital_sek'],
                'pension_category'               => $p['pension_category'],
                'pension_subtype'                => $p['pension_subtype'],
                'expected_annual_return_pct'     => $p['expected_annual_return_pct'],
                'payout_start_month'             => $p['payout_start_month'],
                'payout_duration_type'           => $p['payout_duration_type'],
                'payout_duration_years'          => $p['payout_duration_years'],
                'divisor_override'               => $p['divisor_override'],
                'fixed_monthly_payout_sek'       => $p['fixed_monthly_payout_sek'],
                'projected_capital_at_start_sek' => $projectedStartCapital,
                'projected_start_capital_sek'    => $projectedStartCapital,
                'projected_end_capital_sek'      => $projectedEndCapital,
                'estimated_monthly_payout_sek'   => $estimatedInitialPayout,
                'effective_divisor'              => $p['effective_divisor'],
                'payout_end_month'               => $p['payout_end_month'],
            ];

            if ($startIdx === null) {
                $unplanned[] = $outItem;
            }
            $accountsPlanOut[] = $outItem;
        }

        // Bygg monthly_series & yearly_summary med remaining_capital_year_end_sek
        $monthlySeries = [];
        $yearlyAcc = [];
        foreach ($monthlyBuckets as $b) {
            $yr = $b['year'];
            if (!isset($yearlyAcc[$yr])) {
                $yearlyAcc[$yr] = [
                    'public'       => '0.00',
                    'occupational' => '0.00',
                    'private'      => '0.00',
                    'total'        => '0.00',
                    'months'       => 0,
                ];
            }
            $tot = bcadd(bcadd($b['public'], $b['occupational'], 2), $b['private'], 2);
            $monthlySeries[] = [
                'ym'               => $b['ym'],
                'year'             => $yr,
                'month'            => $b['month'],
                'public_sek'       => $b['public'],
                'occupational_sek' => $b['occupational'],
                'private_sek'      => $b['private'],
                'total_sek'        => $tot,
            ];
            $yearlyAcc[$yr]['public'] = bcadd($yearlyAcc[$yr]['public'], $b['public'], 2);
            $yearlyAcc[$yr]['occupational'] = bcadd($yearlyAcc[$yr]['occupational'], $b['occupational'], 2);
            $yearlyAcc[$yr]['private'] = bcadd($yearlyAcc[$yr]['private'], $b['private'], 2);
            $yearlyAcc[$yr]['total'] = bcadd($yearlyAcc[$yr]['total'], $tot, 2);
            $yearlyAcc[$yr]['months']++;
        }

        $yearlySummary = [];
        foreach ($yearlyAcc as $yr => $acc) {
            $mCount = max(1, (int) $acc['months']);
            $yearlySummary[] = [
                'year'                             => $yr,
                'annual_public_sek'                => $acc['public'],
                'annual_occupational_sek'          => $acc['occupational'],
                'annual_private_sek'               => $acc['private'],
                'annual_total_sek'                 => $acc['total'],
                'avg_monthly_public_sek'           => DecimalMath::div($acc['public'], (string) $mCount, 2),
                'avg_monthly_occupational_sek'     => DecimalMath::div($acc['occupational'], (string) $mCount, 2),
                'avg_monthly_private_sek'          => DecimalMath::div($acc['private'], (string) $mCount, 2),
                'avg_monthly_total_sek'            => DecimalMath::div($acc['total'], (string) $mCount, 2),
                'remaining_capital_year_end_sek'   => $yearlyRemainingCap[$yr] ?? '0.00',
            ];
        }

        return [
            'as_of_month'        => $currentYm,
            'from_year'          => $resolvedFromYear,
            'to_year'            => $resolvedToYear,
            'owners'             => $overview['owners'] ?? [],
            'monthly_series'     => $monthlySeries,
            'yearly_summary'     => $yearlySummary,
            'annual_summary'     => $yearlySummary,
            'accounts_plan'      => $accountsPlanOut,
            'accounts'           => $accountsPlanOut,
            'unplanned_accounts' => $unplanned,
        ];
    }

    /**
     * Beräknar standard-delningstal enligt Pensionsmyndigheten/minPensions princip:
     * D = (1 - (1 + r_p)^(-N)) / r_p  (eller N om r_p = 0)
     */
    public function computeStandardDivisor(string $annualRatePct, int $years = self::DEFAULT_REMAINING_YEARS): string
    {
        $r = DecimalMath::div($annualRatePct, '100', self::WORK_SCALE);
        if (bccomp($r, '0', self::WORK_SCALE) === 0) {
            return DecimalMath::round((string) $years, 2);
        }
        $onePlusR = bcadd('1', $r, self::WORK_SCALE);
        $powNeg = $this->bcPowInt($onePlusR, -$years, self::WORK_SCALE);
        $numer = bcsub('1', $powNeg, self::WORK_SCALE);
        return DecimalMath::round(bcdiv($numer, $r, self::WORK_SCALE), 2);
    }

    private function clampReturnForDivisor(string $returnPct): string
    {
        if (DecimalMath::compare($returnPct, '0.00', 2) < 0) {
            return '0.00';
        }
        if (DecimalMath::compare($returnPct, '5.00', 2) > 0) {
            return '5.00';
        }
        return $returnPct;
    }

    /**
     * Beräknar månatlig ränta r_m = (1 + r_år)^(1/12) - 1 med ren bcmath + Newton-Raphson.
     */
    private function computeMonthlyRate(string $annualRateDecimal): string
    {
        $base = bcadd('1', $annualRateDecimal, self::WORK_SCALE);
        if (bccomp($base, '0', self::WORK_SCALE) <= 0) {
            return '0.000000000000';
        }
        if (bccomp($annualRateDecimal, '0', self::WORK_SCALE) === 0) {
            return '0.000000000000';
        }
        $root12 = $this->bcNthRoot($base, 12, self::WORK_SCALE);
        return bcsub($root12, '1', self::WORK_SCALE);
    }

    /**
     * Exakt heltalspotens i bcmath (stöder både positiva och negativa exponenter).
     */
    private function bcPowInt(string $base, int $exp, int $scale = self::WORK_SCALE): string
    {
        if ($exp === 0) {
            return bcadd('1', '0', $scale);
        }
        $isNeg = $exp < 0;
        $n = abs($exp);
        $calcScale = $scale + 4;

        $result = bcadd('1', '0', $calcScale);
        $curr = bcadd($base, '0', $calcScale);

        while ($n > 0) {
            if (($n & 1) === 1) {
                $result = bcmul($result, $curr, $calcScale);
            }
            $n >>= 1;
            if ($n > 0) {
                $curr = bcmul($curr, $curr, $calcScale);
            }
        }

        if ($isNeg) {
            if (bccomp($result, '0', $calcScale) === 0) {
                return bcadd('0', '0', $scale);
            }
            return bcdiv('1', $result, $scale);
        }

        return bcadd($result, '0', $scale);
    }

    /**
     * Beräknar a^(1/n) med Newton-Raphson i ren bcmath (0 flyttalsfel).
     */
    private function bcNthRoot(string $a, int $n, int $scale = self::WORK_SCALE): string
    {
        if (bccomp($a, '1', $scale) === 0) {
            return bcadd('1', '0', $scale);
        }
        $calcScale = $scale + 6;
        $nStr = (string) $n;
        $nMinus1 = $n - 1;
        $nMinus1Str = (string) $nMinus1;

        // Startgissning nära 1 + (a - 1) / n (extremt snabb konvergens för räntor)
        $diff = bcsub($a, '1', $calcScale);
        $x = bcadd('1', bcdiv($diff, $nStr, $calcScale), $calcScale);
        if (bccomp($x, '0', $calcScale) <= 0) {
            $x = '1.000000000000';
        }

        $tol = '0.' . str_repeat('0', $scale + 1) . '1';
        for ($iter = 0; $iter < 40; $iter++) {
            $xPow = $this->bcPowInt($x, $nMinus1, $calcScale);
            if (bccomp($xPow, '0', $calcScale) === 0) {
                break;
            }
            $term1 = bcmul($nMinus1Str, $x, $calcScale);
            $term2 = bcdiv($a, $xPow, $calcScale);
            $xNext = bcdiv(bcadd($term1, $term2, $calcScale), $nStr, $calcScale);

            $delta = bcsub($xNext, $x, $calcScale);
            if (str_starts_with($delta, '-')) {
                $delta = substr($delta, 1);
            }
            $x = $xNext;
            if (bccomp($delta, $tol, $calcScale) <= 0) {
                break;
            }
        }

        return bcadd($x, '0', $scale);
    }

    private function ymToIndex(string $ym): int
    {
        $yr = (int) substr($ym, 0, 4);
        $mo = (int) substr($ym, 5, 2);
        return ($yr * 12) + ($mo - 1);
    }

    private function indexToYm(int $idx): string
    {
        $yr = intdiv($idx, 12);
        $mo = ($idx % 12) + 1;
        return sprintf('%04d-%02d', $yr, $mo);
    }
}
