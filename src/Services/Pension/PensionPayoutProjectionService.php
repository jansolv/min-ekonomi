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
 * Principer (i dagens penningvärde / real nettoavkastning):
 *   1. Framtida inbetalningar per konto (t.o.m. effective_contribution_end_month):
 *      - NONE: 0 kr/mån
 *      - PUBLIC_INCOME: 16 % × min(bruttolön × 12 × 0,93, 7,5 × IBB) / 12 (ingen 65-årsgräns)
 *      - PUBLIC_PPM: 2,5 % × min(bruttolön × 12 × 0,93, 7,5 × IBB) / 12 (ingen 65-årsgräns)
 *      - SALARY_PCT: min(bruttolön, 30 × IBB / 12) × (contribution_salary_pct / 100) (stopp vid min(sista arbetsmån, 65 år))
 *      - ITP1: 4,5 % upp till 7,5 IBB/12 + 30 % mellan 7,5 och 30 IBB/12 (stopp vid min(sista arbetsmån, 65 år))
 *      - FIXED_MONTHLY: contribution_monthly_sek
 *      - DEFINED_BENEFIT_TARGET: linjär interpolering mellan intjänad månadspension och målvärde vid 65 år
 *   2. Sparfas (månad för månad fram till payout_start_month):
 *      K_{t+1} = (K_t + inbetalning_t) × (1 + r_m)
 *   3. Uttagsfas (fr.o.m. payout_start_month, utan dubbelräkning av avkastning):
 *      - Förmånsbestämd (DEFINED_BENEFIT): fast real månadspension (ev. uppräknad om r_år > 0 %).
 *      - Tidsbegränsat (FIXED_YEARS): K_före = K × (1 + r_m), P = K_före / återstående_månader (sista = hela K_före).
 *      - Livsvarigt (LIFETIME):
 *        * Fond/Traditionell/Depå/Premiepension: rent livslängdsdelningstal (standard 22,00 eller eget val)
 *          + löpande månatlig uppräkning av kvarvarande kapital och utbetalning med (1 + r_m).
 *        * Inkomstpension: Pensionsmyndighetens delningstal inkl. 1,60 % förskottsränta (~17,71 vid 65 år,
 *          justerat efter uttagsålder, eller eget val). Med default 0,00 % real avkastning blir utbetalningen realt jämn.
 *   4. Skattefria uttag (`is_tax_free_payout = 1`):
 *      Separeras i `tax_free_payout_sek` och belastas aldrig av `estimated_tax_rate_pct`.
 */
final class PensionPayoutProjectionService
{
    public const VALID_CATEGORIES = ['PUBLIC', 'OCCUPATIONAL', 'PRIVATE'];
    public const VALID_SUBTYPES = ['INCOME_PENSION', 'PREMIUM_PENSION', 'DEFINED_BENEFIT', 'TRADITIONAL', 'FUND', 'DEPOT'];
    public const VALID_DURATIONS = ['FIXED_YEARS', 'LIFETIME'];
    public const VALID_CONTRIBUTION_MODES = [
        'NONE',
        'PUBLIC_INCOME',
        'PUBLIC_PPM',
        'SALARY_PCT',
        'ITP1',
        'FIXED_MONTHLY',
        'DEFINED_BENEFIT_TARGET',
    ];
    public const VALID_SCHEDULE_PCTS = [0, 25, 50, 75, 100];
    public const VALID_DISPLAY_MODES = ['REAL', 'NOMINAL'];
    public const DEFAULT_IBB_SEK = '86600.00';
    public const DEFAULT_INFLATION_RATE_PCT = '2.00';
    public const DEFAULT_SLR_RATE_PCT = '2.50';
    public const DEFAULT_MUNICIPAL_TAX_RATE_PCT = '32.40';
    public const DEFAULT_STATE_TAX_THRESHOLD_SEK = '643100.00';
    public const DEFAULT_PBB_SEK = '59600.00';

    /** @var array<int, string> Inkomstpensionens åldersbaserade delningstal inkl. 1,60 % förskottsränta */
    private const INCOME_PENSION_DIVISOR_ANCHORS = [
        60 => '20.90',
        62 => '19.70',
        65 => '17.80',
        67 => '16.50',
        70 => '14.50',
        75 => '11.40',
        80 => '8.60',
        85 => '6.20',
        90 => '4.50',
        95 => '4.00',
    ];

    /** @var array<int, string> Premiepensionens rena livslängdsdelningstal utan förskottsränta */
    private const PREMIUM_PENSION_DIVISOR_ANCHORS = [
        60 => '27.00',
        62 => '25.00',
        65 => '22.00',
        67 => '20.00',
        70 => '17.50',
        75 => '13.50',
        80 => '10.00',
        85 => '7.00',
        90 => '4.80',
        95 => '4.00',
    ];

    private const WORK_SCALE = 12;
    private const DEFAULT_REMAINING_YEARS = 22;
    private const MAX_SIM_MONTHS_AHEAD = 600;

    private ?PDO $injectedPdo;
    private AccountVisibilityService $visibility;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
        $this->visibility = new AccountVisibilityService($this->injectedPdo);
    }

    /**
     * Hämtar alltid en levande PDO-anslutning (SQLite-test-PDO behålls; MySQL via Database::ensureAlive()).
     */
    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Hämtar pensionsprofil för inloggad användare eller en familjemedlem som delat pensionskonton (läsbar).
     *
     * @return array<string, mixed>
     */
    public function getUserProfile(int $familyId, int $viewerUserId, ?int $targetOwnerUserId = null): array
    {
        $targetUid = ($targetOwnerUserId !== null && $targetOwnerUserId > 0) ? $targetOwnerUserId : $viewerUserId;
        $canEdit = ($targetUid === $viewerUserId);

        if (!$canEdit) {
            $allowed = $this->viewerCanSeeOwnerPension($familyId, $viewerUserId, $targetUid);
            if (!$allowed) {
                throw new RuntimeException('Åtkomst nekad. Du har ingen fullmakt att se denna användares pensionsprofil.', 403);
            }
        }

        $row = null;
        if (CorporateActionEngine::hasTable($this->db(), 'pension_user_profiles')) {
            $hasMacro = $this->hasProfileMacroColumns();
            $macroSelect = $hasMacro
                ? ', display_mode, inflation_rate_pct, slr_rate_pct, target_retirement_age, municipal_tax_rate_pct, state_tax_threshold_sek, pbb_sek'
                : '';
            $stmt = $this->db()->prepare(
                "SELECT user_id, birth_month, monthly_gross_salary_sek, work_end_month, ibb_sek, estimated_tax_rate_pct{$macroSelect}, updated_at
                 FROM pension_user_profiles
                 WHERE family_id = :fid AND user_id = :uid
                 LIMIT 1"
            );
            $stmt->execute([':fid' => $familyId, ':uid' => $targetUid]);
            $fetched = $stmt->fetch();
            if (is_array($fetched)) {
                $row = $fetched;
            }
        }

        return $this->formatProfileRow($targetUid, $row, $canEdit);
    }

    /**
     * Sparar inloggad användares egen pensionsprofil (endast egen profil får ändras).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveUserProfile(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();

        // Fail-closed: man får aldrig ändra en annan familjemedlems profil
        foreach (['owner_user_id', 'user_id'] as $ownerKey) {
            if (array_key_exists($ownerKey, $input) && $input[$ownerKey] !== null && $input[$ownerKey] !== '') {
                if ((int) $input[$ownerKey] !== $ctx->userId) {
                    throw new RuntimeException('Åtkomst nekad. Du kan endast ändra din egen pensionsprofil.', 403);
                }
            }
        }

        if (!CorporateActionEngine::hasTable($this->db(), 'pension_user_profiles')) {
            throw new RuntimeException(
                'Tabellen pension_user_profiles saknas. Kör migreringen 2027_01_01_pension_profile_contributions_taxfree.sql.',
                500
            );
        }

        $birthMonth = $this->parseOptionalYearMonth($input['birth_month'] ?? null, 'Födelsemånad');
        if ($birthMonth !== null) {
            $by = (int) substr($birthMonth, 0, 4);
            if ($by < 1920 || $by > 2025) {
                throw new InvalidArgumentException('Födelsemånad måste ha ett årtal mellan 1920 och 2025.');
            }
        }

        $salarySek = null;
        if (array_key_exists('monthly_gross_salary_sek', $input) && $input['monthly_gross_salary_sek'] !== null && trim((string) $input['monthly_gross_salary_sek']) !== '') {
            $salarySek = DecimalMath::normalize((string) $input['monthly_gross_salary_sek'], 2);
            if (DecimalMath::compare($salarySek, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Bruttolön per månad kan inte vara negativ.');
            }
        }

        $workEndMonth = $this->parseOptionalYearMonth($input['work_end_month'] ?? null, 'Sista arbetsmånad');

        $ibbRaw = array_key_exists('ibb_sek', $input) && $input['ibb_sek'] !== null && trim((string) $input['ibb_sek']) !== ''
            ? (string) $input['ibb_sek']
            : self::DEFAULT_IBB_SEK;
        $ibbSek = DecimalMath::normalize($ibbRaw, 2);
        if (DecimalMath::compare($ibbSek, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Inkomstbasbelopp (IBB) måste vara större än 0 kr.');
        }

        $taxRatePct = null;
        if (array_key_exists('estimated_tax_rate_pct', $input) && $input['estimated_tax_rate_pct'] !== null && trim((string) $input['estimated_tax_rate_pct']) !== '') {
            $taxRatePct = DecimalMath::normalize((string) $input['estimated_tax_rate_pct'], 2);
            if (DecimalMath::compare($taxRatePct, '0.00', 2) < 0 || DecimalMath::compare($taxRatePct, '80.00', 2) > 0) {
                throw new InvalidArgumentException('Uppskattad skattesats måste vara mellan 0,00 % och 80,00 %.');
            }
        }

        // Makro- & skatteparametrar (v2.23.0)
        $displayMode = strtoupper(trim((string) ($input['display_mode'] ?? 'REAL')));
        if ($displayMode === '') {
            $displayMode = 'REAL';
        }
        if (!in_array($displayMode, self::VALID_DISPLAY_MODES, true)) {
            throw new InvalidArgumentException('Ogiltigt visningsläge (REAL eller NOMINAL).');
        }

        $inflRaw = array_key_exists('inflation_rate_pct', $input) && $input['inflation_rate_pct'] !== null && trim((string) $input['inflation_rate_pct']) !== ''
            ? (string) $input['inflation_rate_pct']
            : self::DEFAULT_INFLATION_RATE_PCT;
        $inflationRatePct = DecimalMath::normalize($inflRaw, 2);
        if (DecimalMath::compare($inflationRatePct, '0.00', 2) < 0 || DecimalMath::compare($inflationRatePct, '15.00', 2) > 0) {
            throw new InvalidArgumentException('Inflation måste vara mellan 0,00 % och 15,00 %.');
        }

        $slrRaw = array_key_exists('slr_rate_pct', $input) && $input['slr_rate_pct'] !== null && trim((string) $input['slr_rate_pct']) !== ''
            ? (string) $input['slr_rate_pct']
            : self::DEFAULT_SLR_RATE_PCT;
        $slrRatePct = DecimalMath::normalize($slrRaw, 2);
        if (DecimalMath::compare($slrRatePct, '0.00', 2) < 0 || DecimalMath::compare($slrRatePct, '15.00', 2) > 0) {
            throw new InvalidArgumentException('Statslåneränta (SLR) måste vara mellan 0,00 % och 15,00 %.');
        }

        $targetAge = null;
        if (array_key_exists('target_retirement_age', $input) && $input['target_retirement_age'] !== null && trim((string) $input['target_retirement_age']) !== '') {
            if (!is_numeric($input['target_retirement_age'])) {
                throw new InvalidArgumentException('Riktålder måste vara ett heltal mellan 60 och 75.');
            }
            $ta = (int) $input['target_retirement_age'];
            if ($ta < 60 || $ta > 75) {
                throw new InvalidArgumentException('Riktålder måste vara mellan 60 och 75 år.');
            }
            $targetAge = $ta;
        }

        $munRaw = array_key_exists('municipal_tax_rate_pct', $input) && $input['municipal_tax_rate_pct'] !== null && trim((string) $input['municipal_tax_rate_pct']) !== ''
            ? (string) $input['municipal_tax_rate_pct']
            : self::DEFAULT_MUNICIPAL_TAX_RATE_PCT;
        $municipalTaxPct = DecimalMath::normalize($munRaw, 2);
        if (DecimalMath::compare($municipalTaxPct, '15.00', 2) < 0 || DecimalMath::compare($municipalTaxPct, '45.00', 2) > 0) {
            throw new InvalidArgumentException('Kommunalskatt måste vara mellan 15,00 % och 45,00 %.');
        }

        $thrRaw = array_key_exists('state_tax_threshold_sek', $input) && $input['state_tax_threshold_sek'] !== null && trim((string) $input['state_tax_threshold_sek']) !== ''
            ? (string) $input['state_tax_threshold_sek']
            : self::DEFAULT_STATE_TAX_THRESHOLD_SEK;
        $stateTaxThreshold = DecimalMath::normalize($thrRaw, 2);
        if (DecimalMath::compare($stateTaxThreshold, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Skiktgräns för statlig inkomstskatt måste vara större än 0 kr.');
        }

        $pbbRaw = array_key_exists('pbb_sek', $input) && $input['pbb_sek'] !== null && trim((string) $input['pbb_sek']) !== ''
            ? (string) $input['pbb_sek']
            : self::DEFAULT_PBB_SEK;
        $pbbSek = DecimalMath::normalize($pbbRaw, 2);
        if (DecimalMath::compare($pbbSek, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Prisbasbelopp (PBB) måste vara större än 0 kr.');
        }

        $hasMacro = $this->hasProfileMacroColumns();
        $chk = $this->db()->prepare(
            'SELECT id FROM pension_user_profiles WHERE family_id = :fid AND user_id = :uid LIMIT 1'
        );
        $chk->execute([':fid' => $familyId, ':uid' => $ctx->userId]);
        $existingId = $chk->fetchColumn();

        if ($existingId !== false) {
            if ($hasMacro) {
                $this->db()->prepare(
                    'UPDATE pension_user_profiles
                     SET birth_month = :bmonth,
                         monthly_gross_salary_sek = :salary,
                         work_end_month = :wend,
                         ibb_sek = :ibb,
                         estimated_tax_rate_pct = :tax,
                         display_mode = :dmode,
                         inflation_rate_pct = :infl,
                         slr_rate_pct = :slr,
                         target_retirement_age = :tage,
                         municipal_tax_rate_pct = :mtax,
                         state_tax_threshold_sek = :sthr,
                         pbb_sek = :pbb
                     WHERE id = :id AND family_id = :fid AND user_id = :uid'
                )->execute([
                    ':bmonth' => $birthMonth,
                    ':salary' => $salarySek,
                    ':wend'   => $workEndMonth,
                    ':ibb'    => $ibbSek,
                    ':tax'    => $taxRatePct,
                    ':dmode'  => $displayMode,
                    ':infl'   => $inflationRatePct,
                    ':slr'    => $slrRatePct,
                    ':tage'   => $targetAge,
                    ':mtax'   => $municipalTaxPct,
                    ':sthr'   => $stateTaxThreshold,
                    ':pbb'    => $pbbSek,
                    ':id'     => (int) $existingId,
                    ':fid'    => $familyId,
                    ':uid'    => $ctx->userId,
                ]);
            } else {
                $this->db()->prepare(
                    'UPDATE pension_user_profiles
                     SET birth_month = :bmonth,
                         monthly_gross_salary_sek = :salary,
                         work_end_month = :wend,
                         ibb_sek = :ibb,
                         estimated_tax_rate_pct = :tax
                     WHERE id = :id AND family_id = :fid AND user_id = :uid'
                )->execute([
                    ':bmonth' => $birthMonth,
                    ':salary' => $salarySek,
                    ':wend'   => $workEndMonth,
                    ':ibb'    => $ibbSek,
                    ':tax'    => $taxRatePct,
                    ':id'     => (int) $existingId,
                    ':fid'    => $familyId,
                    ':uid'    => $ctx->userId,
                ]);
            }
        } else {
            if ($hasMacro) {
                $this->db()->prepare(
                    'INSERT INTO pension_user_profiles (
                        family_id, user_id, birth_month, monthly_gross_salary_sek,
                        work_end_month, ibb_sek, estimated_tax_rate_pct,
                        display_mode, inflation_rate_pct, slr_rate_pct,
                        target_retirement_age, municipal_tax_rate_pct,
                        state_tax_threshold_sek, pbb_sek
                     ) VALUES (
                        :fid, :uid, :bmonth, :salary,
                        :wend, :ibb, :tax,
                        :dmode, :infl, :slr,
                        :tage, :mtax,
                        :sthr, :pbb
                     )'
                )->execute([
                    ':fid'    => $familyId,
                    ':uid'    => $ctx->userId,
                    ':bmonth' => $birthMonth,
                    ':salary' => $salarySek,
                    ':wend'   => $workEndMonth,
                    ':ibb'    => $ibbSek,
                    ':tax'    => $taxRatePct,
                    ':dmode'  => $displayMode,
                    ':infl'   => $inflationRatePct,
                    ':slr'    => $slrRatePct,
                    ':tage'   => $targetAge,
                    ':mtax'   => $municipalTaxPct,
                    ':sthr'   => $stateTaxThreshold,
                    ':pbb'    => $pbbSek,
                ]);
            } else {
                $this->db()->prepare(
                    'INSERT INTO pension_user_profiles (
                        family_id, user_id, birth_month, monthly_gross_salary_sek,
                        work_end_month, ibb_sek, estimated_tax_rate_pct
                     ) VALUES (
                        :fid, :uid, :bmonth, :salary,
                        :wend, :ibb, :tax
                     )'
                )->execute([
                    ':fid'    => $familyId,
                    ':uid'    => $ctx->userId,
                    ':bmonth' => $birthMonth,
                    ':salary' => $salarySek,
                    ':wend'   => $workEndMonth,
                    ':ibb'    => $ibbSek,
                    ':tax'    => $taxRatePct,
                ]);
            }
        }

        if (CorporateActionEngine::hasTable($this->db(), 'audit_logs')) {
            try {
                Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_USER_PROFILE_UPDATED', 'pension_user_profile', (string) $ctx->userId, [
                    'birth_month'              => $birthMonth,
                    'monthly_gross_salary_sek' => $salarySek,
                    'work_end_month'           => $workEndMonth,
                    'ibb_sek'                  => $ibbSek,
                    'estimated_tax_rate_pct'   => $taxRatePct,
                    'display_mode'             => $displayMode,
                    'inflation_rate_pct'       => $inflationRatePct,
                    'slr_rate_pct'             => $slrRatePct,
                    'target_retirement_age'    => $targetAge,
                    'municipal_tax_rate_pct'   => $municipalTaxPct,
                    'state_tax_threshold_sek'  => $stateTaxThreshold,
                    'pbb_sek'                  => $pbbSek,
                ]);
            } catch (\Throwable) {
            }
        }

        $resolvedTargetAge = (new SwedishPensionTaxService())->resolveTargetAge($birthMonth, $targetAge);

        return [
            'user_id'                       => $ctx->userId,
            'birth_month'                   => $birthMonth,
            'monthly_gross_salary_sek'      => $salarySek,
            'work_end_month'                => $workEndMonth,
            'ibb_sek'                       => $ibbSek,
            'estimated_tax_rate_pct'        => $taxRatePct,
            'display_mode'                  => $displayMode,
            'inflation_rate_pct'            => $inflationRatePct,
            'slr_rate_pct'                  => $slrRatePct,
            'target_retirement_age'         => $targetAge,
            'resolved_target_retirement_age' => $resolvedTargetAge,
            'municipal_tax_rate_pct'        => $municipalTaxPct,
            'state_tax_threshold_sek'       => $stateTaxThreshold,
            'pbb_sek'                       => $pbbSek,
            'has_saved_profile'             => true,
            'can_edit'                      => true,
        ];
    }

    /**
     * Sparar eller uppdaterar manuell uttags-, avkastnings- och inbetalningsplan för ett eget pensionskonto.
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

        if (!CorporateActionEngine::hasTable($this->db(), 'pension_account_plans')) {
            throw new RuntimeException('Tabellen pension_account_plans saknas. Kör migreringen 2026_12_31_pension_minpension_payout_plan.sql.', 500);
        }

        $aStmt = $this->db()->prepare(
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

        $defaultRet = $subtype === 'INCOME_PENSION' ? '0.00' : '2.10';
        $retRaw = array_key_exists('expected_annual_return_pct', $input) && $input['expected_annual_return_pct'] !== '' && $input['expected_annual_return_pct'] !== null
            ? (string) $input['expected_annual_return_pct']
            : $defaultRet;
        $returnPct = DecimalMath::normalize($retRaw, 2);
        if (DecimalMath::compare($returnPct, '-10.00', 2) < 0 || DecimalMath::compare($returnPct, '25.00', 2) > 0) {
            throw new InvalidArgumentException('Förväntad årlig avkastning måste vara mellan −10,00 % och 25,00 %.');
        }

        $payoutStartMonth = $this->parseOptionalYearMonth($input['payout_start_month'] ?? null, 'Uttagsstart');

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

        $divRaw = null;
        if (array_key_exists('divisor_override', $input)) {
            $divRaw = $input['divisor_override'];
        } elseif (array_key_exists('custom_divisor', $input)) {
            $divRaw = $input['custom_divisor'];
        }
        $divisorOverride = null;
        if ($divRaw !== null && trim((string) $divRaw) !== '') {
            $divisorOverride = DecimalMath::normalize((string) $divRaw, 2);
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

        // Utökade fält: skattefria uttag & framtida inbetalningar
        $isTaxFree = !empty($input['is_tax_free_payout']) && (string) $input['is_tax_free_payout'] !== '0' && strtolower((string) $input['is_tax_free_payout']) !== 'false';

        $contribMode = strtoupper(trim((string) ($input['contribution_mode'] ?? 'NONE')));
        if ($contribMode === '') {
            $contribMode = 'NONE';
        }
        if (!in_array($contribMode, self::VALID_CONTRIBUTION_MODES, true)) {
            throw new InvalidArgumentException('Ogiltigt inbetalningsläge.');
        }

        $contribMonthly = null;
        if (array_key_exists('contribution_monthly_sek', $input) && $input['contribution_monthly_sek'] !== null && trim((string) $input['contribution_monthly_sek']) !== '') {
            $contribMonthly = DecimalMath::normalize((string) $input['contribution_monthly_sek'], 2);
            if (DecimalMath::compare($contribMonthly, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Fast månadsinbetalning kan inte vara negativ.');
            }
        }
        if ($contribMode === 'FIXED_MONTHLY' && $contribMonthly === null) {
            throw new InvalidArgumentException('Ange fast månadsbelopp (kr/mån) för framtida inbetalningar.');
        }

        $contribSalaryPct = null;
        if (array_key_exists('contribution_salary_pct', $input) && $input['contribution_salary_pct'] !== null && trim((string) $input['contribution_salary_pct']) !== '') {
            $contribSalaryPct = DecimalMath::normalize((string) $input['contribution_salary_pct'], 3);
            if (DecimalMath::compare($contribSalaryPct, '0.000', 3) < 0 || DecimalMath::compare($contribSalaryPct, '100.000', 3) > 0) {
                throw new InvalidArgumentException('Procentsats av bruttolön måste vara mellan 0 och 100 %.');
            }
        }
        if ($contribMode === 'SALARY_PCT' && $contribSalaryPct === null) {
            throw new InvalidArgumentException('Ange procentsats av bruttolön (%) för framtida inbetalningar.');
        }

        $contribEndMonth = $this->parseOptionalYearMonth($input['contribution_end_month'] ?? null, 'Stoppmånad för inbetalning');

        $targetMonthlyPension = null;
        if (array_key_exists('target_monthly_pension_sek', $input) && $input['target_monthly_pension_sek'] !== null && trim((string) $input['target_monthly_pension_sek']) !== '') {
            $targetMonthlyPension = DecimalMath::normalize((string) $input['target_monthly_pension_sek'], 2);
            if (DecimalMath::compare($targetMonthlyPension, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Förväntad månadspension (slutmål) kan inte vara negativ.');
            }
        }
        if ($contribMode === 'DEFINED_BENEFIT_TARGET' && $targetMonthlyPension === null) {
            throw new InvalidArgumentException('Ange förväntad månadspension vid fullt arbete till 65 år.');
        }

        // Flerstegs-, del- och pausbart uttagsschema (endast PUBLIC: Inkomstpension & Premiepension)
        $hasScheduleInput = array_key_exists('payout_schedule', $input) || array_key_exists('payout_schedule_json', $input);
        $rawScheduleInput = array_key_exists('payout_schedule', $input)
            ? $input['payout_schedule']
            : ($input['payout_schedule_json'] ?? null);
        $normalizedSchedule = [];
        if ($hasScheduleInput) {
            $normalizedSchedule = $this->validateAndNormalizePayoutSchedule($rawScheduleInput, $category);
        } elseif ($category === 'PUBLIC' && CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'payout_schedule_json')) {
            // Bevara befintligt schema om anroparen inte skickade payout_schedule i payloaden
            $oldSchStmt = $this->db()->prepare('SELECT payout_schedule_json FROM pension_account_plans WHERE account_id = :aid AND family_id = :fid LIMIT 1');
            $oldSchStmt->execute([':aid' => $accountId, ':fid' => $familyId]);
            $oldSchVal = $oldSchStmt->fetchColumn();
            if ($oldSchVal !== false) {
                $normalizedSchedule = self::decodePayoutSchedule($oldSchVal);
            }
        }
        $payoutScheduleJson = ($category === 'PUBLIC' && $normalizedSchedule !== [])
            ? (json_encode($normalizedSchedule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null)
            : null;

        // Synka payout_start_month till första aktiva steget (> 0 %) om flerstegsschema finns
        if ($normalizedSchedule !== []) {
            foreach ($normalizedSchedule as $step) {
                if ((int) $step['payout_pct'] > 0) {
                    $payoutStartMonth = (string) $step['start_month'];
                    break;
                }
            }
        }

        // Utökade fält (v2.23.0): avgifter, återbetalningsskydd, trad-prognosränta, garantigolv & 2025 års flexhändelser
        $capitalFeePct = '0.000';
        if (array_key_exists('capital_fee_pct', $input) && $input['capital_fee_pct'] !== null && trim((string) $input['capital_fee_pct']) !== '') {
            $capitalFeePct = DecimalMath::normalize((string) $input['capital_fee_pct'], 3);
            if (DecimalMath::compare($capitalFeePct, '0.000', 3) < 0 || DecimalMath::compare($capitalFeePct, '10.000', 3) > 0) {
                throw new InvalidArgumentException('Kapitalavgift måste vara mellan 0,000 % och 10,000 %.');
            }
        }

        $fixedAnnualFeeSek = '0.00';
        if (array_key_exists('fixed_annual_fee_sek', $input) && $input['fixed_annual_fee_sek'] !== null && trim((string) $input['fixed_annual_fee_sek']) !== '') {
            $fixedAnnualFeeSek = DecimalMath::normalize((string) $input['fixed_annual_fee_sek'], 2);
            if (DecimalMath::compare($fixedAnnualFeeSek, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Fast årlig avgift kan inte vara negativ.');
            }
        }

        $hasRepaymentProtection = true;
        if (array_key_exists('has_repayment_protection', $input)) {
            $rpRaw = $input['has_repayment_protection'];
            $hasRepaymentProtection = !($rpRaw === false || $rpRaw === 0 || $rpRaw === '0' || strtolower(trim((string) $rpRaw)) === 'false' || $rpRaw === null || $rpRaw === '');
        }

        $forecastRatePct = null;
        if ($subtype === 'TRADITIONAL' && array_key_exists('forecast_rate_pct', $input) && $input['forecast_rate_pct'] !== null && trim((string) $input['forecast_rate_pct']) !== '') {
            $forecastRatePct = DecimalMath::normalize((string) $input['forecast_rate_pct'], 2);
            if (DecimalMath::compare($forecastRatePct, '-5.00', 2) < 0 || DecimalMath::compare($forecastRatePct, '15.00', 2) > 0) {
                throw new InvalidArgumentException('Prognosränta måste vara mellan −5,00 % och 15,00 %.');
            }
        }

        $guaranteedMonthlySek = null;
        if ($subtype === 'TRADITIONAL' && array_key_exists('guaranteed_monthly_sek', $input) && $input['guaranteed_monthly_sek'] !== null && trim((string) $input['guaranteed_monthly_sek']) !== '') {
            $guaranteedMonthlySek = DecimalMath::normalize((string) $input['guaranteed_monthly_sek'], 2);
            if (DecimalMath::compare($guaranteedMonthlySek, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Garanterat månadsbelopp kan inte vara negativt.');
            }
        }

        // Valfritt scenario_id: när satt uppdateras uttagsinställningarna i scenariot utan att ändra Basplanen
        $scenarioIdRaw = $input['scenario_id'] ?? null;
        $scenarioId = ($scenarioIdRaw !== null && $scenarioIdRaw !== '' && strtoupper((string) $scenarioIdRaw) !== 'BASE' && (int) $scenarioIdRaw > 0)
            ? (int) $scenarioIdRaw
            : null;
        $scenarioService = null;
        if ($scenarioId !== null) {
            $scenarioService = new PensionScenarioService($this->injectedPdo);
            $scenarioService->getScenarioForUser($familyId, $ctx->userId, $scenarioId);
        }

        $hasCalcCols = $this->hasPlanCalcColumns();
        $hasEventsInput = array_key_exists('payout_events', $input) || array_key_exists('payout_events_json', $input);
        $rawEventsInput = array_key_exists('payout_events', $input)
            ? $input['payout_events']
            : ($input['payout_events_json'] ?? null);
        $normalizedEvents = [];
        if ($hasEventsInput) {
            $normalizedEvents = $this->validateAndNormalizePayoutEvents(
                $rawEventsInput,
                $category,
                $durationType,
                $durationYears,
                $payoutStartMonth
            );
        } elseif ($scenarioId === null && $category !== 'PUBLIC' && $hasCalcCols) {
            // Bevara befintliga uttagshändelser om anroparen inte skickade payout_events
            $oldEvStmt = $this->db()->prepare('SELECT payout_events_json FROM pension_account_plans WHERE account_id = :aid AND family_id = :fid LIMIT 1');
            $oldEvStmt->execute([':aid' => $accountId, ':fid' => $familyId]);
            $oldEvVal = $oldEvStmt->fetchColumn();
            if ($oldEvVal !== false) {
                $normalizedEvents = self::decodePayoutEvents($oldEvVal);
            }
        }
        $payoutEventsJson = ($category !== 'PUBLIC' && $normalizedEvents !== [])
            ? (json_encode($normalizedEvents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null)
            : null;

        $hasExtendedCols = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'is_tax_free_payout');
        $hasScheduleCol = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'payout_schedule_json');

        $chk = $this->db()->prepare('SELECT account_id FROM pension_account_plans WHERE account_id = :aid LIMIT 1');
        $chk->execute([':aid' => $accountId]);
        $exists = $chk->fetchColumn() !== false;

        if ($scenarioId !== null && $scenarioService !== null) {
            // Uppdatera ENBART explicit medskickad grunddata i Basplanen (rör aldrig Basplanens uttagstid/längd/delningstal/events/schedule
            // och skriv aldrig över utelämnade grunddatafält med standardvärden vid partiella scenariouppdateringar)
            if ($exists) {
                $setParts = [
                    'pension_category = :cat',
                    'pension_subtype = :sub',
                    'expected_annual_return_pct = :ret',
                ];
                $baseParams = [
                    ':cat' => $category,
                    ':sub' => $subtype,
                    ':ret' => $returnPct,
                    ':aid' => $accountId,
                    ':fid' => $familyId,
                ];
                if (array_key_exists('fixed_monthly_payout_sek', $input)) {
                    $setParts[] = 'fixed_monthly_payout_sek = :fixed_pmt';
                    $baseParams[':fixed_pmt'] = $fixedMonthly;
                }
                if ($hasExtendedCols) {
                    if (array_key_exists('is_tax_free_payout', $input)) {
                        $setParts[] = 'is_tax_free_payout = :tax_free';
                        $baseParams[':tax_free'] = $isTaxFree ? 1 : 0;
                    }
                    if (array_key_exists('contribution_mode', $input)) {
                        $setParts[] = 'contribution_mode = :c_mode';
                        $setParts[] = 'contribution_monthly_sek = :c_monthly';
                        $setParts[] = 'contribution_salary_pct = :c_pct';
                        $setParts[] = 'contribution_end_month = :c_end';
                        $setParts[] = 'target_monthly_pension_sek = :c_target';
                        $baseParams[':c_mode'] = $contribMode;
                        $baseParams[':c_monthly'] = $contribMonthly;
                        $baseParams[':c_pct'] = $contribSalaryPct;
                        $baseParams[':c_end'] = $contribEndMonth;
                        $baseParams[':c_target'] = $targetMonthlyPension;
                    }
                    if ($hasCalcCols) {
                        if (array_key_exists('capital_fee_pct', $input)) {
                            $setParts[] = 'capital_fee_pct = :cap_fee';
                            $baseParams[':cap_fee'] = $capitalFeePct;
                        }
                        if (array_key_exists('fixed_annual_fee_sek', $input)) {
                            $setParts[] = 'fixed_annual_fee_sek = :fix_fee';
                            $baseParams[':fix_fee'] = $fixedAnnualFeeSek;
                        }
                        if (array_key_exists('has_repayment_protection', $input)) {
                            $setParts[] = 'has_repayment_protection = :rep_prot';
                            $baseParams[':rep_prot'] = $hasRepaymentProtection ? 1 : 0;
                        }
                        if (array_key_exists('forecast_rate_pct', $input)) {
                            $setParts[] = 'forecast_rate_pct = :fc_rate';
                            $baseParams[':fc_rate'] = $forecastRatePct;
                        }
                        if (array_key_exists('guaranteed_monthly_sek', $input)) {
                            $setParts[] = 'guaranteed_monthly_sek = :guar_pmt';
                            $baseParams[':guar_pmt'] = $guaranteedMonthlySek;
                        }
                    }
                }
                $this->db()->prepare(
                    'UPDATE pension_account_plans SET ' . implode(', ', $setParts) . ' WHERE account_id = :aid AND family_id = :fid'
                )->execute($baseParams);
            } else {
                // Om kontot helt saknade rad i pension_account_plans: skapa grundrad med tomma uttagsfält
                if ($hasExtendedCols) {
                    $calcColSql = $hasCalcCols
                        ? ', capital_fee_pct, fixed_annual_fee_sek, has_repayment_protection, forecast_rate_pct, guaranteed_monthly_sek'
                        : '';
                    $calcValSql = $hasCalcCols
                        ? ', :cap_fee, :fix_fee, :rep_prot, :fc_rate, :guar_pmt'
                        : '';
                    $baseParams = [
                        ':aid'       => $accountId,
                        ':fid'       => $familyId,
                        ':cat'       => $category,
                        ':sub'       => $subtype,
                        ':ret'       => $returnPct,
                        ':fixed_pmt' => $fixedMonthly,
                        ':tax_free'  => $isTaxFree ? 1 : 0,
                        ':c_mode'    => $contribMode,
                        ':c_monthly' => $contribMonthly,
                        ':c_pct'     => $contribSalaryPct,
                        ':c_end'     => $contribEndMonth,
                        ':c_target'  => $targetMonthlyPension,
                    ];
                    if ($hasCalcCols) {
                        $baseParams[':cap_fee'] = $capitalFeePct;
                        $baseParams[':fix_fee'] = $fixedAnnualFeeSek;
                        $baseParams[':rep_prot'] = $hasRepaymentProtection ? 1 : 0;
                        $baseParams[':fc_rate'] = $forecastRatePct;
                        $baseParams[':guar_pmt'] = $guaranteedMonthlySek;
                    }
                    $this->db()->prepare(
                        "INSERT INTO pension_account_plans (
                            account_id, family_id, pension_category, pension_subtype,
                            expected_annual_return_pct, fixed_monthly_payout_sek,
                            is_tax_free_payout, contribution_mode, contribution_monthly_sek,
                            contribution_salary_pct, contribution_end_month, target_monthly_pension_sek{$calcColSql}
                         ) VALUES (
                            :aid, :fid, :cat, :sub,
                            :ret, :fixed_pmt,
                            :tax_free, :c_mode, :c_monthly,
                            :c_pct, :c_end, :c_target{$calcValSql}
                         )"
                    )->execute($baseParams);
                } else {
                    $this->db()->prepare(
                        'INSERT INTO pension_account_plans (
                            account_id, family_id, pension_category, pension_subtype,
                            expected_annual_return_pct, fixed_monthly_payout_sek
                         ) VALUES (
                            :aid, :fid, :cat, :sub,
                            :ret, :fixed_pmt
                         )'
                    )->execute([
                        ':aid'       => $accountId,
                        ':fid'       => $familyId,
                        ':cat'       => $category,
                        ':sub'       => $subtype,
                        ':ret'       => $returnPct,
                        ':fixed_pmt' => $fixedMonthly,
                    ]);
                }
            }

            // Spara uttagsinställningarna som override i det aktiva scenariot
            $existingOvrs = $scenarioService->loadScenarioOverrides($scenarioId);
            $prevOvr = $existingOvrs[$accountId] ?? null;
            $scenarioService->upsertAccountOverride($scenarioId, $accountId, [
                'payout_start_month'    => $payoutStartMonth,
                'payout_duration_type'  => $durationType,
                'payout_duration_years' => $durationYears,
                'custom_divisor'        => $divisorOverride,
                'payout_events_json'    => $hasEventsInput ? $payoutEventsJson : ($prevOvr['payout_events_json'] ?? null),
                'payout_schedule_json'  => $hasScheduleInput ? $payoutScheduleJson : ($prevOvr['payout_schedule_json'] ?? null),
                'rationale'             => $prevOvr['rationale'] ?? null,
            ]);
        } elseif ($exists) {
            if ($hasExtendedCols) {
                $schSetSql = $hasScheduleCol ? ', payout_schedule_json = :p_sched' : '';
                $calcSetSql = $hasCalcCols
                    ? ', capital_fee_pct = :cap_fee, fixed_annual_fee_sek = :fix_fee, has_repayment_protection = :rep_prot, forecast_rate_pct = :fc_rate, guaranteed_monthly_sek = :guar_pmt, payout_events_json = :p_events'
                    : '';
                $execParams = [
                    ':cat'       => $category,
                    ':sub'       => $subtype,
                    ':ret'       => $returnPct,
                    ':start_m'   => $payoutStartMonth,
                    ':dur_type'  => $durationType,
                    ':dur_yrs'   => $durationYears,
                    ':div_ov'    => $divisorOverride,
                    ':fixed_pmt' => $fixedMonthly,
                    ':tax_free'  => $isTaxFree ? 1 : 0,
                    ':c_mode'    => $contribMode,
                    ':c_monthly' => $contribMonthly,
                    ':c_pct'     => $contribSalaryPct,
                    ':c_end'     => $contribEndMonth,
                    ':c_target'  => $targetMonthlyPension,
                    ':aid'       => $accountId,
                    ':fid'       => $familyId,
                ];
                if ($hasScheduleCol) {
                    $execParams[':p_sched'] = $payoutScheduleJson;
                }
                if ($hasCalcCols) {
                    $execParams[':cap_fee'] = $capitalFeePct;
                    $execParams[':fix_fee'] = $fixedAnnualFeeSek;
                    $execParams[':rep_prot'] = $hasRepaymentProtection ? 1 : 0;
                    $execParams[':fc_rate'] = $forecastRatePct;
                    $execParams[':guar_pmt'] = $guaranteedMonthlySek;
                    $execParams[':p_events'] = $payoutEventsJson;
                }
                $this->db()->prepare(
                    "UPDATE pension_account_plans
                     SET pension_category = :cat,
                         pension_subtype = :sub,
                         expected_annual_return_pct = :ret,
                         payout_start_month = :start_m,
                         payout_duration_type = :dur_type,
                         payout_duration_years = :dur_yrs,
                         divisor_override = :div_ov,
                         fixed_monthly_payout_sek = :fixed_pmt,
                         is_tax_free_payout = :tax_free,
                         contribution_mode = :c_mode,
                         contribution_monthly_sek = :c_monthly,
                         contribution_salary_pct = :c_pct,
                         contribution_end_month = :c_end,
                         target_monthly_pension_sek = :c_target{$schSetSql}{$calcSetSql}
                     WHERE account_id = :aid AND family_id = :fid"
                )->execute($execParams);
            } else {
                $this->db()->prepare(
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
            }
        } else {
            if ($hasExtendedCols) {
                $schColSql = $hasScheduleCol ? ', payout_schedule_json' : '';
                $schValSql = $hasScheduleCol ? ', :p_sched' : '';
                $calcColSql = $hasCalcCols
                    ? ', capital_fee_pct, fixed_annual_fee_sek, has_repayment_protection, forecast_rate_pct, guaranteed_monthly_sek, payout_events_json'
                    : '';
                $calcValSql = $hasCalcCols
                    ? ', :cap_fee, :fix_fee, :rep_prot, :fc_rate, :guar_pmt, :p_events'
                    : '';
                $execParams = [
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
                    ':tax_free'  => $isTaxFree ? 1 : 0,
                    ':c_mode'    => $contribMode,
                    ':c_monthly' => $contribMonthly,
                    ':c_pct'     => $contribSalaryPct,
                    ':c_end'     => $contribEndMonth,
                    ':c_target'  => $targetMonthlyPension,
                ];
                if ($hasScheduleCol) {
                    $execParams[':p_sched'] = $payoutScheduleJson;
                }
                if ($hasCalcCols) {
                    $execParams[':cap_fee'] = $capitalFeePct;
                    $execParams[':fix_fee'] = $fixedAnnualFeeSek;
                    $execParams[':rep_prot'] = $hasRepaymentProtection ? 1 : 0;
                    $execParams[':fc_rate'] = $forecastRatePct;
                    $execParams[':guar_pmt'] = $guaranteedMonthlySek;
                    $execParams[':p_events'] = $payoutEventsJson;
                }
                $this->db()->prepare(
                    "INSERT INTO pension_account_plans (
                        account_id, family_id, pension_category, pension_subtype,
                        expected_annual_return_pct, payout_start_month,
                        payout_duration_type, payout_duration_years,
                        divisor_override, fixed_monthly_payout_sek,
                        is_tax_free_payout, contribution_mode, contribution_monthly_sek,
                        contribution_salary_pct, contribution_end_month, target_monthly_pension_sek{$schColSql}{$calcColSql}
                     ) VALUES (
                        :aid, :fid, :cat, :sub,
                        :ret, :start_m,
                        :dur_type, :dur_yrs,
                        :div_ov, :fixed_pmt,
                        :tax_free, :c_mode, :c_monthly,
                        :c_pct, :c_end, :c_target{$schValSql}{$calcValSql}
                     )"
                )->execute($execParams);
            } else {
                $this->db()->prepare(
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
        }

        if (CorporateActionEngine::hasTable($this->db(), 'audit_logs')) {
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
                    'is_tax_free_payout'         => $isTaxFree,
                    'contribution_mode'          => $contribMode,
                    'contribution_monthly_sek'   => $contribMonthly,
                    'contribution_salary_pct'    => $contribSalaryPct,
                    'contribution_end_month'     => $contribEndMonth,
                    'target_monthly_pension_sek' => $targetMonthlyPension,
                    'payout_schedule'            => $normalizedSchedule,
                    'capital_fee_pct'            => $capitalFeePct,
                    'fixed_annual_fee_sek'       => $fixedAnnualFeeSek,
                    'has_repayment_protection'   => $hasRepaymentProtection,
                    'forecast_rate_pct'          => $forecastRatePct,
                    'guaranteed_monthly_sek'     => $guaranteedMonthlySek,
                    'payout_events'              => $normalizedEvents,
                ]);
            } catch (\Throwable) {
            }
        }

        return [
            'account_id'                 => $accountId,
            'scenario_id'                => $scenarioId,
            'pension_category'           => $category,
            'pension_subtype'            => $subtype,
            'expected_annual_return_pct' => $returnPct,
            'payout_start_month'         => $payoutStartMonth,
            'payout_duration_type'       => $durationType,
            'payout_duration_years'      => $durationYears,
            'divisor_override'           => $divisorOverride,
            'fixed_monthly_payout_sek'   => $fixedMonthly,
            'is_tax_free_payout'         => $isTaxFree,
            'contribution_mode'          => $contribMode,
            'contribution_monthly_sek'   => $contribMonthly,
            'contribution_salary_pct'    => $contribSalaryPct,
            'contribution_end_month'     => $contribEndMonth,
            'target_monthly_pension_sek' => $targetMonthlyPension,
            'payout_schedule'            => $normalizedSchedule,
            'capital_fee_pct'            => $capitalFeePct,
            'fixed_annual_fee_sek'       => $fixedAnnualFeeSek,
            'has_repayment_protection'   => $hasRepaymentProtection,
            'forecast_rate_pct'          => $forecastRatePct,
            'guaranteed_monthly_sek'     => $guaranteedMonthlySek,
            'payout_events'              => $normalizedEvents,
        ];
    }

    /**
     * Beräknar komplett uttagsprognos STRIKT för inloggad användares egna pensionskonton
     * (delade fullmaktskonton via account_access_grants exkluderas alltid).
     *
     * Stöder alternativa uttagsplaner (scenario_id), sid-vid-sid-jämförelse (compare_scenario_id)
     * samt deterministisk förhandsvisning av AI-förslag (ephemeralScenario).
     *
     * @param array<string, mixed>|null $ephemeralScenario
     * @return array<string, mixed>
     */
    public function getProjection(
        int $familyId,
        int $userId,
        ?int $fromYear = null,
        ?int $toYear = null,
        ?int $ownerUserId = null,
        ?string $asOfYm = null,
        ?string $displayModeOverride = null,
        ?int $scenarioId = null,
        ?string $compareScenarioId = null,
        ?array $ephemeralScenario = null
    ): array {
        // Strikt egen-användar-isolering: endast konton där owner_user_id === $userId
        $overview = (new PensionOverviewService($this->injectedPdo))->getCurrentAccountBalances($familyId, $userId, $userId, true);
        $accounts = is_array($overview['accounts'] ?? null) ? $overview['accounts'] : [];
        $currentYm = ($asOfYm !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $asOfYm) === 1)
            ? $asOfYm
            : date('Y-m');
        $currentIdx = $this->ymToIndex($currentYm);

        $scenarioSvc = new PensionScenarioService($this->injectedPdo);
        $scenariosList = ($ephemeralScenario === null) ? $scenarioSvc->listScenarios($familyId, $userId) : [];
        $activeScenario = null;
        $scenarioOverrides = [];
        $workEndOverride = null;

        if ($ephemeralScenario !== null) {
            $activeScenario = [
                'id'                      => null,
                'name'                    => (string) ($ephemeralScenario['name'] ?? 'AI-förslag (förhandsvisning)'),
                'description'             => $ephemeralScenario['description'] ?? null,
                'source_type'             => 'AI_OPTIMIZER',
                'work_end_month_override' => $ephemeralScenario['work_end_month_override'] ?? null,
                'ai_rationale'            => $ephemeralScenario['ai_rationale'] ?? null,
            ];
            $workEndOverride = isset($ephemeralScenario['work_end_month_override']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $ephemeralScenario['work_end_month_override']) === 1
                ? (string) $ephemeralScenario['work_end_month_override']
                : null;
            if (is_array($ephemeralScenario['overrides'] ?? null)) {
                foreach ($ephemeralScenario['overrides'] as $k => $ovr) {
                    if (!is_array($ovr)) {
                        continue;
                    }
                    $aid = (int) ($ovr['account_id'] ?? $k);
                    if ($aid > 0) {
                        $scenarioOverrides[$aid] = $ovr;
                    }
                }
            }
        } elseif ($scenarioId !== null && $scenarioId > 0) {
            $activeScenario = $scenarioSvc->getScenarioForUser($familyId, $userId, $scenarioId);
            $scenarioOverrides = $scenarioSvc->loadScenarioOverrides($scenarioId);
            $workEndOverride = $activeScenario['work_end_month_override'] ?? null;
        }

        // Slå samman scenariots uttagsöverstyrningar ovanpå basplanens kontolista i minnet
        if ($scenarioOverrides !== []) {
            foreach ($accounts as &$accRef) {
                $aid = (int) $accRef['id'];
                if (!isset($scenarioOverrides[$aid])) {
                    continue;
                }
                $ovr = $scenarioOverrides[$aid];
                if (array_key_exists('payout_start_month', $ovr)) {
                    $accRef['payout_start_month'] = $ovr['payout_start_month'];
                }
                if (isset($ovr['payout_duration_type']) && $ovr['payout_duration_type'] !== null && $ovr['payout_duration_type'] !== '') {
                    $accRef['payout_duration_type'] = $ovr['payout_duration_type'];
                }
                if (array_key_exists('payout_duration_years', $ovr)) {
                    $accRef['payout_duration_years'] = $ovr['payout_duration_years'];
                }
                if (array_key_exists('custom_divisor', $ovr)) {
                    $accRef['divisor_override'] = $ovr['custom_divisor'];
                } elseif (array_key_exists('divisor_override', $ovr)) {
                    $accRef['divisor_override'] = $ovr['divisor_override'];
                }
                if (array_key_exists('payout_events', $ovr)) {
                    $evArr = is_array($ovr['payout_events']) ? $ovr['payout_events'] : self::decodePayoutEvents($ovr['payout_events']);
                    $accRef['payout_events'] = $evArr;
                    $accRef['payout_events_json'] = $evArr !== [] ? (json_encode($evArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null) : null;
                } elseif (array_key_exists('payout_events_json', $ovr)) {
                    $accRef['payout_events_json'] = $ovr['payout_events_json'];
                    $accRef['payout_events'] = self::decodePayoutEvents($ovr['payout_events_json']);
                }
                if (array_key_exists('payout_schedule', $ovr)) {
                    $schArr = is_array($ovr['payout_schedule']) ? $ovr['payout_schedule'] : self::decodePayoutSchedule($ovr['payout_schedule']);
                    $accRef['payout_schedule'] = $schArr;
                    $accRef['payout_schedule_json'] = $schArr !== [] ? (json_encode($schArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null) : null;
                } elseif (array_key_exists('payout_schedule_json', $ovr)) {
                    $accRef['payout_schedule_json'] = $ovr['payout_schedule_json'];
                    $accRef['payout_schedule'] = self::decodePayoutSchedule($ovr['payout_schedule_json']);
                } elseif (array_key_exists('payout_start_month', $ovr) && strtoupper((string) ($accRef['pension_category'] ?? '')) === 'PUBLIC') {
                    // Om override flyttar startmånad på PUBLIC utan att skicka nytt schema, rensa basplanens gamla schema
                    $accRef['payout_schedule'] = [];
                    $accRef['payout_schedule_json'] = null;
                }
                if (array_key_exists('rationale', $ovr)) {
                    $accRef['rationale'] = $ovr['rationale'];
                }
            }
            unset($accRef);
        }

        $hasMacroCols = $this->hasProfileMacroColumns();
        $taxSvc = new SwedishPensionTaxService();

        // Strikt egen profil för $userId
        $activeProfileUid = $userId;
        $profilesByUid = $this->loadProfilesBatch($familyId, [$userId]);
        $activeProfile = $this->formatProfileRow(
            $activeProfileUid,
            $profilesByUid[$activeProfileUid] ?? null,
            true
        );
        $activeProfile['base_work_end_month'] = $activeProfile['work_end_month'] ?? null;
        if ($workEndOverride !== null) {
            $activeProfile['work_end_month'] = $workEndOverride;
        }

        $overrideNorm = $displayModeOverride !== null ? strtoupper(trim($displayModeOverride)) : '';
        $effectiveDisplayMode = in_array($overrideNorm, self::VALID_DISPLAY_MODES, true)
            ? $overrideNorm
            : ($activeProfile['display_mode'] ?? 'REAL');
        $activeProfile['display_mode'] = $effectiveDisplayMode;
        $isRealMode = ($effectiveDisplayMode === 'REAL');

        $inflRatePct = $hasMacroCols ? (string) ($activeProfile['inflation_rate_pct'] ?? self::DEFAULT_INFLATION_RATE_PCT) : '0.00';
        $hasInflation = bccomp($inflRatePct, '0.00', 2) !== 0;
        $inflMonthlyFactor = $hasInflation
            ? bcadd('1', $this->computeMonthlyRate(DecimalMath::div($inflRatePct, '100', self::WORK_SCALE)), self::WORK_SCALE)
            : '1.000000000000';

        $activeTaxRatePct = $activeProfile['estimated_tax_rate_pct'];
        $activeTaxKeepFactor = $activeTaxRatePct !== null
            ? bcsub('1', bcdiv($activeTaxRatePct, '100', self::WORK_SCALE), self::WORK_SCALE)
            : null;
        $usesSwedishTaxModule = $hasMacroCols && ($activeTaxRatePct === null);
        $activeTargetAge = $taxSvc->resolveTargetAge(
            $activeProfile['birth_month'],
            $activeProfile['target_retirement_age']
        );
        $activeBirthYear = ($activeProfile['birth_month'] !== null && preg_match('/^(\d{4})-/', (string) $activeProfile['birth_month'], $abm) === 1)
            ? (int) $abm[1]
            : null;
        $activeWorkEndIdx = $activeProfile['work_end_month'] !== null
            ? $this->ymToIndex((string) $activeProfile['work_end_month'])
            : null;

        $prepared = [];
        $unplanned = [];
        $earliestStartYear = null;
        $hasTaxFreeAccounts = false;
        /** @var array<string, string> $monthlyRateCache */
        $monthlyRateCache = [];
        /** @var array<string, string> $monthlyFactorCache */
        $monthlyFactorCache = [];

        // Steg 1: Normalisera samtliga synliga pensionskonton, beräkna inbetalningar & stoppmånader
        foreach ($accounts as $acc) {
            $aid = (int) $acc['id'];
            $ownerUid = isset($acc['owner_user_id']) && $acc['owner_user_id'] !== null ? (int) $acc['owner_user_id'] : $activeProfileUid;
            $ownerProfile = $this->formatProfileRow($ownerUid, $profilesByUid[$ownerUid] ?? null, $ownerUid === $userId);
            if ($workEndOverride !== null) {
                $ownerProfile['work_end_month'] = $workEndOverride;
            }

            $cat = strtoupper((string) ($acc['pension_category'] ?? 'OCCUPATIONAL'));
            if (!in_array($cat, self::VALID_CATEGORIES, true)) {
                $cat = 'OCCUPATIONAL';
            }
            $sub = strtoupper((string) ($acc['pension_subtype'] ?? (!empty($acc['is_securities_account']) ? 'FUND' : 'TRADITIONAL')));
            if (!in_array($sub, self::VALID_SUBTYPES, true)) {
                $sub = 'FUND';
            }
            $defaultRet = $sub === 'INCOME_PENSION' ? '0.00' : '2.10';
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

            $isTaxFree = !empty($acc['is_tax_free_payout']);
            if ($isTaxFree) {
                $hasTaxFreeAccounts = true;
            }

            $capitalFeePct = ($hasMacroCols && isset($acc['capital_fee_pct']) && $acc['capital_fee_pct'] !== null && $acc['capital_fee_pct'] !== '')
                ? DecimalMath::normalize((string) $acc['capital_fee_pct'], 3)
                : '0.000';
            $fixedAnnualFeeSek = ($hasMacroCols && isset($acc['fixed_annual_fee_sek']) && $acc['fixed_annual_fee_sek'] !== null && $acc['fixed_annual_fee_sek'] !== '')
                ? DecimalMath::normalize((string) $acc['fixed_annual_fee_sek'], 2)
                : '0.00';
            $hasRepaymentProtection = $hasMacroCols
                ? (!array_key_exists('has_repayment_protection', $acc) || !empty($acc['has_repayment_protection']))
                : true;
            $forecastRatePct = ($sub === 'TRADITIONAL' && isset($acc['forecast_rate_pct']) && $acc['forecast_rate_pct'] !== null && $acc['forecast_rate_pct'] !== '')
                ? DecimalMath::normalize((string) $acc['forecast_rate_pct'], 2)
                : null;
            $guaranteedMonthlySek = ($sub === 'TRADITIONAL' && isset($acc['guaranteed_monthly_sek']) && $acc['guaranteed_monthly_sek'] !== null && $acc['guaranteed_monthly_sek'] !== '')
                ? DecimalMath::normalize((string) $acc['guaranteed_monthly_sek'], 2)
                : null;
            $payoutEvents = $cat !== 'PUBLIC'
                ? self::decodePayoutEvents($acc['payout_events'] ?? ($acc['payout_events_json'] ?? null))
                : [];

            $contribMode = strtoupper(trim((string) ($acc['contribution_mode'] ?? 'NONE')));
            if (!in_array($contribMode, self::VALID_CONTRIBUTION_MODES, true)) {
                $contribMode = 'NONE';
            }
            $contribMonthlyInput = isset($acc['contribution_monthly_sek']) && $acc['contribution_monthly_sek'] !== null && $acc['contribution_monthly_sek'] !== ''
                ? DecimalMath::normalize((string) $acc['contribution_monthly_sek'], 2)
                : null;
            $contribSalaryPct = isset($acc['contribution_salary_pct']) && $acc['contribution_salary_pct'] !== null && $acc['contribution_salary_pct'] !== ''
                ? DecimalMath::normalize((string) $acc['contribution_salary_pct'], 3)
                : null;
            $contribEndOverrideYm = isset($acc['contribution_end_month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $acc['contribution_end_month']) === 1
                ? (string) $acc['contribution_end_month']
                : null;
            $targetMonthlyPension = isset($acc['target_monthly_pension_sek']) && $acc['target_monthly_pension_sek'] !== null && $acc['target_monthly_pension_sek'] !== ''
                ? DecimalMath::normalize((string) $acc['target_monthly_pension_sek'], 2)
                : null;

            $currentCapital = DecimalMath::normalize((string) ($acc['total_value_sek'] ?? '0.00'), 2);
            $hasPositiveCapital = DecimalMath::compare($currentCapital, '0.00', 2) > 0;
            $hasPositiveFixed = $fixedMonthly !== null && DecimalMath::compare($fixedMonthly, '0.00', 2) > 0;
            $hasPositiveTarget = $targetMonthlyPension !== null && DecimalMath::compare($targetMonthlyPension, '0.00', 2) > 0;

            $usesDefinedBenefit = ($sub === 'DEFINED_BENEFIT') || (!$hasPositiveCapital && ($hasPositiveFixed || $hasPositiveTarget));

            if (!isset($monthlyRateCache[$returnPct])) {
                $rYear = DecimalMath::div($returnPct, '100', self::WORK_SCALE);
                $rM = $this->computeMonthlyRate($rYear);
                $monthlyRateCache[$returnPct] = $rM;
                $monthlyFactorCache[$returnPct] = bcadd('1', $rM, self::WORK_SCALE);
            }
            if ($forecastRatePct !== null && !isset($monthlyRateCache[$forecastRatePct])) {
                $frYear = DecimalMath::div($forecastRatePct, '100', self::WORK_SCALE);
                $frM = $this->computeMonthlyRate($frYear);
                $monthlyRateCache[$forecastRatePct] = $frM;
                $monthlyFactorCache[$forecastRatePct] = bcadd('1', $frM, self::WORK_SCALE);
            }

            $payoutSchedule = $cat === 'PUBLIC'
                ? self::decodePayoutSchedule($acc['payout_schedule'] ?? ($acc['payout_schedule_json'] ?? null))
                : [];
            $effectiveSchedule = [];
            if ($cat === 'PUBLIC' && !$usesDefinedBenefit && $durType === 'LIFETIME') {
                if ($payoutSchedule !== []) {
                    foreach ($payoutSchedule as $st) {
                        $effectiveSchedule[] = [
                            'idx'         => $this->ymToIndex((string) $st['start_month']),
                            'start_month' => (string) $st['start_month'],
                            'payout_pct'  => (int) $st['payout_pct'],
                        ];
                    }
                } elseif ($startYm !== null) {
                    $effectiveSchedule[] = [
                        'idx'         => $this->ymToIndex($startYm),
                        'start_month' => $startYm,
                        'payout_pct'  => 100,
                    ];
                }
            }

            $startIdx = null;
            $endIdx = null;
            $payoutEndMonth = null;
            if ($effectiveSchedule !== []) {
                foreach ($effectiveSchedule as $st) {
                    if ($st['payout_pct'] > 0) {
                        $startIdx = $st['idx'];
                        $startYm = $st['start_month'];
                        $startYear = (int) substr($startYm, 0, 4);
                        if ($earliestStartYear === null || $startYear < $earliestStartYear) {
                            $earliestStartYear = $startYear;
                        }
                        break;
                    }
                }
            } elseif ($startYm !== null) {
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

            // Förbered PAUSE- och EXTEND-uppslag för OCCUPATIONAL/PRIVATE
            $pausedIdxSet = [];
            $extendIdxMap = [];
            if ($cat !== 'PUBLIC' && $payoutEvents !== []) {
                foreach ($payoutEvents as $ev) {
                    if ($ev['type'] === 'PAUSE') {
                        $ps = $this->ymToIndex((string) $ev['start_month']);
                        $pd = max(1, (int) $ev['duration_months']);
                        for ($pi = $ps; $pi < $ps + $pd; $pi++) {
                            $pausedIdxSet[$pi] = true;
                        }
                    } elseif ($ev['type'] === 'EXTEND') {
                        $ei = $this->ymToIndex((string) $ev['effective_month']);
                        $extendIdxMap[$ei] = max(1, (int) $ev['new_remaining_years']);
                    }
                }
            }

            // Beräkna automatisk och effektiv stoppmånad för framtida inbetalningar
            $birthYm = $ownerProfile['birth_month'];
            $birthIdx = $birthYm !== null ? $this->ymToIndex($birthYm) : null;
            $age65Idx = $birthIdx !== null ? ($birthIdx + (65 * 12)) : null;
            $workEndYm = $ownerProfile['work_end_month'];
            $workEndIdx = $workEndYm !== null ? $this->ymToIndex($workEndYm) : null;

            $isPublicContrib = in_array($contribMode, ['PUBLIC_INCOME', 'PUBLIC_PPM'], true);
            $autoContribEndIdx = null;
            if ($isPublicContrib) {
                $autoContribEndIdx = $workEndIdx;
            } elseif (in_array($contribMode, ['SALARY_PCT', 'ITP1', 'DEFINED_BENEFIT_TARGET'], true)) {
                if ($workEndIdx !== null && $age65Idx !== null) {
                    $autoContribEndIdx = min($workEndIdx, $age65Idx);
                } else {
                    $autoContribEndIdx = $workEndIdx ?? $age65Idx;
                }
            } elseif ($contribMode === 'FIXED_MONTHLY') {
                $autoContribEndIdx = $workEndIdx ?? ($startIdx !== null ? ($startIdx - 1) : null);
            }

            $autoContribEndYm = $autoContribEndIdx !== null ? $this->indexToYm($autoContribEndIdx) : null;
            $effectiveContribEndIdx = $contribEndOverrideYm !== null ? $this->ymToIndex($contribEndOverrideYm) : $autoContribEndIdx;

            if (!$usesDefinedBenefit && !$isPublicContrib && $contribEndOverrideYm === null && $startIdx !== null && $effectiveContribEndIdx !== null && $effectiveContribEndIdx >= $startIdx) {
                $effectiveContribEndIdx = $startIdx - 1;
            }
            $effectiveContribEndYm = $effectiveContribEndIdx !== null ? $this->indexToYm($effectiveContribEndIdx) : null;

            $monthlyContribSek = $this->computeMonthlyContributionSek(
                $contribMode,
                $ownerProfile['monthly_gross_salary_sek'],
                $ownerProfile['ibb_sek'],
                $contribMonthlyInput,
                $contribSalaryPct
            );

            $effectiveDbMonthly = $fixedMonthly ?? '0.00';
            if ($usesDefinedBenefit && $contribMode === 'DEFINED_BENEFIT_TARGET' && $targetMonthlyPension !== null) {
                $effectiveDbMonthly = $this->interpolateDefinedBenefitTarget(
                    $effectiveDbMonthly,
                    $targetMonthlyPension,
                    $currentIdx,
                    $effectiveContribEndIdx,
                    $age65Idx
                );
            }

            $effectiveDivisor = null;
            if (!$usesDefinedBenefit && $startIdx !== null && $durType === 'LIFETIME') {
                if ($divOverride !== null && DecimalMath::compare($divOverride, '0', 2) > 0) {
                    $effectiveDivisor = $divOverride;
                } elseif ($cat === 'PUBLIC') {
                    $startAgeYears = $birthIdx !== null ? (($startIdx - $birthIdx) / 12.0) : 65.0;
                    $effectiveDivisor = $this->resolveDivisorForAge($startAgeYears, $sub === 'INCOME_PENSION', null);
                } else {
                    $effectiveDivisor = DecimalMath::round((string) self::DEFAULT_REMAINING_YEARS, 2);
                }
            }

            $prepared[] = [
                'account_id'                       => $aid,
                'rationale'                        => isset($acc['rationale']) && $acc['rationale'] !== null ? (string) $acc['rationale'] : null,
                'display_name'                     => (string) $acc['display_name'],
                'institution'                      => (string) $acc['institution'],
                'account_number_masked'            => $acc['account_number_masked'] ?? null,
                'owner_user_id'                    => $acc['owner_user_id'] ?? null,
                'owner_name'                       => $acc['owner_name'] ?? null,
                'is_owner'                         => !empty($acc['is_owner']),
                'current_value_sek'                => $currentCapital,
                'current_capital_sek'              => $currentCapital,
                'pension_category'                 => $cat,
                'pension_subtype'                  => $sub,
                'expected_annual_return_pct'       => $returnPct,
                'payout_start_month'               => $startYm,
                'payout_duration_type'             => $durType,
                'payout_duration_years'            => $durYears,
                'divisor_override'                 => $divOverride,
                'fixed_monthly_payout_sek'         => $fixedMonthly,
                'is_tax_free_payout'               => $isTaxFree,
                'capital_fee_pct'                  => $capitalFeePct,
                'fixed_annual_fee_sek'             => $fixedAnnualFeeSek,
                'has_repayment_protection'         => $hasRepaymentProtection,
                'forecast_rate_pct'                => $forecastRatePct,
                'forecast_monthly_rate'            => $forecastRatePct !== null ? $monthlyRateCache[$forecastRatePct] : null,
                'guaranteed_monthly_sek'           => $guaranteedMonthlySek,
                'payout_events'                    => $payoutEvents,
                'paused_idx_set'                   => $pausedIdxSet,
                'extend_idx_map'                   => $extendIdxMap,
                'owner_slr_rate_pct'               => $hasMacroCols ? (string) ($ownerProfile['slr_rate_pct'] ?? self::DEFAULT_SLR_RATE_PCT) : '0.00',
                'contribution_mode'                => $contribMode,
                'contribution_monthly_sek'         => $contribMonthlyInput,
                'contribution_salary_pct'          => $contribSalaryPct,
                'contribution_end_month'           => $contribEndOverrideYm,
                'target_monthly_pension_sek'       => $targetMonthlyPension,
                'monthly_contribution_sek'         => $monthlyContribSek,
                'auto_contribution_end_month'      => $autoContribEndYm,
                'effective_contribution_end_month' => $effectiveContribEndYm,
                'effective_contrib_end_idx'        => $effectiveContribEndIdx,
                'effective_db_monthly_sek'         => $effectiveDbMonthly,
                'payout_schedule'                  => $payoutSchedule,
                'effective_schedule'               => $effectiveSchedule,
                'birth_idx'                        => $birthIdx,
                'uses_defined_benefit'             => $usesDefinedBenefit,
                'effective_divisor'                => $effectiveDivisor,
                'payout_end_month'                 => $payoutEndMonth,
                'monthly_rate'                     => $monthlyRateCache[$returnPct],
                'monthly_factor'                   => $monthlyFactorCache[$returnPct],
                'start_idx'                        => $startIdx,
                'end_idx'                          => $endIdx,
            ];
        }

        $currentYear = (int) substr($currentYm, 0, 4);
        $resolvedFromYear = ($fromYear !== null && $fromYear >= 1990 && $fromYear <= 2120)
            ? $fromYear
            : ($earliestStartYear ?? $currentYear);
        $resolvedToYear = ($toYear !== null && $toYear >= $resolvedFromYear && $toYear <= 2130)
            ? $toYear
            : ($resolvedFromYear + 25);
        if ($resolvedToYear - $resolvedFromYear > 50) {
            $resolvedToYear = $resolvedFromYear + 50;
        }

        $windowStartIdx = $this->ymToIndex(sprintf('%04d-01', $resolvedFromYear));
        $windowEndIdx = $this->ymToIndex(sprintf('%04d-12', $resolvedToYear));

        // Förberäkna kumulativ inflationsfaktor (1 + infl_m)^(idx - currentIdx)
        $maxSimEndIdx = $windowEndIdx;
        foreach ($prepared as $pp) {
            if ($pp['start_idx'] !== null && $pp['start_idx'] > $maxSimEndIdx) {
                $maxSimEndIdx = min($pp['start_idx'], $currentIdx + self::MAX_SIM_MONTHS_AHEAD);
            }
        }
        $inflFactorByIdx = [];
        $accInfl = '1.000000000000';
        $minInflIdx = min($currentIdx, $windowStartIdx);
        for ($ii = $minInflIdx; $ii <= $maxSimEndIdx; $ii++) {
            if ($ii > $currentIdx && $hasInflation) {
                $accInfl = bcmul($accInfl, $inflMonthlyFactor, self::WORK_SCALE);
            }
            $inflFactorByIdx[$ii] = $ii <= $currentIdx ? '1.000000000000' : $accInfl;
        }

        // Förbered månads- och årssummerings-buckets för valt tidsfönster
        $monthlyBuckets = [];
        $yearlyNomBuckets = [];
        $yearlyRemainingCap = [];
        for ($yr = $resolvedFromYear; $yr <= $resolvedToYear; $yr++) {
            $yearlyRemainingCap[$yr] = '0.00';
            $yearlyNomBuckets[$yr] = [
                'public'           => '0.00',
                'occupational'     => '0.00',
                'private_taxable'  => '0.00',
                'private_tax_free' => '0.00',
                'taxable'          => '0.00',
                'tax_free'         => '0.00',
            ];
            for ($m = 1; $m <= 12; $m++) {
                $idx = $this->ymToIndex(sprintf('%04d-%02d', $yr, $m));
                $monthlyBuckets[$idx] = [
                    'ym'               => sprintf('%04d-%02d', $yr, $m),
                    'year'             => $yr,
                    'month'            => $m,
                    'public'           => '0.00',
                    'occupational'     => '0.00',
                    'private_taxable'  => '0.00',
                    'private_tax_free' => '0.00',
                    'taxable'          => '0.00',
                    'tax_free'         => '0.00',
                ];
            }
        }

        // Steg 2: Månadsvis simulering i nominell bas (med avgifter, avkastningsskatt, arvsvinst, trad & 2025-händelser)
        $accountsPlanOut = [];
        $totalProjectedContributions = '0.00';

        foreach ($prepared as $p) {
            $startIdx = $p['start_idx'];
            $cat = $p['pension_category'];
            $sub = $p['pension_subtype'];
            $isTaxFree = (bool) $p['is_tax_free_payout'];
            $monthlyFactor = $p['monthly_factor'];
            $hasGrowth = bccomp($p['monthly_rate'], '0', self::WORK_SCALE) !== 0;
            $contribAmt = $p['monthly_contribution_sek'];
            $hasContrib = bccomp($contribAmt, '0.00', 2) > 0;
            $contribEndIdx = $p['effective_contrib_end_idx'];

            $capFeeM = bccomp($p['capital_fee_pct'], '0.000', 3) > 0
                ? bcdiv(bcdiv($p['capital_fee_pct'], '100', self::WORK_SCALE), '12', self::WORK_SCALE)
                : '0.000000000000';
            $fixedFeeMonthlyBase = bccomp($p['fixed_annual_fee_sek'], '0.00', 2) > 0
                ? bcdiv($p['fixed_annual_fee_sek'], '12', self::WORK_SCALE)
                : '0.000000000000';
            $hasFixedFee = bccomp($fixedFeeMonthlyBase, '0', self::WORK_SCALE) > 0;
            $hasRepProt = (bool) $p['has_repayment_protection'];
            $ownerSlr = (string) $p['owner_slr_rate_pct'];
            $hasSlrTax = $hasMacroCols && bccomp($ownerSlr, '0.00', 2) >= 0 && ($cat !== 'PUBLIC') && ($isTaxFree || $sub !== 'DEFINED_BENEFIT');
            $birthIdx = $p['birth_idx'];
            $hasFastPath = !$hasMacroCols;

            $simStartIdx = min($currentIdx, $windowStartIdx);
            $simEndIdx = $windowEndIdx;

            $projectedStartCapital = null;
            $projectedEndCapital = null;
            $estimatedInitialPayout = null;
            $projectedContribTotal = '0.00';
            $effectiveDivisorOut = $p['effective_divisor'];
            $payoutEndMonthOut = $p['payout_end_month'];

            if ($p['uses_defined_benefit']) {
                $basePmt = $p['effective_db_monthly_sek'];
                $runningPmt = bcadd($basePmt, '0', self::WORK_SCALE);
                $projectedStartCapital = $startIdx !== null ? '0.00' : null;
                $projectedEndCapital = '0.00';

                if ($startIdx !== null) {
                    $loopStart = max($currentIdx, $startIdx <= $currentIdx ? $startIdx : $currentIdx);
                    $loopEnd = $simEndIdx;
                    $dbEndIdx = $p['end_idx'];
                    for ($idx = $loopStart; $idx <= $loopEnd; $idx++) {
                        if ($idx > $currentIdx) {
                            if ($hasInflation) {
                                $runningPmt = bcmul($runningPmt, $inflMonthlyFactor, self::WORK_SCALE);
                            }
                            if ($hasGrowth) {
                                $runningPmt = bcmul($runningPmt, $monthlyFactor, self::WORK_SCALE);
                            }
                        }
                        if ($idx < $startIdx) {
                            continue;
                        }
                        if ($dbEndIdx !== null && $idx > $dbEndIdx) {
                            continue;
                        }
                        $inflAt = $inflFactorByIdx[$idx] ?? '1.000000000000';
                        $pmtNomRounded = DecimalMath::round($runningPmt, 2);
                        $pmtDispRounded = ($isRealMode && $hasInflation)
                            ? DecimalMath::round(bcdiv($runningPmt, $inflAt, self::WORK_SCALE), 2)
                            : $pmtNomRounded;
                        if ($idx === $startIdx) {
                            $estimatedInitialPayout = $pmtDispRounded;
                        }
                        if ($idx >= $windowStartIdx && $idx <= $windowEndIdx) {
                            $this->addMonthlyPayout($monthlyBuckets[$idx], $cat, $isTaxFree, $pmtDispRounded);
                            $yrK = $monthlyBuckets[$idx]['year'];
                            $this->addMonthlyPayout($yearlyNomBuckets[$yrK], $cat, $isTaxFree, $pmtNomRounded);
                        }
                    }

                    if ($startIdx > $simEndIdx) {
                        $monthsFromNow = max(0, $startIdx - $currentIdx);
                        $estExact = bcadd($basePmt, '0', self::WORK_SCALE);
                        if ($monthsFromNow > 0 && $hasGrowth) {
                            $factorToStart = $this->bcPowInt($monthlyFactor, $monthsFromNow, self::WORK_SCALE);
                            $estExact = bcmul($estExact, $factorToStart, self::WORK_SCALE);
                        }
                        if ($monthsFromNow > 0 && !$isRealMode && $hasInflation) {
                            $estExact = bcmul($estExact, $inflFactorByIdx[$startIdx] ?? '1.000000000000', self::WORK_SCALE);
                        }
                        $estimatedInitialPayout = DecimalMath::round($estExact, 2);
                    } elseif ($estimatedInitialPayout === null) {
                        $estimatedInitialPayout = DecimalMath::round($basePmt, 2);
                    }
                }
            } elseif ($cat === 'PUBLIC' && $p['payout_duration_type'] === 'LIFETIME') {
                // Allmän pension (Inkomstpension & Premiepension) med stöd för flerstegs-, del- och pausbart uttag (0/25/50/75/100 %)
                // samt fortsatt jobbonärs-intjänande med årlig januari-omräkning.
                $remCap = bcadd($p['current_capital_sek'], '0', self::WORK_SCALE);
                $effSchedule = $p['effective_schedule'];
                $isIncomePension = ($sub === 'INCOME_PENSION');
                $divOverride = $p['divisor_override'];

                $hasStartedPayout = false;
                $prevActivePct = 0;
                $activeMonthlyExact = '0.000000000000';
                $hadContribSinceRecalc = false;

                // Följsamhetsindexering för Inkomstpension under uttag (nominellt):
                // eftersom delningstalet redan har 1,60 % förskottsränta inbakad ska utbetalningen
                // räknas upp med (expected_annual_return_pct - 1,60 %) nominellt (före real deflatering).
                $incomePayoutMonthlyFactor = '1.000000000000';
                if ($hasMacroCols && $isIncomePension) {
                    $effectiveIncomePayoutPct = bcsub($p['expected_annual_return_pct'], '1.60', 2);
                    if (bccomp($effectiveIncomePayoutPct, '0.00', 2) !== 0) {
                        $effRateDec = DecimalMath::div($effectiveIncomePayoutPct, '100', self::WORK_SCALE);
                        $incomePayoutMonthlyFactor = bcadd('1', $this->computeMonthlyRate($effRateDec), self::WORK_SCALE);
                    }
                }

                if ($startIdx !== null && $startIdx <= $currentIdx) {
                    $projectedStartCapital = DecimalMath::round($remCap, 2);
                }

                $loopStart = max($currentIdx, $simStartIdx);
                $loopEnd = $simEndIdx;
                if ($startIdx !== null && $startIdx > $simEndIdx) {
                    $loopEnd = min($startIdx, $currentIdx + self::MAX_SIM_MONTHS_AHEAD);
                }

                for ($idx = $loopStart; $idx <= $loopEnd; $idx++) {
                    $inflAt = $inflFactorByIdx[$idx] ?? '1.000000000000';
                    $activePct = 0;
                    foreach ($effSchedule as $st) {
                        if ($st['idx'] <= $idx) {
                            $activePct = (int) $st['payout_pct'];
                        } else {
                            break;
                        }
                    }

                    $contribThisMonthReal = ($hasContrib && $contribEndIdx !== null && $idx <= $contribEndIdx) ? $contribAmt : '0.00';
                    $contribThisMonthNom = ($hasInflation && bccomp($contribThisMonthReal, '0.00', 2) > 0)
                        ? bcmul($contribThisMonthReal, $inflAt, self::WORK_SCALE)
                        : $contribThisMonthReal;

                    if (bccomp($contribThisMonthReal, '0.00', 2) > 0) {
                        $contribDisp = $isRealMode ? $contribThisMonthReal : DecimalMath::round($contribThisMonthNom, 2);
                        $projectedContribTotal = bcadd($projectedContribTotal, $contribDisp, 2);
                        if ($hasStartedPayout || $activePct > 0) {
                            $hadContribSinceRecalc = true;
                        }
                    }

                    $capBefore = bcadd($remCap, $contribThisMonthNom, self::WORK_SCALE);
                    if ($hasGrowth && bccomp($capBefore, '0', self::WORK_SCALE) > 0) {
                        $capBefore = bcmul($capBefore, $monthlyFactor, self::WORK_SCALE);
                    }

                    $pmtNomRounded = '0.00';
                    $pmtDispRounded = '0.00';
                    if ($activePct === 0) {
                        $remCap = bccomp($capBefore, '0', self::WORK_SCALE) > 0 ? $capBefore : '0.000000000000';
                        $activeMonthlyExact = '0.000000000000';
                        $prevActivePct = 0;
                        if (!$hasStartedPayout && $startIdx !== null && $idx === $startIdx - 1) {
                            $projectedStartCapital = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                : DecimalMath::round($remCap, 2);
                        }
                    } else {
                        if (!$hasStartedPayout && $projectedStartCapital === null) {
                            $projectedStartCapital = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                : DecimalMath::round($remCap, 2);
                        }
                        $stepChanged = ($activePct !== $prevActivePct);
                        $janJobbonarRecalc = ($hasStartedPayout && ($idx % 12) === 0 && $hadContribSinceRecalc);

                        if ($stepChanged || $janJobbonarRecalc) {
                            $ageYears = $birthIdx !== null
                                ? (($idx - $birthIdx) / 12.0)
                                : ($startIdx !== null ? (65.0 + (($idx - $startIdx) / 12.0)) : 65.0);
                            $divStr = $this->resolveDivisorForAge($ageYears, $isIncomePension, $divOverride);
                            $divMonths = bcmul($divStr, '12', self::WORK_SCALE);
                            $fullMonthly = (bccomp($capBefore, '0', self::WORK_SCALE) > 0 && bccomp($divMonths, '0', self::WORK_SCALE) > 0)
                                ? bcdiv($capBefore, $divMonths, self::WORK_SCALE)
                                : '0.000000000000';
                            $pctFactor = bcdiv((string) $activePct, '100', self::WORK_SCALE);
                            $activeMonthlyExact = bcmul($fullMonthly, $pctFactor, self::WORK_SCALE);
                            if (!$hasStartedPayout) {
                                $estimatedInitialPayout = ($isRealMode && $hasInflation)
                                    ? DecimalMath::round(bcdiv($activeMonthlyExact, $inflAt, self::WORK_SCALE), 2)
                                    : DecimalMath::round($activeMonthlyExact, 2);
                                $effectiveDivisorOut = $divStr;
                            }
                            $hadContribSinceRecalc = false;
                        } else {
                            if ($hasMacroCols && $isIncomePension) {
                                // Inkomstpension under uttag: följsamhetsindexering (nominell avkastning minus 1,60 % förskottsränta)
                                if ($incomePayoutMonthlyFactor !== '1.000000000000') {
                                    $activeMonthlyExact = bcmul($activeMonthlyExact, $incomePayoutMonthlyFactor, self::WORK_SCALE);
                                }
                            } elseif ($hasGrowth) {
                                // Premiepension (rent livslängdsdelningstal utan förskottsränta): växer med nominell avkastning
                                $activeMonthlyExact = bcmul($activeMonthlyExact, $monthlyFactor, self::WORK_SCALE);
                            }
                        }

                        $pmtNomRounded = DecimalMath::round($activeMonthlyExact, 2);
                        $pmtDispRounded = ($isRealMode && $hasInflation)
                            ? DecimalMath::round(bcdiv($activeMonthlyExact, $inflAt, self::WORK_SCALE), 2)
                            : $pmtNomRounded;
                        $afterPmt = bcsub($capBefore, $pmtNomRounded, self::WORK_SCALE);
                        $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                        $hasStartedPayout = true;
                        $prevActivePct = $activePct;
                    }

                    if ($idx >= $windowStartIdx && $idx <= $windowEndIdx) {
                        if (bccomp($pmtNomRounded, '0', 2) > 0) {
                            $this->addMonthlyPayout($monthlyBuckets[$idx], $cat, $isTaxFree, $pmtDispRounded);
                            $yrK = $monthlyBuckets[$idx]['year'];
                            $this->addMonthlyPayout($yearlyNomBuckets[$yrK], $cat, $isTaxFree, $pmtNomRounded);
                        }
                        if (($idx % 12) === 11) {
                            $yrKey = intdiv($idx, 12);
                            if (isset($yearlyRemainingCap[$yrKey])) {
                                $capDisp = ($isRealMode && $hasInflation)
                                    ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                    : DecimalMath::round($remCap, 2);
                                $yearlyRemainingCap[$yrKey] = bcadd($yearlyRemainingCap[$yrKey], $capDisp, 2);
                            }
                        }
                        if ($idx === $windowEndIdx) {
                            $projectedEndCapital = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                : DecimalMath::round($remCap, 2);
                        }
                    }
                }

                if ($projectedStartCapital === null && $startIdx !== null) {
                    $endInfl = $inflFactorByIdx[$loopEnd] ?? '1.000000000000';
                    $projectedStartCapital = ($isRealMode && $hasInflation)
                        ? DecimalMath::round(bcdiv($remCap, $endInfl, self::WORK_SCALE), 2)
                        : DecimalMath::round($remCap, 2);
                }
                if ($projectedEndCapital === null) {
                    $endInfl = $inflFactorByIdx[$loopEnd] ?? '1.000000000000';
                    $projectedEndCapital = ($isRealMode && $hasInflation)
                        ? DecimalMath::round(bcdiv($remCap, $endInfl, self::WORK_SCALE), 2)
                        : DecimalMath::round($remCap, 2);
                }
            } else {
                // Kapitalbaserat konto (OCCUPATIONAL / PRIVATE / PUBLIC FIXED_YEARS)
                // Stöder: bruttoavkastning, kapitalavgift, fast avgift, avkastningsskatt, arvsvinst,
                // trad-prognosränta & garantigolv samt 2025 års PAUSE / EXTEND-händelser.
                $remCap = bcadd($p['current_capital_sek'], '0', self::WORK_SCALE);
                $lifetimePmtExact = null;
                $tradPmtExact = null;
                $monthlyYieldTax = '0.000000000000';
                $divisorMonthsInt = ($p['effective_divisor'] !== null && DecimalMath::compare($p['effective_divisor'], '0', 4) > 0)
                    ? max(1, (int) round((float) bcmul($p['effective_divisor'], '12', 4)))
                    : null;
                $divisorMonths = $divisorMonthsInt !== null ? (string) $divisorMonthsInt : null;

                $isTradWithForecast = ($sub === 'TRADITIONAL' && $p['forecast_rate_pct'] !== null && $p['forecast_monthly_rate'] !== null);
                $guaranteedFloor = $p['guaranteed_monthly_sek'];
                $pausedIdxSet = $p['paused_idx_set'];
                $extendIdxMap = $p['extend_idx_map'];
                $remainingMonths = ($p['payout_duration_type'] === 'FIXED_YEARS' && $p['payout_duration_years'] !== null)
                    ? max(1, ((int) $p['payout_duration_years']) * 12)
                    : null;
                $wasPaused = false;
                $hasStartedPayout = false;
                $lastActivePayoutIdx = null;

                if ($startIdx !== null && $startIdx <= $currentIdx) {
                    $projectedStartCapital = DecimalMath::round($remCap, 2);
                }

                $loopStart = max($currentIdx, $simStartIdx);
                $loopEnd = $simEndIdx;
                if ($startIdx !== null && $startIdx > $simEndIdx) {
                    $loopEnd = min($startIdx, $currentIdx + self::MAX_SIM_MONTHS_AHEAD);
                }

                for ($idx = $loopStart; $idx <= $loopEnd; $idx++) {
                    $inflAt = $inflFactorByIdx[$idx] ?? '1.000000000000';

                    // Årlig avkastningsskatt (beräknas på 1 jan-kapitalet / startkapitalet)
                    if ($hasSlrTax && ($idx === $loopStart || ($idx % 12) === 0)) {
                        $annualYTax = $taxSvc->calculateAnnualYieldTax(
                            DecimalMath::round($remCap, 2),
                            $ownerSlr,
                            $cat,
                            $isTaxFree,
                            $sub
                        );
                        $monthlyYieldTax = bcdiv($annualYTax, '12', self::WORK_SCALE);
                    }

                    // Åldersbaserad arvsvinst vid avbockat återbetalningsskydd
                    $inhGainM = '0.000000000000';
                    if (!$hasRepProt && !$hasFastPath) {
                        $ageYears = $birthIdx !== null
                            ? (($idx - $birthIdx) / 12.0)
                            : ($startIdx !== null ? (65.0 + (($idx - $startIdx) / 12.0)) : 60.0);
                        $inhAnnualPct = $taxSvc->getAnnualInheritanceGainPct($ageYears, false, $cat, $sub);
                        if (bccomp($inhAnnualPct, '0.0000', 4) > 0) {
                            $inhGainM = bcdiv(bcdiv($inhAnnualPct, '100', self::WORK_SCALE), '12', self::WORK_SCALE);
                        }
                    }

                    // Netto månadsfaktor: 1 + (r_gross_m + arvsvinst_m - kapitalavgift_m)
                    $netRateM = bcsub(bcadd($p['monthly_rate'], $inhGainM, self::WORK_SCALE), $capFeeM, self::WORK_SCALE);
                    $netMonthlyFactor = bcadd('1', $netRateM, self::WORK_SCALE);
                    $fixedFeeM = $hasFixedFee
                        ? ($hasInflation ? bcmul($fixedFeeMonthlyBase, $inflAt, self::WORK_SCALE) : $fixedFeeMonthlyBase)
                        : '0.000000000000';

                    $contribThisMonthReal = ($hasContrib && $contribEndIdx !== null && $idx <= $contribEndIdx) ? $contribAmt : '0.00';
                    $contribThisMonthNom = ($hasInflation && bccomp($contribThisMonthReal, '0.00', 2) > 0)
                        ? bcmul($contribThisMonthReal, $inflAt, self::WORK_SCALE)
                        : $contribThisMonthReal;

                    $applyCapitalStep = static function (string $cap) use ($netMonthlyFactor, $fixedFeeM, $monthlyYieldTax): string {
                        $next = bccomp($cap, '0', self::WORK_SCALE) > 0
                            ? bcmul($cap, $netMonthlyFactor, self::WORK_SCALE)
                            : $cap;
                        if (bccomp($fixedFeeM, '0', self::WORK_SCALE) > 0) {
                            $next = bcsub($next, $fixedFeeM, self::WORK_SCALE);
                        }
                        if (bccomp($monthlyYieldTax, '0', self::WORK_SCALE) > 0) {
                            $next = bcsub($next, $monthlyYieldTax, self::WORK_SCALE);
                        }
                        return bccomp($next, '0', self::WORK_SCALE) > 0 ? $next : '0.000000000000';
                    };

                    $pmtNomRounded = '0.00';
                    $pmtDispRounded = '0.00';

                    if ($startIdx === null) {
                        if (bccomp($contribThisMonthReal, '0.00', 2) > 0) {
                            $remCap = bcadd($remCap, $contribThisMonthNom, self::WORK_SCALE);
                            $contribDisp = $isRealMode ? $contribThisMonthReal : DecimalMath::round($contribThisMonthNom, 2);
                            $projectedContribTotal = bcadd($projectedContribTotal, $contribDisp, 2);
                        }
                        if ($idx > $currentIdx) {
                            $remCap = $applyCapitalStep($remCap);
                        }
                    } elseif ($idx < $startIdx) {
                        if (bccomp($contribThisMonthReal, '0.00', 2) > 0) {
                            $remCap = bcadd($remCap, $contribThisMonthNom, self::WORK_SCALE);
                            $contribDisp = $isRealMode ? $contribThisMonthReal : DecimalMath::round($contribThisMonthNom, 2);
                            $projectedContribTotal = bcadd($projectedContribTotal, $contribDisp, 2);
                        }
                        $remCap = $applyCapitalStep($remCap);
                        if ($idx === $startIdx - 1) {
                            $projectedStartCapital = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                : DecimalMath::round($remCap, 2);
                        }
                    } else {
                        // Uttagsfas (idx >= startIdx)
                        if (bccomp($contribThisMonthReal, '0.00', 2) > 0) {
                            $remCap = bcadd($remCap, $contribThisMonthNom, self::WORK_SCALE);
                            $contribDisp = $isRealMode ? $contribThisMonthReal : DecimalMath::round($contribThisMonthNom, 2);
                            $projectedContribTotal = bcadd($projectedContribTotal, $contribDisp, 2);
                        }

                        // Kontrollera 2025 års EXTEND-händelse
                        $hadExtend = false;
                        if ($p['payout_duration_type'] === 'FIXED_YEARS' && isset($extendIdxMap[$idx])) {
                            $newRemMonths = $extendIdxMap[$idx] * 12;
                            if ($remainingMonths === null || $newRemMonths >= $remainingMonths) {
                                $remainingMonths = $newRemMonths;
                                $hadExtend = true;
                            }
                        }

                        $isPaused = isset($pausedIdxSet[$idx]);
                        $capBefore = $applyCapitalStep($remCap);

                        if ($isPaused) {
                            // Paus (2025 års regler): 0 kr utbetalning, remainingMonths minskar INTE, kapitalet fortsätter växa
                            $pmtNomRounded = '0.00';
                            $pmtDispRounded = '0.00';
                            $remCap = $capBefore;
                            $wasPaused = true;
                        } elseif ($p['payout_duration_type'] === 'FIXED_YEARS' && $remainingMonths !== null) {
                            if ($remainingMonths > 0) {
                                if ($remainingMonths === 1) {
                                    $pmtExact = $capBefore;
                                    if ($guaranteedFloor !== null && bccomp($pmtExact, $guaranteedFloor, self::WORK_SCALE) < 0) {
                                        $pmtExact = bcadd($guaranteedFloor, '0', self::WORK_SCALE);
                                    }
                                    $pmtNomRounded = DecimalMath::round($pmtExact, 2);
                                    $remCap = '0.000000000000';
                                } elseif ($isTradWithForecast) {
                                    $needRecalc = (!$hasStartedPayout || $wasPaused || $hadExtend || ($idx % 12) === 0 || $tradPmtExact === null);
                                    if ($needRecalc) {
                                        $tradPmtExact = $this->computeMonthlyAnnuity(
                                            $capBefore,
                                            (string) $p['forecast_monthly_rate'],
                                            $remainingMonths
                                        );
                                        if ($guaranteedFloor !== null && bccomp($tradPmtExact, $guaranteedFloor, self::WORK_SCALE) < 0) {
                                            $tradPmtExact = bcadd($guaranteedFloor, '0', self::WORK_SCALE);
                                        }
                                    }
                                    $pmtNomRounded = DecimalMath::round($tradPmtExact, 2);
                                    $afterPmt = bcsub($capBefore, $pmtNomRounded, self::WORK_SCALE);
                                    $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                                } else {
                                    $pmtExact = bccomp($capBefore, '0', self::WORK_SCALE) > 0
                                        ? bcdiv($capBefore, (string) $remainingMonths, self::WORK_SCALE)
                                        : '0.000000000000';
                                    if ($guaranteedFloor !== null && bccomp($pmtExact, $guaranteedFloor, self::WORK_SCALE) < 0) {
                                        $pmtExact = bcadd($guaranteedFloor, '0', self::WORK_SCALE);
                                    }
                                    $pmtNomRounded = DecimalMath::round($pmtExact, 2);
                                    $afterPmt = bcsub($capBefore, $pmtNomRounded, self::WORK_SCALE);
                                    $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                                }

                                $pmtDispRounded = ($isRealMode && $hasInflation)
                                    ? DecimalMath::round(bcdiv($pmtNomRounded, $inflAt, self::WORK_SCALE), 2)
                                    : $pmtNomRounded;
                                if (!$hasStartedPayout) {
                                    $estimatedInitialPayout = $pmtDispRounded;
                                    $hasStartedPayout = true;
                                }
                                $lastActivePayoutIdx = $idx;
                                $remainingMonths--;
                                $wasPaused = false;
                            } else {
                                $pmtNomRounded = '0.00';
                                $pmtDispRounded = '0.00';
                                $remCap = '0.000000000000';
                            }
                        } else {
                            // LIFETIME (delningstalsmodell)
                            if ($isTradWithForecast) {
                                $needRecalc = (!$hasStartedPayout || $wasPaused || ($idx % 12) === 0 || $tradPmtExact === null);
                                if ($needRecalc && $divisorMonthsInt !== null) {
                                    $tradPmtExact = $this->computeMonthlyAnnuity(
                                        $capBefore,
                                        (string) $p['forecast_monthly_rate'],
                                        $divisorMonthsInt
                                    );
                                    if ($guaranteedFloor !== null && bccomp($tradPmtExact, $guaranteedFloor, self::WORK_SCALE) < 0) {
                                        $tradPmtExact = bcadd($guaranteedFloor, '0', self::WORK_SCALE);
                                    }
                                }
                                $pmtNomRounded = $tradPmtExact !== null ? DecimalMath::round($tradPmtExact, 2) : '0.00';
                            } else {
                                if ($lifetimePmtExact === null || $wasPaused) {
                                    $lifetimePmtExact = ($divisorMonths !== null && bccomp($capBefore, '0', self::WORK_SCALE) > 0)
                                        ? bcdiv($capBefore, $divisorMonths, self::WORK_SCALE)
                                        : '0.000000000000';
                                } else {
                                    $lifetimePmtExact = bcmul($lifetimePmtExact, $netMonthlyFactor, self::WORK_SCALE);
                                }
                                if ($guaranteedFloor !== null && bccomp($lifetimePmtExact, $guaranteedFloor, self::WORK_SCALE) < 0) {
                                    $lifetimePmtExact = bcadd($guaranteedFloor, '0', self::WORK_SCALE);
                                }
                                $pmtNomRounded = DecimalMath::round($lifetimePmtExact, 2);
                            }

                            $pmtDispRounded = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($pmtNomRounded, $inflAt, self::WORK_SCALE), 2)
                                : $pmtNomRounded;
                            if (!$hasStartedPayout) {
                                $estimatedInitialPayout = $pmtDispRounded;
                                $hasStartedPayout = true;
                            }
                            $afterPmt = bcsub($capBefore, $pmtNomRounded, self::WORK_SCALE);
                            $remCap = bccomp($afterPmt, '0', self::WORK_SCALE) > 0 ? $afterPmt : '0.000000000000';
                            $wasPaused = false;
                        }
                    }

                    if ($idx >= $windowStartIdx && $idx <= $windowEndIdx) {
                        if ($startIdx !== null && bccomp($pmtNomRounded, '0', 2) > 0) {
                            $this->addMonthlyPayout($monthlyBuckets[$idx], $cat, $isTaxFree, $pmtDispRounded);
                            $yrK = $monthlyBuckets[$idx]['year'];
                            $this->addMonthlyPayout($yearlyNomBuckets[$yrK], $cat, $isTaxFree, $pmtNomRounded);
                        }
                        if (($idx % 12) === 11) {
                            $yrKey = intdiv($idx, 12);
                            if (isset($yearlyRemainingCap[$yrKey])) {
                                $capDisp = ($isRealMode && $hasInflation)
                                    ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                    : DecimalMath::round($remCap, 2);
                                $yearlyRemainingCap[$yrKey] = bcadd($yearlyRemainingCap[$yrKey], $capDisp, 2);
                            }
                        }
                        if ($idx === $windowEndIdx) {
                            $projectedEndCapital = ($isRealMode && $hasInflation)
                                ? DecimalMath::round(bcdiv($remCap, $inflAt, self::WORK_SCALE), 2)
                                : DecimalMath::round($remCap, 2);
                        }
                    }
                }

                // Uppdatera payout_end_month om PAUSE/EXTEND flyttade sista utbetalningsmånad
                if ($p['payout_duration_type'] === 'FIXED_YEARS' && $startIdx !== null && $p['payout_events'] !== []) {
                    if ($remainingMonths !== null && $remainingMonths === 0 && $lastActivePayoutIdx !== null) {
                        $payoutEndMonthOut = $this->indexToYm($lastActivePayoutIdx);
                    } elseif ($remainingMonths !== null && $remainingMonths > 0) {
                        // Beräkna faktisk slutmånad inkl. framtida pauser/förlängningar
                        $simEndCursor = $loopEnd + 1;
                        $simRem = $remainingMonths;
                        $guard = 0;
                        while ($simRem > 0 && $guard < 900) {
                            if (isset($extendIdxMap[$simEndCursor])) {
                                $reqM = $extendIdxMap[$simEndCursor] * 12;
                                if ($reqM >= $simRem) {
                                    $simRem = $reqM;
                                }
                            }
                            if (!isset($pausedIdxSet[$simEndCursor])) {
                                $simRem--;
                                if ($simRem === 0) {
                                    $payoutEndMonthOut = $this->indexToYm($simEndCursor);
                                    break;
                                }
                            }
                            $simEndCursor++;
                            $guard++;
                        }
                    }
                }

                if ($projectedStartCapital === null && $startIdx !== null) {
                    $endInfl = $inflFactorByIdx[$loopEnd] ?? '1.000000000000';
                    $projectedStartCapital = ($isRealMode && $hasInflation)
                        ? DecimalMath::round(bcdiv($remCap, $endInfl, self::WORK_SCALE), 2)
                        : DecimalMath::round($remCap, 2);
                }
                if ($projectedEndCapital === null) {
                    $endInfl = $inflFactorByIdx[$loopEnd] ?? '1.000000000000';
                    $projectedEndCapital = ($isRealMode && $hasInflation)
                        ? DecimalMath::round(bcdiv($remCap, $endInfl, self::WORK_SCALE), 2)
                        : DecimalMath::round($remCap, 2);
                }
            }

            $totalProjectedContributions = bcadd($totalProjectedContributions, $projectedContribTotal, 2);

            $outItem = [
                'account_id'                        => $p['account_id'],
                'display_name'                      => $p['display_name'],
                'institution'                       => $p['institution'],
                'account_number_masked'             => $p['account_number_masked'],
                'owner_user_id'                     => $p['owner_user_id'],
                'owner_name'                        => $p['owner_name'],
                'is_owner'                          => $p['is_owner'],
                'current_value_sek'                 => $p['current_value_sek'],
                'current_capital_sek'               => $p['current_capital_sek'],
                'pension_category'                  => $p['pension_category'],
                'pension_subtype'                   => $p['pension_subtype'],
                'expected_annual_return_pct'        => $p['expected_annual_return_pct'],
                'payout_start_month'                => $p['payout_start_month'],
                'payout_duration_type'              => $p['payout_duration_type'],
                'payout_duration_years'             => $p['payout_duration_years'],
                'divisor_override'                  => $p['divisor_override'],
                'fixed_monthly_payout_sek'          => $p['fixed_monthly_payout_sek'],
                'is_tax_free_payout'                => $isTaxFree,
                'capital_fee_pct'                   => $p['capital_fee_pct'],
                'fixed_annual_fee_sek'              => $p['fixed_annual_fee_sek'],
                'has_repayment_protection'          => $p['has_repayment_protection'],
                'forecast_rate_pct'                 => $p['forecast_rate_pct'],
                'guaranteed_monthly_sek'            => $p['guaranteed_monthly_sek'],
                'payout_events'                     => $p['payout_events'],
                'contribution_mode'                 => $p['contribution_mode'],
                'contribution_monthly_sek'          => $p['contribution_monthly_sek'],
                'contribution_salary_pct'           => $p['contribution_salary_pct'],
                'contribution_end_month'            => $p['contribution_end_month'],
                'target_monthly_pension_sek'        => $p['target_monthly_pension_sek'],
                'monthly_contribution_sek'          => $p['monthly_contribution_sek'],
                'auto_contribution_end_month'       => $p['auto_contribution_end_month'],
                'effective_contribution_end_month'  => $p['effective_contribution_end_month'],
                'projected_contributions_total_sek' => $projectedContribTotal,
                'projected_capital_at_start_sek'    => $projectedStartCapital,
                'projected_start_capital_sek'       => $projectedStartCapital,
                'projected_end_capital_sek'         => $projectedEndCapital,
                'estimated_monthly_payout_sek'      => $estimatedInitialPayout,
                'effective_divisor'                 => $effectiveDivisorOut,
                'payout_end_month'                  => $payoutEndMonthOut,
                'payout_schedule'                   => $p['payout_schedule'],
                'rationale'                         => $p['rationale'] ?? null,
            ];

            if ($startIdx === null) {
                $unplanned[] = $outItem;
            }
            $accountsPlanOut[] = $outItem;
        }

        // Steg 3: Aggregera per år och kör svensk inkomstskattemodul (eller platt override)
        $yearlyAcc = [];
        foreach ($monthlyBuckets as $b) {
            $yr = $b['year'];
            if (!isset($yearlyAcc[$yr])) {
                $yearlyAcc[$yr] = [
                    'public'           => '0.00',
                    'occupational'     => '0.00',
                    'private_taxable'  => '0.00',
                    'private_tax_free' => '0.00',
                    'taxable'          => '0.00',
                    'tax_free'         => '0.00',
                    'total'            => '0.00',
                    'months'           => 0,
                ];
            }
            $tot = bcadd($b['taxable'], $b['tax_free'], 2);
            $yearlyAcc[$yr]['public'] = bcadd($yearlyAcc[$yr]['public'], $b['public'], 2);
            $yearlyAcc[$yr]['occupational'] = bcadd($yearlyAcc[$yr]['occupational'], $b['occupational'], 2);
            $yearlyAcc[$yr]['private_taxable'] = bcadd($yearlyAcc[$yr]['private_taxable'], $b['private_taxable'], 2);
            $yearlyAcc[$yr]['private_tax_free'] = bcadd($yearlyAcc[$yr]['private_tax_free'], $b['private_tax_free'], 2);
            $yearlyAcc[$yr]['taxable'] = bcadd($yearlyAcc[$yr]['taxable'], $b['taxable'], 2);
            $yearlyAcc[$yr]['tax_free'] = bcadd($yearlyAcc[$yr]['tax_free'], $b['tax_free'], 2);
            $yearlyAcc[$yr]['total'] = bcadd($yearlyAcc[$yr]['total'], $tot, 2);
            $yearlyAcc[$yr]['months']++;
        }

        $yearlySummary = [];
        $yearTaxMeta = [];
        $taxWarningYears = [];
        $refBreakEvenMonthly = null;
        $salaryRealMonthly = $activeProfile['monthly_gross_salary_sek'] ?? '0.00';
        $hasSalary = bccomp((string) $salaryRealMonthly, '0.00', 2) > 0;

        foreach ($yearlyAcc as $yr => $acc) {
            $mCount = max(1, (int) $acc['months']);
            $privateComb = bcadd($acc['private_taxable'], $acc['private_tax_free'], 2);
            $ageAtYearEnd = $activeBirthYear !== null ? ($yr - $activeBirthYear) : null;
            $midIdx = $this->ymToIndex(sprintf('%04d-06', $yr));
            $yearInfl = $inflFactorByIdx[$midIdx] ?? '1.000000000000';

            // Beräkna bruttolön under kalenderåret (för månader <= work_end_month)
            $salaryAnnualNom = '0.00';
            $salaryAnnualDisp = '0.00';
            if ($hasSalary && $activeWorkEndIdx !== null) {
                for ($m = 1; $m <= 12; $m++) {
                    $mIdx = $this->ymToIndex(sprintf('%04d-%02d', $yr, $m));
                    if ($mIdx <= $activeWorkEndIdx) {
                        $mInfl = $inflFactorByIdx[$mIdx] ?? '1.000000000000';
                        $mSalNom = $hasInflation ? bcmul((string) $salaryRealMonthly, $mInfl, self::WORK_SCALE) : (string) $salaryRealMonthly;
                        $salaryAnnualNom = bcadd($salaryAnnualNom, DecimalMath::round($mSalNom, 2), 2);
                        $salaryAnnualDisp = bcadd($salaryAnnualDisp, (string) $salaryRealMonthly, 2);
                    }
                }
            }

            $annualTaxDisp = null;
            $annualStateTaxDisp = '0.00';
            $annualNetDisp = null;
            $effTaxRatePct = null;
            $isAboveStateTax = false;
            $breakEvenDispMonthly = null;
            $hasEnhancedGa = ($ageAtYearEnd !== null && $ageAtYearEnd >= $activeTargetAge);

            if ($usesSwedishTaxModule) {
                $thrNom = $hasInflation
                    ? DecimalMath::round(bcmul((string) $activeProfile['state_tax_threshold_sek'], $yearInfl, self::WORK_SCALE), 2)
                    : (string) $activeProfile['state_tax_threshold_sek'];
                $pbbNom = $hasInflation
                    ? DecimalMath::round(bcmul((string) $activeProfile['pbb_sek'], $yearInfl, self::WORK_SCALE), 2)
                    : (string) $activeProfile['pbb_sek'];
                $pensionTaxableNom = $yearlyNomBuckets[$yr]['taxable'] ?? '0.00';

                $taxRes = $taxSvc->calculateAnnualIncomeTax(
                    $pensionTaxableNom,
                    $salaryAnnualNom,
                    $ageAtYearEnd,
                    $activeTargetAge,
                    (string) $activeProfile['municipal_tax_rate_pct'],
                    $thrNom,
                    $pbbNom
                );

                $taxTotalNom = $taxRes['total_tax_sek'];
                $stateTaxNom = $taxRes['state_tax_sek'];
                $breakEvenNomM = $taxRes['break_even_gross_monthly_sek'];
                $isAboveStateTax = (bool) $taxRes['is_above_state_tax_threshold'];
                $effTaxRatePct = $taxRes['effective_tax_rate_pct'];
                $hasEnhancedGa = (bool) $taxRes['has_enhanced_basic_deduction'];

                $annualTaxDisp = ($isRealMode && $hasInflation)
                    ? DecimalMath::round(bcdiv($taxTotalNom, $yearInfl, self::WORK_SCALE), 2)
                    : $taxTotalNom;
                $annualStateTaxDisp = ($isRealMode && $hasInflation)
                    ? DecimalMath::round(bcdiv($stateTaxNom, $yearInfl, self::WORK_SCALE), 2)
                    : $stateTaxNom;
                $breakEvenDispMonthly = ($isRealMode && $hasInflation)
                    ? DecimalMath::round(bcdiv($breakEvenNomM, $yearInfl, self::WORK_SCALE), 2)
                    : $breakEvenNomM;

                // Netto av pensionen (skattepliktig del beskattas med årets effektiva skattesats + 100 % av skattefri del)
                $effKeepFactor = bcsub('1', bcdiv($effTaxRatePct, '100', self::WORK_SCALE), self::WORK_SCALE);
                $pensionTaxPortion = DecimalMath::round(bcmul($acc['taxable'], bcdiv($effTaxRatePct, '100', self::WORK_SCALE), self::WORK_SCALE), 2);
                $annualNetDisp = bcadd(
                    DecimalMath::round(bcmul($acc['taxable'], $effKeepFactor, self::WORK_SCALE), 2),
                    $acc['tax_free'],
                    2
                );
                // Om det finns lön under året ska skatt-kolumnen spegla pensionsdelens skatt om endast pension visas —
                // men total skatt inklusive lön är viktig för brytpunkt. Spara pensionsspecifik skatt i avg_monthly_estimated_tax_sek när pension > 0, eller total skatt.
                $pensionTaxDisp = bccomp($salaryAnnualDisp, '0.00', 2) > 0 ? $pensionTaxPortion : $annualTaxDisp;

                if ($refBreakEvenMonthly === null && $hasEnhancedGa) {
                    $refBreakEvenMonthly = $breakEvenDispMonthly;
                }
                if ($isAboveStateTax && bccomp($acc['total'], '0.00', 2) > 0) {
                    $taxWarningYears[] = [
                        'year'                         => $yr,
                        'age_at_year_end'              => $ageAtYearEnd,
                        'state_tax_monthly_sek'        => DecimalMath::div($annualStateTaxDisp, (string) $mCount, 2),
                        'total_gross_monthly_sek'      => DecimalMath::div($acc['total'], (string) $mCount, 2),
                        'break_even_gross_monthly_sek' => $breakEvenDispMonthly,
                    ];
                }

                $yearTaxMeta[$yr] = [
                    'eff_tax_rate_pct'             => $effTaxRatePct,
                    'keep_factor'                  => $effKeepFactor,
                    'state_tax_monthly_sek'        => DecimalMath::div($annualStateTaxDisp, (string) $mCount, 2),
                    'is_above_state_tax_threshold' => $isAboveStateTax,
                    'break_even_gross_monthly_sek' => $breakEvenDispMonthly,
                ];
                $annualTaxDisp = $pensionTaxDisp;
            } elseif ($activeTaxKeepFactor !== null) {
                $effTaxRatePct = $activeTaxRatePct;
                $annualNetDisp = bcadd(
                    DecimalMath::round(bcmul($acc['taxable'], $activeTaxKeepFactor, self::WORK_SCALE), 2),
                    $acc['tax_free'],
                    2
                );
                $annualTaxDisp = bcsub($acc['taxable'], DecimalMath::round(bcmul($acc['taxable'], $activeTaxKeepFactor, self::WORK_SCALE), 2), 2);
                $yearTaxMeta[$yr] = [
                    'eff_tax_rate_pct'             => $effTaxRatePct,
                    'keep_factor'                  => $activeTaxKeepFactor,
                    'state_tax_monthly_sek'        => '0.00',
                    'is_above_state_tax_threshold' => false,
                    'break_even_gross_monthly_sek' => null,
                ];
            } else {
                $yearTaxMeta[$yr] = [
                    'eff_tax_rate_pct'             => null,
                    'keep_factor'                  => null,
                    'state_tax_monthly_sek'        => '0.00',
                    'is_above_state_tax_threshold' => false,
                    'break_even_gross_monthly_sek' => null,
                ];
            }

            $avgPubM = DecimalMath::div($acc['public'], (string) $mCount, 2);
            $avgOccM = DecimalMath::div($acc['occupational'], (string) $mCount, 2);
            $avgPrvTaxM = DecimalMath::div($acc['private_taxable'], (string) $mCount, 2);
            $avgTfM = DecimalMath::div($acc['tax_free'], (string) $mCount, 2);
            $avgTotM = DecimalMath::div($acc['total'], (string) $mCount, 2);
            $avgSalM = DecimalMath::div($salaryAnnualDisp, (string) $mCount, 2);
            $avgTaxM = $annualTaxDisp !== null ? DecimalMath::div($annualTaxDisp, (string) $mCount, 2) : null;
            $avgStateTaxM = DecimalMath::div($annualStateTaxDisp, (string) $mCount, 2);
            $avgNetM = $annualNetDisp !== null ? DecimalMath::div($annualNetDisp, (string) $mCount, 2) : null;

            $yearlySummary[] = [
                'year'                             => $yr,
                'age_at_year_end'                  => $ageAtYearEnd,
                'has_enhanced_basic_deduction'     => $hasEnhancedGa,
                'annual_public_sek'                => $acc['public'],
                'annual_occupational_sek'          => $acc['occupational'],
                'annual_private_sek'               => $privateComb,
                'annual_private_taxable_sek'       => $acc['private_taxable'],
                'annual_private_tax_free_sek'      => $acc['private_tax_free'],
                'annual_taxable_payout_sek'        => $acc['taxable'],
                'annual_tax_free_payout_sek'       => $acc['tax_free'],
                'annual_total_sek'                 => $acc['total'],
                'annual_estimated_tax_sek'         => $annualTaxDisp,
                'annual_state_tax_sek'             => $annualStateTaxDisp,
                'annual_estimated_net_sek'         => $annualNetDisp,
                'avg_monthly_public_sek'           => $avgPubM,
                'avg_monthly_occupational_sek'     => $avgOccM,
                'avg_monthly_private_sek'          => DecimalMath::div($privateComb, (string) $mCount, 2),
                'avg_monthly_private_taxable_sek'  => $avgPrvTaxM,
                'avg_monthly_private_tax_free_sek' => DecimalMath::div($acc['private_tax_free'], (string) $mCount, 2),
                'avg_monthly_taxable_payout_sek'   => DecimalMath::div($acc['taxable'], (string) $mCount, 2),
                'avg_monthly_tax_free_payout_sek'  => $avgTfM,
                'avg_monthly_total_sek'            => $avgTotM,
                'avg_monthly_estimated_tax_sek'    => $avgTaxM,
                'avg_monthly_state_tax_sek'        => $avgStateTaxM,
                'avg_monthly_estimated_net_sek'    => $avgNetM,
                // Nya kanoniska v2.23.0-nycklar för årssummeringstabellen
                'public_monthly_sek'               => $avgPubM,
                'occupational_monthly_sek'         => $avgOccM,
                'private_taxable_monthly_sek'      => $avgPrvTaxM,
                'tax_free_monthly_sek'             => $avgTfM,
                'total_gross_monthly_sek'          => $avgTotM,
                'salary_monthly_sek'               => $avgSalM,
                'estimated_tax_monthly_sek'        => $avgTaxM,
                'state_tax_monthly_sek'            => $avgStateTaxM,
                'effective_tax_rate_pct'           => $effTaxRatePct,
                'estimated_net_monthly_sek'        => $avgNetM,
                'is_above_state_tax_threshold'     => $isAboveStateTax,
                'break_even_gross_monthly_sek'     => $breakEvenDispMonthly,
                'remaining_capital_year_end_sek'   => $yearlyRemainingCap[$yr] ?? '0.00',
            ];
        }

        if ($refBreakEvenMonthly === null && $yearlySummary !== []) {
            $refBreakEvenMonthly = $yearlySummary[0]['break_even_gross_monthly_sek'] ?? null;
        }

        // Bygg monthly_series med årets effektiva skattesats & brytpunkt
        $monthlySeries = [];
        foreach ($monthlyBuckets as $b) {
            $yr = $b['year'];
            $tm = $yearTaxMeta[$yr] ?? ['eff_tax_rate_pct' => null, 'keep_factor' => null, 'state_tax_monthly_sek' => '0.00', 'is_above_state_tax_threshold' => false, 'break_even_gross_monthly_sek' => null];
            $privateCombined = bcadd($b['private_taxable'], $b['private_tax_free'], 2);
            $tot = bcadd($b['taxable'], $b['tax_free'], 2);
            $estNet = null;
            $estTax = null;
            if ($tm['keep_factor'] !== null) {
                $taxableNet = DecimalMath::round(bcmul($b['taxable'], (string) $tm['keep_factor'], self::WORK_SCALE), 2);
                $estNet = bcadd($taxableNet, $b['tax_free'], 2);
                $estTax = bcsub($b['taxable'], $taxableNet, 2);
            }
            $monthlySeries[] = [
                'ym'                           => $b['ym'],
                'year'                         => $yr,
                'month'                        => $b['month'],
                'public_sek'                   => $b['public'],
                'occupational_sek'             => $b['occupational'],
                'private_sek'                  => $privateCombined,
                'private_taxable_sek'          => $b['private_taxable'],
                'private_tax_free_sek'         => $b['private_tax_free'],
                'taxable_payout_sek'           => $b['taxable'],
                'tax_free_payout_sek'          => $b['tax_free'],
                'total_payout_sek'             => $tot,
                'total_sek'                    => $tot,
                'estimated_tax_sek'            => $estTax,
                'estimated_net_payout_sek'     => $estNet,
                'state_tax_monthly_sek'        => $tm['state_tax_monthly_sek'],
                'is_above_state_tax_threshold' => $tm['is_above_state_tax_threshold'],
                'break_even_gross_monthly_sek' => $tm['break_even_gross_monthly_sek'],
            ];
        }

        // Beräkna deterministiska nyckeltal för jämförelse mellan scenarier (bcmath)
        $windowMonths = count($monthlySeries);
        $kpiTotalGross = '0.00';
        $kpiTotalNet = '0.00';
        $kpiTotalStateTax = '0.00';
        $kpiYearsStateTax = 0;
        $kpiEndingCap = '0.00';
        $kpiFirstPayoutYear = null;
        foreach ($yearlySummary as $ys) {
            $kpiTotalGross = bcadd($kpiTotalGross, (string) $ys['annual_total_sek'], 2);
            if ($kpiFirstPayoutYear === null && bccomp((string) $ys['annual_total_sek'], '0.00', 2) > 0) {
                $kpiFirstPayoutYear = (int) $ys['year'];
            }
            $netYr = $ys['annual_estimated_net_sek'] !== null ? (string) $ys['annual_estimated_net_sek'] : (string) $ys['annual_total_sek'];
            $kpiTotalNet = bcadd($kpiTotalNet, $netYr, 2);
            $kpiTotalStateTax = bcadd($kpiTotalStateTax, (string) ($ys['annual_state_tax_sek'] ?? '0.00'), 2);
            if (!empty($ys['is_above_state_tax_threshold']) && bccomp((string) $ys['annual_total_sek'], '0.00', 2) > 0) {
                $kpiYearsStateTax++;
            }
            $kpiEndingCap = (string) ($ys['remaining_capital_year_end_sek'] ?? '0.00');
        }
        $summaryKpis = [
            'window_months'                => $windowMonths,
            'first_payout_year'            => $kpiFirstPayoutYear,
            'total_gross_payout_sek'       => $kpiTotalGross,
            'total_net_payout_sek'         => $kpiTotalNet,
            'avg_monthly_net_sek'          => $windowMonths > 0 ? DecimalMath::div($kpiTotalNet, (string) $windowMonths, 2) : '0.00',
            'total_state_tax_sek'          => $kpiTotalStateTax,
            'years_above_state_tax_count'  => $kpiYearsStateTax,
            'ending_remaining_capital_sek' => $kpiEndingCap,
        ];

        // Valfri sid-vid-sid-jämförelse mot Basplan eller annat eget scenario
        $comparison = null;
        if ($ephemeralScenario === null && $compareScenarioId !== null && trim($compareScenarioId) !== '') {
            $cmpRaw = strtoupper(trim($compareScenarioId));
            $cmpInt = null;
            $cmpValid = false;
            if ($cmpRaw === 'BASE') {
                $cmpValid = ($scenarioId !== null && $scenarioId > 0);
            } elseif (ctype_digit($cmpRaw) && (int) $cmpRaw > 0) {
                $cmpInt = (int) $cmpRaw;
                $cmpValid = ($scenarioId === null || $cmpInt !== $scenarioId);
            }
            if ($cmpValid) {
                $cmpProj = $this->getProjection(
                    $familyId,
                    $userId,
                    $resolvedFromYear,
                    $resolvedToYear,
                    $userId,
                    $currentYm,
                    $effectiveDisplayMode,
                    $cmpInt,
                    null,
                    null
                );
                $cmpKpis = $cmpProj['summary_kpis'];
                $cmpLabel = $cmpInt === null ? 'Basplan' : (string) ($cmpProj['active_scenario']['name'] ?? 'Alternativ plan');
                $cmpMonthlyNet = [];
                foreach ($cmpProj['monthly_series'] as $cms) {
                    $cmpMonthlyNet[] = [
                        'ym'      => $cms['ym'],
                        'net_sek' => $cms['estimated_net_payout_sek'] ?? $cms['total_sek'],
                    ];
                }
                $cmpYearlyNet = [];
                foreach ($cmpProj['yearly_summary'] as $cys) {
                    $cmpYearlyNet[] = [
                        'year'                => $cys['year'],
                        'avg_monthly_net_sek' => $cys['avg_monthly_estimated_net_sek'] ?? $cys['avg_monthly_total_sek'],
                    ];
                }
                $comparison = [
                    'scenario_id'        => $cmpInt,
                    'label'              => $cmpLabel,
                    'summary_kpis'       => $cmpKpis,
                    'diffs'              => [
                        'avg_monthly_net_diff_sek'          => bcsub($summaryKpis['avg_monthly_net_sek'], $cmpKpis['avg_monthly_net_sek'], 2),
                        'total_net_payout_diff_sek'         => bcsub($summaryKpis['total_net_payout_sek'], $cmpKpis['total_net_payout_sek'], 2),
                        'total_state_tax_diff_sek'          => bcsub($summaryKpis['total_state_tax_sek'], $cmpKpis['total_state_tax_sek'], 2),
                        'years_above_state_tax_diff'        => $summaryKpis['years_above_state_tax_count'] - $cmpKpis['years_above_state_tax_count'],
                        'ending_remaining_capital_diff_sek' => bcsub($summaryKpis['ending_remaining_capital_sek'], $cmpKpis['ending_remaining_capital_sek'], 2),
                    ],
                    'monthly_net_series' => $cmpMonthlyNet,
                    'yearly_net_series'  => $cmpYearlyNet,
                ];
            }
        }

        return [
            'as_of_month'                       => $currentYm,
            'from_year'                         => $resolvedFromYear,
            'to_year'                           => $resolvedToYear,
            'display_mode'                      => $effectiveDisplayMode,
            'strict_own_accounts_only'          => true,
            'active_scenario'                   => $activeScenario,
            'scenarios'                         => $scenariosList,
            'summary_kpis'                      => $summaryKpis,
            'comparison'                        => $comparison,
            'target_retirement_age'             => $activeTargetAge,
            'uses_swedish_tax_module'           => $usesSwedishTaxModule,
            'break_even_gross_monthly_sek'      => $refBreakEvenMonthly,
            'tax_warning_years'                 => $taxWarningYears,
            'owners'                            => $overview['owners'] ?? [],
            'profile'                           => $activeProfile,
            'has_tax_free_accounts'             => $hasTaxFreeAccounts,
            'total_projected_contributions_sek' => $totalProjectedContributions,
            'monthly_series'                    => $monthlySeries,
            'yearly_summary'                    => $yearlySummary,
            'annual_summary'                    => $yearlySummary,
            'accounts_plan'                     => $accountsPlanOut,
            'accounts'                          => $accountsPlanOut,
            'unplanned_accounts'                => $unplanned,
        ];
    }

    /**
     * Avkodar och normaliserar payout_schedule_json / array säkert utan att kasta fel.
     *
     * @return list<array{start_month: string, payout_pct: int}>
     */
    public static function decodePayoutSchedule(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }
        $byMonth = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $month = trim((string) ($item['start_month'] ?? ''));
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
                continue;
            }
            $pctRaw = (string) ($item['payout_pct'] ?? '');
            if (preg_match('/^(0|25|50|75|100)$/', $pctRaw) !== 1) {
                continue;
            }
            $byMonth[$month] = [
                'start_month' => $month,
                'payout_pct'  => (int) $pctRaw,
            ];
        }
        ksort($byMonth);
        return array_values($byMonth);
    }

    /**
     * Validerar och sorterar payout_schedule strikt (endast PUBLIC, 0/25/50/75/100 %, inga dubbletter).
     *
     * @return list<array{start_month: string, payout_pct: int}>
     */
    public function validateAndNormalizePayoutSchedule(mixed $raw, string $category): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $items = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($items)) {
            throw new InvalidArgumentException('Ogiltigt format för uttagsschema (payout_schedule).');
        }
        if ($items === []) {
            return [];
        }
        if ($category !== 'PUBLIC') {
            throw new InvalidArgumentException('Flerstegs-, del- och pausbart uttagsschema kan endast användas för Allmän pension (PUBLIC).');
        }

        $seen = [];
        $out = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Ogiltigt steg i uttagsschemat på rad ' . ($idx + 1) . '.');
            }
            $month = trim((string) ($item['start_month'] ?? ''));
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
                throw new InvalidArgumentException('Varje steg i uttagsschemat måste ha en giltig månad i formatet YYYY-MM.');
            }
            $pctRaw = $item['payout_pct'] ?? null;
            $pctStr = is_int($pctRaw) || is_string($pctRaw) || is_float($pctRaw) ? trim((string) $pctRaw) : '';
            if (preg_match('/^(0|25|50|75|100)$/', $pctStr) !== 1) {
                throw new InvalidArgumentException("Ogiltig uttagsgrad ({$pctStr} %) i uttagsschemat. Tillåtna värden är 0, 25, 50, 75 eller 100 %.");
            }
            if (isset($seen[$month])) {
                throw new InvalidArgumentException("Dubblett i uttagsschemat: månaden {$month} får bara förekomma en gång.");
            }
            $seen[$month] = true;
            $out[] = [
                'start_month' => $month,
                'payout_pct'  => (int) $pctStr,
            ];
        }

        usort($out, static fn (array $a, array $b): int => strcmp($a['start_month'], $b['start_month']));
        return $out;
    }

    /**
     * Åldersjusterat delningstal för Allmän pension (100 % bcmath, linjär interpolering per månad, golv 4,00).
     *   - Inkomstpension: Pensionsmyndighetens delningstal inkl. 1,60 % förskottsränta (~17,80 vid 65 år)
     *   - Premiepension: rent livslängdsdelningstal utan förskottsränta (~22,00 vid 65 år)
     */
    public function resolveDivisorForAge(float $ageYears, bool $isIncomePension, ?string $customDivisor = null): string
    {
        if ($customDivisor !== null && trim($customDivisor) !== '') {
            $norm = DecimalMath::normalize($customDivisor, 2);
            if (DecimalMath::compare($norm, '0.00', 2) > 0) {
                return $norm;
            }
        }

        $anchors = $isIncomePension
            ? self::INCOME_PENSION_DIVISOR_ANCHORS
            : self::PREMIUM_PENSION_DIVISOR_ANCHORS;
        $ages = array_keys($anchors);
        $minAge = $ages[0];
        $maxAge = $ages[count($ages) - 1];

        $ageStr = number_format($ageYears, 6, '.', '');
        if ($ageYears <= $minAge) {
            return $anchors[$minAge];
        }
        if ($ageYears >= $maxAge) {
            return $anchors[$maxAge];
        }

        $prevAge = $minAge;
        foreach ($ages as $a) {
            if ($a < $ageYears) {
                $prevAge = $a;
                continue;
            }
            if ($a === (int) $ageYears && bccomp($ageStr, (string) $a, 6) === 0) {
                return $anchors[$a];
            }
            $span = (string) ($a - $prevAge);
            $offset = bcsub($ageStr, (string) $prevAge, self::WORK_SCALE);
            $ratio = bcdiv($offset, $span, self::WORK_SCALE);
            $dPrev = $anchors[$prevAge];
            $dCurr = $anchors[$a];
            $val = bcadd($dPrev, bcmul(bcsub($dCurr, $dPrev, self::WORK_SCALE), $ratio, self::WORK_SCALE), self::WORK_SCALE);
            $rounded = DecimalMath::round($val, 2);
            return DecimalMath::compare($rounded, '4.00', 2) < 0 ? '4.00' : $rounded;
        }

        return '4.00';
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

    /**
     * Beräknar förväntad månatlig inbetalning i SEK (100 % bcmath) enligt svenska pensionsregler.
     */
    private function computeMonthlyContributionSek(
        string $mode,
        ?string $monthlyGrossSalarySek,
        string $ibbSek,
        ?string $fixedMonthlyInput,
        ?string $salaryPctInput
    ): string {
        if ($mode === 'NONE' || $mode === 'DEFINED_BENEFIT_TARGET') {
            return '0.00';
        }
        if ($mode === 'FIXED_MONTHLY') {
            return ($fixedMonthlyInput !== null && DecimalMath::compare($fixedMonthlyInput, '0.00', 2) > 0)
                ? $fixedMonthlyInput
                : '0.00';
        }

        if ($monthlyGrossSalarySek === null || DecimalMath::compare($monthlyGrossSalarySek, '0.00', 2) <= 0) {
            return '0.00';
        }
        $salary = bcadd($monthlyGrossSalarySek, '0', self::WORK_SCALE);
        $ibb = bcadd($ibbSek, '0', self::WORK_SCALE);

        if ($mode === 'PUBLIC_INCOME' || $mode === 'PUBLIC_PPM') {
            // PGI = min(bruttolön × 12 × 0,93, 7,5 × IBB)
            $annualGross = bcmul($salary, '12', self::WORK_SCALE);
            $pgiRaw = bcmul($annualGross, '0.93', self::WORK_SCALE);
            $pgiCap = bcmul('7.5', $ibb, self::WORK_SCALE);
            $pgi = bccomp($pgiRaw, $pgiCap, self::WORK_SCALE) > 0 ? $pgiCap : $pgiRaw;
            $rate = $mode === 'PUBLIC_INCOME' ? '0.16' : '0.025';
            $annualContrib = bcmul($pgi, $rate, self::WORK_SCALE);
            return DecimalMath::round(bcdiv($annualContrib, '12', self::WORK_SCALE), 2);
        }

        $cap30Monthly = bcdiv(bcmul('30', $ibb, self::WORK_SCALE), '12', self::WORK_SCALE);
        $cappedSalary30 = bccomp($salary, $cap30Monthly, self::WORK_SCALE) > 0 ? $cap30Monthly : $salary;

        if ($mode === 'SALARY_PCT') {
            if ($salaryPctInput === null || DecimalMath::compare($salaryPctInput, '0.000', 3) <= 0) {
                return '0.00';
            }
            $pctDec = bcdiv($salaryPctInput, '100', self::WORK_SCALE);
            return DecimalMath::round(bcmul($cappedSalary30, $pctDec, self::WORK_SCALE), 2);
        }

        if ($mode === 'ITP1') {
            // 4,5 % upp till 7,5 IBB/12 + 30 % mellan 7,5 och 30 IBB/12
            $cap75Monthly = bcdiv(bcmul('7.5', $ibb, self::WORK_SCALE), '12', self::WORK_SCALE);
            $lowPart = bccomp($salary, $cap75Monthly, self::WORK_SCALE) > 0 ? $cap75Monthly : $salary;
            $highPart = bcsub($cappedSalary30, $cap75Monthly, self::WORK_SCALE);
            if (bccomp($highPart, '0', self::WORK_SCALE) < 0) {
                $highPart = '0';
            }
            $contribLow = bcmul($lowPart, '0.045', self::WORK_SCALE);
            $contribHigh = bcmul($highPart, '0.30', self::WORK_SCALE);
            return DecimalMath::round(bcadd($contribLow, $contribHigh, self::WORK_SCALE), 2);
        }

        return '0.00';
    }

    /**
     * Linjär interpolering för förmånsbestämd pension mellan dagens intjänade belopp och målvärde vid 65 år.
     */
    private function interpolateDefinedBenefitTarget(
        string $earnedMonthly,
        string $targetMonthly,
        int $currentIdx,
        ?int $effectiveContribEndIdx,
        ?int $age65Idx
    ): string {
        if (DecimalMath::compare($targetMonthly, $earnedMonthly, 2) <= 0) {
            return $earnedMonthly;
        }
        if ($effectiveContribEndIdx === null || $effectiveContribEndIdx <= $currentIdx) {
            return $earnedMonthly;
        }
        if ($age65Idx === null || $age65Idx <= $currentIdx || $effectiveContribEndIdx >= $age65Idx) {
            return $targetMonthly;
        }
        $diff = bcsub($targetMonthly, $earnedMonthly, self::WORK_SCALE);
        $num = (string) ($effectiveContribEndIdx - $currentIdx);
        $den = (string) ($age65Idx - $currentIdx);
        $added = bcdiv(bcmul($diff, $num, self::WORK_SCALE), $den, self::WORK_SCALE);
        return DecimalMath::round(bcadd($earnedMonthly, $added, self::WORK_SCALE), 2);
    }

    /**
     * Avkodar och normaliserar 2025 års flexibla uttagshändelser (PAUSE/EXTEND) säkert utan att kasta fel.
     *
     * @return list<array<string, mixed>>
     */
    public static function decodePayoutEvents(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = strtoupper(trim((string) ($item['type'] ?? '')));
            if ($type === 'PAUSE') {
                $m = trim((string) ($item['start_month'] ?? ''));
                $dur = isset($item['duration_months']) && is_numeric($item['duration_months']) ? (int) $item['duration_months'] : 0;
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1 && $dur >= 1 && $dur <= 240) {
                    $out[] = [
                        'type'            => 'PAUSE',
                        'start_month'     => $m,
                        'duration_months' => $dur,
                    ];
                }
            } elseif ($type === 'EXTEND') {
                $m = trim((string) ($item['effective_month'] ?? ''));
                $yrs = isset($item['new_remaining_years']) && is_numeric($item['new_remaining_years']) ? (int) $item['new_remaining_years'] : 0;
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1 && $yrs >= 1 && $yrs <= 60) {
                    $out[] = [
                        'type'                => 'EXTEND',
                        'effective_month'     => $m,
                        'new_remaining_years' => $yrs,
                    ];
                }
            }
        }
        usort($out, static function (array $a, array $b): int {
            $am = $a['type'] === 'PAUSE' ? $a['start_month'] : $a['effective_month'];
            $bm = $b['type'] === 'PAUSE' ? $b['start_month'] : $b['effective_month'];
            $cmp = strcmp($am, $bm);
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['type'] === $b['type']) {
                return 0;
            }
            return $a['type'] === 'EXTEND' ? -1 : 1;
        });
        return $out;
    }

    /**
     * Validerar och sorterar 2025 års flexibla uttagshändelser (PAUSE & EXTEND).
     * Blockerar strikt försök att förkorta redan planerad uttagstid (HTTP 422).
     *
     * @return list<array<string, mixed>>
     */
    public function validateAndNormalizePayoutEvents(
        mixed $raw,
        string $category,
        string $durationType,
        ?int $durationYears,
        ?string $payoutStartMonth
    ): array {
        if ($raw === null || $raw === '') {
            return [];
        }
        $items = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($items)) {
            throw new InvalidArgumentException('Ogiltigt format för uttagshändelser (payout_events).');
        }
        if ($items === []) {
            return [];
        }
        if ($category === 'PUBLIC') {
            throw new InvalidArgumentException('2025 års paus- och förlängningshändelser används för tjänstepension och privat pension. För Allmän pension använder du uttagsschemat (0–100 %).');
        }

        $startIdx = $payoutStartMonth !== null ? $this->ymToIndex($payoutStartMonth) : null;
        $pauses = [];
        $extends = [];
        $out = [];

        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Ogiltig uttagshändelse på rad ' . ($idx + 1) . '.');
            }
            $type = strtoupper(trim((string) ($item['type'] ?? '')));
            if ($type === 'PAUSE') {
                $m = trim((string) ($item['start_month'] ?? ''));
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) !== 1) {
                    throw new InvalidArgumentException('Varje paus måste ha en giltig startmånad i formatet YYYY-MM.');
                }
                $durRaw = $item['duration_months'] ?? null;
                if ($durRaw === null || $durRaw === '' || !is_numeric($durRaw)) {
                    throw new InvalidArgumentException('Ange längd i månader (1–240) för paus.');
                }
                $dur = (int) $durRaw;
                if ($dur < 1 || $dur > 240) {
                    throw new InvalidArgumentException('Pauslängd måste vara mellan 1 och 240 månader.');
                }
                $pStart = $this->ymToIndex($m);
                if ($startIdx !== null && $pStart < $startIdx) {
                    throw new InvalidArgumentException("Paus ({$m}) får inte börja före kontots uttagsstart ({$payoutStartMonth}).");
                }
                $pEnd = $pStart + $dur - 1;
                foreach ($pauses as $ep) {
                    if ($pStart <= $ep['end'] && $pEnd >= $ep['start']) {
                        throw new InvalidArgumentException("Pauser får inte överlappa varandra ({$m}).");
                    }
                }
                $pauses[] = ['start' => $pStart, 'end' => $pEnd, 'ym' => $m];
                $out[] = [
                    'type'            => 'PAUSE',
                    'start_month'     => $m,
                    'duration_months' => $dur,
                ];
            } elseif ($type === 'EXTEND') {
                if ($durationType !== 'FIXED_YEARS') {
                    throw new InvalidArgumentException('Förlängning av uttagstid (EXTEND) kan endast anges för tidsbegränsat uttag.');
                }
                $m = trim((string) ($item['effective_month'] ?? ''));
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) !== 1) {
                    throw new InvalidArgumentException('Varje förlängning måste ha en giltig månad i formatet YYYY-MM.');
                }
                $yrsRaw = $item['new_remaining_years'] ?? null;
                if ($yrsRaw === null || $yrsRaw === '' || !is_numeric($yrsRaw)) {
                    throw new InvalidArgumentException('Ange ny återstående uttagstid i år (1–60) för förlängning.');
                }
                $yrs = (int) $yrsRaw;
                if ($yrs < 1 || $yrs > 60) {
                    throw new InvalidArgumentException('Ny återstående uttagstid måste vara mellan 1 och 60 år.');
                }
                $eIdx = $this->ymToIndex($m);
                if ($startIdx !== null && $eIdx < $startIdx) {
                    throw new InvalidArgumentException("Förlängning ({$m}) får inte börja före kontots uttagsstart ({$payoutStartMonth}).");
                }
                if (isset($extends[$eIdx])) {
                    throw new InvalidArgumentException("Dubblett: det finns redan en förlängning angiven för {$m}.");
                }
                $extends[$eIdx] = ['years' => $yrs, 'ym' => $m];
                $out[] = [
                    'type'                => 'EXTEND',
                    'effective_month'     => $m,
                    'new_remaining_years' => $yrs,
                ];
            } else {
                throw new InvalidArgumentException("Ogiltig händelsetyp ({$type}). Endast PAUSE och EXTEND stöds.");
            }
        }

        // Sortera kronologiskt (vid samma månad: EXTEND före PAUSE)
        usort($out, static function (array $a, array $b): int {
            $am = $a['type'] === 'PAUSE' ? $a['start_month'] : $a['effective_month'];
            $bm = $b['type'] === 'PAUSE' ? $b['start_month'] : $b['effective_month'];
            $cmp = strcmp($am, $bm);
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['type'] === $b['type']) {
                return 0;
            }
            return $a['type'] === 'EXTEND' ? -1 : 1;
        });

        // Server-spärr mot förkortning (2025 års regler)
        if ($durationType === 'FIXED_YEARS' && $durationYears !== null && $startIdx !== null && $extends !== []) {
            $pausedSet = [];
            foreach ($pauses as $ps) {
                for ($pi = $ps['start']; $pi <= $ps['end']; $pi++) {
                    $pausedSet[$pi] = true;
                }
            }
            ksort($extends);
            $maxExtendIdx = max(array_keys($extends));
            $remMonths = max(1, $durationYears * 12);

            for ($idx = $startIdx; $idx <= $maxExtendIdx; $idx++) {
                if (isset($extends[$idx])) {
                    $reqMonths = $extends[$idx]['years'] * 12;
                    $eYm = $extends[$idx]['ym'];
                    if ($remMonths <= 0) {
                        throw new InvalidArgumentException("Kan inte förlänga uttagstiden vid {$eYm} eftersom utbetalningen redan är slut.");
                    }
                    if ($reqMonths < $remMonths) {
                        $remYearsFmt = number_format($remMonths / 12.0, 1, ',', '');
                        throw new InvalidArgumentException(
                            "Enligt 2025 års regler får uttagstiden inte förkortas. Vid {$eYm} återstår {$remYearsFmt} år ({$remMonths} mån) — välj minst det."
                        );
                    }
                    $remMonths = $reqMonths;
                }
                if (!isset($pausedSet[$idx]) && $remMonths > 0) {
                    $remMonths--;
                }
            }
        }

        return $out;
    }

    /**
     * Beräknar månatlig annuitet P = K * r_m / (1 - (1 + r_m)^(-N)) (eller K / N om r_m = 0).
     */
    private function computeMonthlyAnnuity(string $capital, string $monthlyRateDecimal, int $nMonths): string
    {
        if ($nMonths <= 0 || bccomp($capital, '0', self::WORK_SCALE) <= 0) {
            return '0.000000000000';
        }
        if (bccomp($monthlyRateDecimal, '0', self::WORK_SCALE) === 0) {
            return bcdiv($capital, (string) $nMonths, self::WORK_SCALE);
        }
        $onePlusR = bcadd('1', $monthlyRateDecimal, self::WORK_SCALE);
        $powNeg = $this->bcPowInt($onePlusR, -$nMonths, self::WORK_SCALE);
        $denom = bcsub('1', $powNeg, self::WORK_SCALE);
        if (bccomp($denom, '0', self::WORK_SCALE) <= 0) {
            return bcdiv($capital, (string) $nMonths, self::WORK_SCALE);
        }
        return bcdiv(bcmul($capital, $monthlyRateDecimal, self::WORK_SCALE), $denom, self::WORK_SCALE);
    }

    private function hasProfileMacroColumns(): bool
    {
        return CorporateActionEngine::hasTable($this->db(), 'pension_user_profiles')
            && CorporateActionEngine::hasColumn($this->db(), 'pension_user_profiles', 'inflation_rate_pct');
    }

    private function hasPlanCalcColumns(): bool
    {
        return CorporateActionEngine::hasTable($this->db(), 'pension_account_plans')
            && CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'capital_fee_pct');
    }

    /**
     * @param array<string, mixed> $bucket
     */
    private function addMonthlyPayout(array &$bucket, string $cat, bool $isTaxFree, string $pmtRounded): void
    {
        if ($isTaxFree) {
            $bucket['tax_free'] = bcadd($bucket['tax_free'], $pmtRounded, 2);
            if ($cat === 'PRIVATE') {
                $bucket['private_tax_free'] = bcadd($bucket['private_tax_free'], $pmtRounded, 2);
            }
            return;
        }
        $bucket['taxable'] = bcadd($bucket['taxable'], $pmtRounded, 2);
        if ($cat === 'PUBLIC') {
            $bucket['public'] = bcadd($bucket['public'], $pmtRounded, 2);
        } elseif ($cat === 'PRIVATE') {
            $bucket['private_taxable'] = bcadd($bucket['private_taxable'], $pmtRounded, 2);
        } else {
            $bucket['occupational'] = bcadd($bucket['occupational'], $pmtRounded, 2);
        }
    }

    /**
     * @param list<int> $userIds
     * @return array<int, array<string, mixed>>
     */
    private function loadProfilesBatch(int $familyId, array $userIds): array
    {
        if ($userIds === [] || !CorporateActionEngine::hasTable($this->db(), 'pension_user_profiles')) {
            return [];
        }
        $hasMacro = $this->hasProfileMacroColumns();
        $macroSelect = $hasMacro
            ? ', display_mode, inflation_rate_pct, slr_rate_pct, target_retirement_age, municipal_tax_rate_pct, state_tax_threshold_sek, pbb_sek'
            : '';
        $ph = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT user_id, birth_month, monthly_gross_salary_sek, work_end_month, ibb_sek, estimated_tax_rate_pct{$macroSelect}, updated_at
             FROM pension_user_profiles
             WHERE family_id = ? AND user_id IN ({$ph})"
        );
        $stmt->execute(array_merge([$familyId], array_values($userIds)));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(int) $r['user_id']] = $r;
        }
        return $out;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function formatProfileRow(int $userId, ?array $row, bool $canEdit): array
    {
        $hasMacro = $this->hasProfileMacroColumns();
        $defInfl = $hasMacro ? self::DEFAULT_INFLATION_RATE_PCT : '0.00';
        $defSlr = $hasMacro ? self::DEFAULT_SLR_RATE_PCT : '0.00';
        $taxSvc = new SwedishPensionTaxService();

        if (!is_array($row)) {
            return [
                'user_id'                        => $userId,
                'birth_month'                    => null,
                'monthly_gross_salary_sek'       => null,
                'work_end_month'                 => null,
                'ibb_sek'                        => self::DEFAULT_IBB_SEK,
                'estimated_tax_rate_pct'         => null,
                'display_mode'                   => 'REAL',
                'inflation_rate_pct'             => $defInfl,
                'slr_rate_pct'                   => $defSlr,
                'target_retirement_age'          => null,
                'resolved_target_retirement_age' => $taxSvc->resolveTargetAge(null, null),
                'municipal_tax_rate_pct'         => self::DEFAULT_MUNICIPAL_TAX_RATE_PCT,
                'state_tax_threshold_sek'        => self::DEFAULT_STATE_TAX_THRESHOLD_SEK,
                'pbb_sek'                        => self::DEFAULT_PBB_SEK,
                'has_saved_profile'              => false,
                'can_edit'                       => $canEdit,
            ];
        }

        $birthMonth = $row['birth_month'] !== null && $row['birth_month'] !== '' ? (string) $row['birth_month'] : null;
        $targetAge = ($hasMacro && array_key_exists('target_retirement_age', $row) && $row['target_retirement_age'] !== null && $row['target_retirement_age'] !== '')
            ? (int) $row['target_retirement_age']
            : null;
        $dMode = ($hasMacro && !empty($row['display_mode']) && strtoupper((string) $row['display_mode']) === 'NOMINAL')
            ? 'NOMINAL'
            : 'REAL';

        return [
            'user_id'                        => $userId,
            'birth_month'                    => $birthMonth,
            'monthly_gross_salary_sek'       => $row['monthly_gross_salary_sek'] !== null ? DecimalMath::normalize((string) $row['monthly_gross_salary_sek'], 2) : null,
            'work_end_month'                 => $row['work_end_month'] !== null && $row['work_end_month'] !== '' ? (string) $row['work_end_month'] : null,
            'ibb_sek'                        => $row['ibb_sek'] !== null ? DecimalMath::normalize((string) $row['ibb_sek'], 2) : self::DEFAULT_IBB_SEK,
            'estimated_tax_rate_pct'         => $row['estimated_tax_rate_pct'] !== null ? DecimalMath::normalize((string) $row['estimated_tax_rate_pct'], 2) : null,
            'display_mode'                   => $dMode,
            'inflation_rate_pct'             => ($hasMacro && isset($row['inflation_rate_pct']) && $row['inflation_rate_pct'] !== null) ? DecimalMath::normalize((string) $row['inflation_rate_pct'], 2) : $defInfl,
            'slr_rate_pct'                   => ($hasMacro && isset($row['slr_rate_pct']) && $row['slr_rate_pct'] !== null) ? DecimalMath::normalize((string) $row['slr_rate_pct'], 2) : $defSlr,
            'target_retirement_age'          => $targetAge,
            'resolved_target_retirement_age' => $taxSvc->resolveTargetAge($birthMonth, $targetAge),
            'municipal_tax_rate_pct'         => ($hasMacro && isset($row['municipal_tax_rate_pct']) && $row['municipal_tax_rate_pct'] !== null) ? DecimalMath::normalize((string) $row['municipal_tax_rate_pct'], 2) : self::DEFAULT_MUNICIPAL_TAX_RATE_PCT,
            'state_tax_threshold_sek'        => ($hasMacro && isset($row['state_tax_threshold_sek']) && $row['state_tax_threshold_sek'] !== null) ? DecimalMath::normalize((string) $row['state_tax_threshold_sek'], 2) : self::DEFAULT_STATE_TAX_THRESHOLD_SEK,
            'pbb_sek'                        => ($hasMacro && isset($row['pbb_sek']) && $row['pbb_sek'] !== null) ? DecimalMath::normalize((string) $row['pbb_sek'], 2) : self::DEFAULT_PBB_SEK,
            'has_saved_profile'              => true,
            'can_edit'                       => $canEdit,
        ];
    }

    private function viewerCanSeeOwnerPension(int $familyId, int $viewerUserId, int $ownerUserId): bool
    {
        $visibleIds = $this->visibility->getVisibleAccountIds($familyId, $viewerUserId, 'only', true);
        if ($visibleIds === []) {
            return false;
        }
        $ph = implode(',', array_fill(0, count($visibleIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT 1 FROM accounts
             WHERE family_id = ? AND owner_user_id = ? AND account_category = 'PENSION' AND id IN ({$ph})
             LIMIT 1"
        );
        $stmt->execute(array_merge([$familyId, $ownerUserId], $visibleIds));
        return $stmt->fetchColumn() !== false;
    }

    private function parseOptionalYearMonth(mixed $raw, string $label): ?string
    {
        if ($raw === null) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $str) !== 1) {
            throw new InvalidArgumentException("{$label} måste ha formatet YYYY-MM (t.ex. 2028-06).");
        }
        return $str;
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
