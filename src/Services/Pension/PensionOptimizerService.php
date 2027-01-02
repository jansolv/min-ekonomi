<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;
use RuntimeException;

/**
 * AI-pensionsoptimerare (v2.24.0, Zero AI Math).
 *
 * Arbetsflöde:
 *   1. Hämtar strikt inloggad användares egna pensionskonton och bygger PII-fri kontext via PiiScrubber.
 *   2. Anropar MindStudio-workflowet `optimize_pension_plan` (loggas i `ai_usage_logs` som `PENSION_OPTIMIZE`).
 *   3. Sanitiserar och validerar AI:ns strukturerade förslag stenhårt i PHP (okända konton, ogiltiga procent,
 *      FIXED_YEARS < 5 år för pensionsförsäkringar, 2025 års förkortningsspärr m.m.).
 *   4. Simulerar förslaget deterministiskt i PensionPayoutProjectionService (bcmath) och jämför mot Basplanen.
 *   5. Sparar först när användaren godkänner (eller explicit save_immediately = true) i `pension_scenarios`.
 */
final class PensionOptimizerService
{
    private const SUBTYPE_LABELS = [
        'INCOME_PENSION'  => 'Inkomstpension',
        'PREMIUM_PENSION' => 'Premiepension',
        'DEFINED_BENEFIT' => 'Förmånsbestämd',
        'TRADITIONAL'     => 'Traditionell',
        'FUND'            => 'Fond',
        'DEPOT'           => 'Depå',
    ];

    private const CATEGORY_LABELS = [
        'PUBLIC'       => 'Allmän pension',
        'OCCUPATIONAL' => 'Tjänstepension',
        'PRIVATE'      => 'Privat pension',
    ];

    private ?PDO $injectedPdo;
    private MindStudioClient $aiClient;
    private PensionPayoutProjectionService $projectionService;
    private PensionScenarioService $scenarioService;

    public function __construct(?PDO $pdo = null, ?MindStudioClient $aiClient = null)
    {
        $this->injectedPdo = $pdo;
        $this->aiClient = $aiClient ?? new MindStudioClient($this->injectedPdo);
        $this->projectionService = new PensionPayoutProjectionService($this->injectedPdo);
        $this->scenarioService = new PensionScenarioService($this->injectedPdo);
    }

    /**
     * Hämtar alltid en levande PDO-anslutning (SQLite-test-PDO behålls; MySQL via Database::ensureAlive()).
     */
    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Returnerar true endast i MySQL-drift (inte för injicerade eller globala SQLite-testanslutningar).
     */
    private function isMysqlRuntime(): bool
    {
        if ($this->injectedPdo !== null) {
            try {
                if (strtolower((string) $this->injectedPdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite') {
                    return false;
                }
            } catch (\Throwable) {
                return true;
            }
        }
        try {
            $driver = strtolower((string) Database::connection()->getAttribute(PDO::ATTR_DRIVER_NAME));
            return $driver !== 'sqlite';
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Bygger strikt PII-fri kontext av enbart inloggad användares egna pensionskonton och profil.
     * Skickar aldrig kontonummer, försäkringsnummer, personnummer, e-post eller personnamn.
     *
     * @param array<string, mixed> $baseProjection
     * @return array<string, mixed>
     */
    public function buildSanitizedContext(array $baseProjection): array
    {
        $profile = is_array($baseProjection['profile'] ?? null) ? $baseProjection['profile'] : [];
        $birthYear = null;
        if (!empty($profile['birth_month']) && preg_match('/^(\d{4})-/', (string) $profile['birth_month'], $m) === 1) {
            $birthYear = (int) $m[1];
        }

        $accountsOut = [];
        $counterByCat = [];
        foreach ($baseProjection['accounts_plan'] ?? [] as $acc) {
            $cat = strtoupper((string) ($acc['pension_category'] ?? 'OCCUPATIONAL'));
            $sub = strtoupper((string) ($acc['pension_subtype'] ?? 'FUND'));
            $counterByCat[$cat] = ($counterByCat[$cat] ?? 0) + 1;

            $catLbl = self::CATEGORY_LABELS[$cat] ?? 'Pension';
            $subLbl = self::SUBTYPE_LABELS[$sub] ?? 'Konto';
            $genericLabel = sprintf('%s %s #%d', $catLbl, $subLbl, $counterByCat[$cat]);
            $inst = PiiScrubber::scrubString(trim((string) ($acc['institution'] ?? '')));

            $capital = DecimalMath::normalize((string) ($acc['current_capital_sek'] ?? '0.00'), 2);
            $fixedMonthly = isset($acc['fixed_monthly_payout_sek']) && $acc['fixed_monthly_payout_sek'] !== null && $acc['fixed_monthly_payout_sek'] !== ''
                ? DecimalMath::normalize((string) $acc['fixed_monthly_payout_sek'], 2)
                : null;
            $hasPosCap = DecimalMath::compare($capital, '0.00', 2) > 0;
            $hasPosFixed = $fixedMonthly !== null && DecimalMath::compare($fixedMonthly, '0.00', 2) > 0;
            $isDefinedBenefit = ($sub === 'DEFINED_BENEFIT') || (!$hasPosCap && $hasPosFixed);

            // Beräkna deterministiska riktvärden per konto i bcmath (dagens kapital)
            $divisorRaw = $acc['divisor_override'] ?? ($acc['effective_divisor'] ?? null);
            $divisorStr = ($divisorRaw !== null && $divisorRaw !== '' && is_numeric((string) $divisorRaw) && (float) $divisorRaw > 0)
                ? DecimalMath::normalize((string) $divisorRaw, 2)
                : ($sub === 'INCOME_PENSION' ? '17.80' : '22.00');
            $lifeMonths = bcmul($divisorStr, '12', 6);
            $lifeMonthly = ($hasPosCap && bccomp($lifeMonths, '0', 6) > 0)
                ? DecimalMath::round(bcdiv($capital, $lifeMonths, 6), 2)
                : '0.00';

            if ($isDefinedBenefit) {
                $approxMonthly = [
                    'monthly_sek' => $fixedMonthly ?? '0.00',
                ];
            } elseif ($cat === 'PUBLIC') {
                $approxMonthly = [
                    'at_25pct'  => DecimalMath::round(bcmul($lifeMonthly, '0.25', 6), 2),
                    'at_50pct'  => DecimalMath::round(bcmul($lifeMonthly, '0.50', 6), 2),
                    'at_75pct'  => DecimalMath::round(bcmul($lifeMonthly, '0.75', 6), 2),
                    'at_100pct' => $lifeMonthly,
                ];
            } else {
                $approxMonthly = [
                    'if_5_years'  => $hasPosCap ? DecimalMath::round(bcdiv($capital, '60', 6), 2) : '0.00',
                    'if_10_years' => $hasPosCap ? DecimalMath::round(bcdiv($capital, '120', 6), 2) : '0.00',
                    'if_15_years' => $hasPosCap ? DecimalMath::round(bcdiv($capital, '180', 6), 2) : '0.00',
                    'if_20_years' => $hasPosCap ? DecimalMath::round(bcdiv($capital, '240', 6), 2) : '0.00',
                    'if_lifetime' => $lifeMonthly,
                ];
            }

            $repaymentApplicable = ($cat !== 'PUBLIC') && !$isDefinedBenefit;

            $accountsOut[] = [
                'account_id'                       => (int) $acc['account_id'],
                'label'                            => $genericLabel . ($inst !== '' ? " ({$inst})" : ''),
                'institution'                      => $inst,
                'pension_category'                 => $cat,
                'pension_subtype'                  => $sub,
                'current_capital_sek'              => $capital,
                'expected_annual_return_pct'       => (string) ($acc['expected_annual_return_pct'] ?? '2.10'),
                'capital_fee_pct'                  => (string) ($acc['capital_fee_pct'] ?? '0.000'),
                'fixed_annual_fee_sek'             => (string) ($acc['fixed_annual_fee_sek'] ?? '0.00'),
                'repayment_protection_applicable'  => $repaymentApplicable,
                'has_repayment_protection'         => !empty($acc['has_repayment_protection']),
                'is_tax_free_payout'               => !empty($acc['is_tax_free_payout']),
                'earned_monthly_pension_sek'       => $acc['fixed_monthly_payout_sek'] ?? null,
                'approx_monthly_gross_sek'         => $approxMonthly,
                'contribution_mode'                => (string) ($acc['contribution_mode'] ?? 'NONE'),
                'monthly_contribution_sek'         => (string) ($acc['monthly_contribution_sek'] ?? '0.00'),
                'effective_contribution_end_month' => $acc['effective_contribution_end_month'] ?? null,
                'current_plan'                     => [
                    'payout_start_month'    => $acc['payout_start_month'] ?? null,
                    'payout_duration_type'  => (string) ($acc['payout_duration_type'] ?? 'LIFETIME'),
                    'payout_duration_years' => $acc['payout_duration_years'] ?? null,
                    'custom_divisor'        => $acc['divisor_override'] ?? null,
                    'payout_events'         => is_array($acc['payout_events'] ?? null) ? $acc['payout_events'] : [],
                    'payout_schedule'       => is_array($acc['payout_schedule'] ?? null) ? $acc['payout_schedule'] : [],
                ],
            ];
        }

        $context = [
            'as_of_month'  => (string) ($baseProjection['as_of_month'] ?? date('Y-m')),
            'from_year'    => (int) ($baseProjection['from_year'] ?? date('Y')),
            'to_year'      => (int) ($baseProjection['to_year'] ?? ((int) date('Y') + 25)),
            'display_mode' => (string) ($baseProjection['display_mode'] ?? 'REAL'),
            'profile'      => [
                'birth_year'                   => $birthYear,
                'target_retirement_age'        => (int) ($baseProjection['target_retirement_age'] ?? 67),
                'work_end_month'               => $profile['work_end_month'] ?? null,
                'monthly_gross_salary_sek'     => $profile['monthly_gross_salary_sek'] ?? null,
                'municipal_tax_rate_pct'       => (string) ($profile['municipal_tax_rate_pct'] ?? '32.40'),
                'state_tax_threshold_sek'      => (string) ($profile['state_tax_threshold_sek'] ?? '643100.00'),
                'break_even_gross_monthly_sek' => $baseProjection['break_even_gross_monthly_sek'] ?? null,
                'inflation_rate_pct'           => (string) ($profile['inflation_rate_pct'] ?? '2.00'),
                'slr_rate_pct'                 => (string) ($profile['slr_rate_pct'] ?? '2.50'),
            ],
            'accounts'     => $accountsOut,
            'rules_hint'   => [
                'public_payout_pcts_allowed'         => [0, 25, 50, 75, 100],
                'pension_insurance_min_fixed_years'  => 5,
                'flex_2025_rules_occupational_priv'  => 'PAUSE (start_month, duration_months) och EXTEND (effective_month, new_remaining_years >= kvarvarande år; förkortning förbjuden).',
                'repayment_protection_note'          => 'Allmän pension (PUBLIC) och förmånsbestämd pension har repayment_protection_applicable = false och ska INTE tvingas upp till 100 % av regeln "utan återbetalningsskydd först".',
                'tax_note'                           => 'Skattefria konton (is_tax_free_payout = true) beskattas inte vid uttag. Statlig skatt (+20 %) gäller över break_even_gross_monthly_sek.',
            ],
        ];

        /** @var array<string, mixed> $scrubbed */
        $scrubbed = PiiScrubber::scrubArray($context);
        return $scrubbed;
    }

    /**
     * Genererar ett AI-optimerat pensionsuttagsförslag, sanitiserar det strikt och
     * simulerar det deterministiskt i PHP (Zero AI Math) mot Basplanen.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function generateProposal(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $fromYear = isset($input['from_year']) && is_numeric($input['from_year']) ? (int) $input['from_year'] : null;
        $toYear = isset($input['to_year']) && is_numeric($input['to_year']) ? (int) $input['to_year'] : null;
        $displayMode = isset($input['display_mode']) && is_string($input['display_mode']) ? strtoupper(trim($input['display_mode'])) : null;
        if ($displayMode !== 'REAL' && $displayMode !== 'NOMINAL') {
            $displayMode = null;
        }

        $baseProjection = $this->projectionService->getProjection(
            $familyId,
            $ctx->userId,
            $fromYear,
            $toYear,
            $ctx->userId,
            isset($input['as_of_ym']) ? (string) $input['as_of_ym'] : null,
            $displayMode,
            null,
            null,
            null
        );

        $ownAccounts = is_array($baseProjection['accounts_plan'] ?? null) ? $baseProjection['accounts_plan'] : [];
        if ($ownAccounts === []) {
            throw new InvalidArgumentException('Du behöver minst ett eget pensionskonto för att köra AI-pensionsoptimeraren.');
        }

        $userGoal = PiiScrubber::scrubString(trim((string) ($input['goal_description'] ?? '')));
        $rules = $this->normalizeOptimizationRules(is_array($input['optimization_rules'] ?? null) ? $input['optimization_rules'] : []);
        $sanitizedContext = $this->buildSanitizedContext($baseProjection);

        // Stäng DB-anslutningen före det långa MindStudio-anropet (undviker MySQL wait_timeout / felkod 2006)
        // och återanslut direkt efteråt i finally.
        $shouldCycleDb = $this->isMysqlRuntime() && !Database::hasActiveTransaction();
        if ($shouldCycleDb) {
            Database::reset();
        }
        $goalText = $userGoal !== '' ? $userGoal : 'Optimera pensionsuttaget för jämn nettoinkomst och låg skatt.';
        try {
            $aiRes = $this->aiClient->optimizePensionPlan($familyId, $ctx->userId, [
                'user_goal'               => $goalText,
                'user_goal_prompt'        => $goalText,
                'optimization_rules_json' => json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                'pension_context_json'    => json_encode($sanitizedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ]);
        } finally {
            if ($shouldCycleDb && !Database::hasActiveTransaction()) {
                Database::reconnect();
            }
        }

        $rawPayload = $this->unwrapOptimizerPayload($aiRes['result'] ?? null);
        $sanitized = $this->sanitizeProposal($rawPayload, $ownAccounts, $rules);

        // Säkerhetsspärr mot tyst tomhet: kasta 422 med PII-fri nyckel-/typdiagnostik om inga giltiga kontoförslag extraherades
        if ($sanitized['overrides'] === []) {
            $describeMap = static function (mixed $val): string {
                if (!is_array($val)) {
                    $t = gettype($val);
                    return is_string($val) ? "{$t}(len=" . strlen($val) . ')' : $t;
                }
                $parts = [];
                $count = 0;
                foreach ($val as $k => $v) {
                    if ($count >= 12) {
                        $parts[] = '...';
                        break;
                    }
                    $vt = gettype($v);
                    if (is_string($v)) {
                        $parts[] = "{$k}:string(len=" . strlen($v) . ')';
                    } elseif (is_array($v)) {
                        $parts[] = "{$k}:array(" . count($v) . ')';
                    } else {
                        $parts[] = "{$k}:{$vt}";
                    }
                    $count++;
                }
                return implode(', ', $parts);
            };
            $keyInfo = PiiScrubber::scrubString(
                'toppnycklar=[' . $describeMap($aiRes['result'] ?? null) . '], payloadnycklar=[' . $describeMap($rawPayload) . ']'
            );
            throw new RuntimeException(
                'AI-pensionsoptimeraren returnerade inga giltiga kontoförslag (0 matchade account_overrides). ' . $keyInfo,
                422
            );
        }

        $proposalName = trim((string) ($rawPayload['name'] ?? ($rawPayload['suggested_plan_name'] ?? ($rawPayload['plan_name'] ?? ''))));
        if ($proposalName === '') {
            $proposalName = 'AI-optimerad uttagsplan';
        }
        $proposalName = mb_substr($proposalName, 0, 120, 'UTF-8');

        $summaryText = trim((string) ($rawPayload['strategy_summary'] ?? ($rawPayload['description'] ?? ($rawPayload['summary'] ?? ''))));
        $appliedRules = is_array($rawPayload['applied_rules'] ?? null)
            ? array_values(array_filter(array_map(static fn ($r): string => trim((string) $r), $rawPayload['applied_rules']), static fn (string $s): bool => $s !== ''))
            : [];

        $workEndOverride = $sanitized['work_end_month_override'];
        if ($workEndOverride === null && $rules['work_end_month'] !== null) {
            $workEndOverride = $rules['work_end_month'];
        }

        $ephemeral = [
            'name'                    => $proposalName,
            'description'             => $summaryText !== '' ? $summaryText : null,
            'work_end_month_override' => $workEndOverride,
            'ai_rationale'            => [
                'strategy_summary' => $summaryText,
                'applied_rules'    => $appliedRules,
                'warnings'         => $sanitized['warnings'],
                'goal_description' => $userGoal,
                'rules'            => $rules,
            ],
            'overrides'               => $sanitized['overrides'],
        ];

        // Verifiera levande DB-anslutning före den deterministiska PHP-simuleringen (Zero AI Math)
        $this->db();
        $proposedProjection = $this->projectionService->getProjection(
            $familyId,
            $ctx->userId,
            (int) $baseProjection['from_year'],
            (int) $baseProjection['to_year'],
            $ctx->userId,
            (string) $baseProjection['as_of_month'],
            (string) $baseProjection['display_mode'],
            null,
            null,
            $ephemeral
        );

        $baseKpis = $baseProjection['summary_kpis'];
        $propKpis = $proposedProjection['summary_kpis'];
        $diffs = [
            'avg_monthly_net_diff_sek'          => bcsub((string) $propKpis['avg_monthly_net_sek'], (string) $baseKpis['avg_monthly_net_sek'], 2),
            'total_net_payout_diff_sek'         => bcsub((string) $propKpis['total_net_payout_sek'], (string) $baseKpis['total_net_payout_sek'], 2),
            'total_state_tax_diff_sek'          => bcsub((string) $propKpis['total_state_tax_sek'], (string) $baseKpis['total_state_tax_sek'], 2),
            'years_above_state_tax_diff'        => (int) $propKpis['years_above_state_tax_count'] - (int) $baseKpis['years_above_state_tax_count'],
            'ending_remaining_capital_diff_sek' => bcsub((string) $propKpis['ending_remaining_capital_sek'], (string) $baseKpis['ending_remaining_capital_sek'], 2),
        ];

        // Bygg tydlig före/efter-lista per konto
        $baseById = [];
        foreach ($ownAccounts as $oa) {
            $baseById[(int) $oa['account_id']] = $oa;
        }
        $accountChanges = [];
        foreach ($sanitized['overrides'] as $ovr) {
            $aid = (int) $ovr['account_id'];
            $b = $baseById[$aid] ?? null;
            if ($b === null) {
                continue;
            }
            $accountChanges[] = [
                'account_id'            => $aid,
                'display_name'          => (string) $b['display_name'],
                'institution'           => (string) $b['institution'],
                'pension_category'      => (string) $b['pension_category'],
                'before_start_month'    => $b['payout_start_month'],
                'before_duration_type'  => $b['payout_duration_type'],
                'before_duration_years' => $b['payout_duration_years'],
                'after_start_month'     => $ovr['payout_start_month'],
                'after_duration_type'   => $ovr['payout_duration_type'],
                'after_duration_years'  => $ovr['payout_duration_years'],
                'after_payout_events'   => $ovr['payout_events'],
                'after_payout_schedule' => $ovr['payout_schedule'],
                'rationale'             => $ovr['rationale'],
            ];
        }

        $result = [
            'proposal' => [
                'name'                    => $proposalName,
                'description'             => $summaryText !== '' ? $summaryText : null,
                'strategy_summary'        => $summaryText,
                'applied_rules'           => $appliedRules,
                'warnings'                => $sanitized['warnings'],
                'work_end_month_override' => $workEndOverride,
                'account_overrides'       => $sanitized['overrides'],
                'overrides'               => $sanitized['overrides'],
                'account_changes'         => $accountChanges,
                'goal_description'        => $userGoal,
                'rules'                   => $rules,
            ],
            'comparison' => [
                'baseline_kpis' => $baseKpis,
                'proposed_kpis' => $propKpis,
                'diffs'         => $diffs,
                'from_year'     => (int) $baseProjection['from_year'],
                'to_year'       => (int) $baseProjection['to_year'],
                'display_mode'  => (string) $baseProjection['display_mode'],
            ],
            'ai_usage' => [
                'model_name' => $aiRes['model_name'] ?? '',
                'tokens_in'  => (int) ($aiRes['tokens_in'] ?? 0),
                'tokens_out' => (int) ($aiRes['tokens_out'] ?? 0),
                'cost_usd'   => (string) ($aiRes['cost_usd'] ?? '0.000000'),
                'cost_sek'   => (string) ($aiRes['usage']['cost_sek'] ?? '0.00'),
            ],
            'saved_scenario' => null,
        ];

        if (!empty($input['save_immediately'])) {
            $result['saved_scenario'] = $this->saveProposal($ctx, [
                'name'                    => $proposalName,
                'description'             => $summaryText !== '' ? $summaryText : null,
                'work_end_month_override' => $workEndOverride,
                'overrides'               => $sanitized['overrides'],
                'ai_rationale'            => $ephemeral['ai_rationale'],
            ]);
        }

        return $result;
    }

    /**
     * Sparar ett granskat AI-förslag som ny alternativ plan efter förnyad servervalidering.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveProposal(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $baseProjection = $this->projectionService->getProjection($familyId, $ctx->userId, null, null, $ctx->userId);
        $ownAccounts = is_array($baseProjection['accounts_plan'] ?? null) ? $baseProjection['accounts_plan'] : [];

        $rawOverrides = is_array($input['account_overrides'] ?? null)
            ? $input['account_overrides']
            : (is_array($input['overrides'] ?? null) ? $input['overrides'] : []);
        $sanitized = $this->sanitizeProposal([
            'account_overrides'       => $rawOverrides,
            'work_end_month_override' => $input['work_end_month_override'] ?? null,
        ], $ownAccounts, []);

        if ($sanitized['overrides'] === []) {
            throw new InvalidArgumentException('Förslaget saknar giltiga kontoändringar (account_overrides) att spara.');
        }

        $aiRationale = is_array($input['ai_rationale'] ?? null) ? $input['ai_rationale'] : [];
        if ($sanitized['warnings'] !== []) {
            $existingWarnings = is_array($aiRationale['warnings'] ?? null) ? $aiRationale['warnings'] : [];
            $aiRationale['warnings'] = array_values(array_unique(array_merge($existingWarnings, $sanitized['warnings'])));
        }

        $name = trim((string) ($input['name'] ?? 'AI-optimerad uttagsplan'));
        if ($name === '') {
            $name = 'AI-optimerad uttagsplan';
        }

        $saved = $this->scenarioService->createOrCloneScenario($ctx, [
            'name'                    => $name,
            'description'             => isset($input['description']) ? (string) $input['description'] : null,
            'source_type'             => 'AI_OPTIMIZER',
            'work_end_month_override' => $sanitized['work_end_month_override'],
            'ai_rationale'            => $aiRationale,
            'account_overrides'       => $sanitized['overrides'],
            'overrides'               => $sanitized['overrides'],
        ]);
        $saved['saved_overrides_count'] = (int) ($saved['override_count'] ?? count($sanitized['overrides']));
        return $saved;
    }

    /**
     * Sanitiserar och validerar AI-förslaget strikt mot användarens egna konton och svenska regler.
     *
     * @param array<string, mixed> $rawPayload
     * @param list<array<string, mixed>> $ownAccounts
     * @param array<string, mixed> $rules
     * @return array{
     *   overrides: list<array<string, mixed>>,
     *   work_end_month_override: ?string,
     *   warnings: list<string>
     * }
     */
    public function sanitizeProposal(array $rawPayload, array $ownAccounts, array $rules = []): array
    {
        $byId = [];
        foreach ($ownAccounts as $acc) {
            $byId[(int) $acc['account_id']] = $acc;
        }

        $warnings = [];
        if (is_array($rawPayload['warnings'] ?? null)) {
            foreach ($rawPayload['warnings'] as $w) {
                $ws = trim((string) $w);
                if ($ws !== '') {
                    $warnings[] = $ws;
                }
            }
        }

        $workEndOverride = null;
        $rawWend = trim((string) ($rawPayload['work_end_month_override'] ?? ''));
        if ($rawWend !== '') {
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rawWend) === 1) {
                $workEndOverride = $rawWend;
            } else {
                $warnings[] = "Ogiltig sista arbetsmånad från AI ({$rawWend}) ignorerades.";
            }
        }

        $rawList = $rawPayload['account_overrides']
            ?? $rawPayload['overrides']
            ?? $rawPayload['accounts']
            ?? [];
        if (!is_array($rawList)) {
            $rawList = [];
        }

        $overridesOut = [];
        $seen = [];

        foreach ($rawList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $aid = (int) ($item['account_id'] ?? 0);
            if ($aid <= 0 || !isset($byId[$aid])) {
                $warnings[] = "AI-förslaget innehöll okänt eller ej ägt konto-ID ({$aid}) som ignorerades.";
                continue;
            }
            if (isset($seen[$aid])) {
                continue;
            }
            $seen[$aid] = true;

            $acc = $byId[$aid];
            $cat = strtoupper((string) ($acc['pension_category'] ?? 'OCCUPATIONAL'));
            $sub = strtoupper((string) ($acc['pension_subtype'] ?? 'FUND'));
            $isTaxFree = !empty($acc['is_tax_free_payout']);
            $label = (string) ($acc['display_name'] ?? "Konto #{$aid}");

            // 1. payout_start_month
            $startMonth = $acc['payout_start_month'] ?? null;
            if (array_key_exists('payout_start_month', $item) && $item['payout_start_month'] !== null && trim((string) $item['payout_start_month']) !== '') {
                $candStart = trim((string) $item['payout_start_month']);
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $candStart) === 1) {
                    $startMonth = $candStart;
                } else {
                    $warnings[] = "Ogiltig startmånad ({$candStart}) för {$label} — behöll befintlig.";
                }
            }

            // 2. payout_duration_type & payout_duration_years
            $durType = strtoupper(trim((string) ($item['payout_duration_type'] ?? ($acc['payout_duration_type'] ?? 'LIFETIME'))));
            if ($durType !== 'FIXED_YEARS' && $durType !== 'LIFETIME') {
                $durType = 'LIFETIME';
            }
            if ($cat === 'PUBLIC' && in_array($sub, ['INCOME_PENSION', 'PREMIUM_PENSION'], true)) {
                $durType = 'LIFETIME';
            }

            $durYears = null;
            if ($durType === 'FIXED_YEARS') {
                $rawYrs = $item['payout_duration_years'] ?? ($acc['payout_duration_years'] ?? 5);
                $yrs = is_numeric($rawYrs) ? (int) $rawYrs : 5;
                $minYrs = $isTaxFree ? 1 : 5;
                if ($yrs < $minYrs) {
                    $warnings[] = "Uttagstid ({$yrs} år) för {$label} höjdes till lagstadgat minimum ({$minYrs} år).";
                    $yrs = $minYrs;
                } elseif ($yrs > 60) {
                    $yrs = 60;
                }
                $durYears = $yrs;
            }

            // 3. custom_divisor
            $customDiv = null;
            $rawDiv = $item['custom_divisor'] ?? ($item['divisor_override'] ?? null);
            if ($rawDiv !== null && trim((string) $rawDiv) !== '' && is_numeric(str_replace(',', '.', (string) $rawDiv))) {
                $normDiv = DecimalMath::normalize((string) $rawDiv, 2);
                if (DecimalMath::compare($normDiv, '1.00', 2) >= 0 && DecimalMath::compare($normDiv, '60.00', 2) <= 0) {
                    $customDiv = $normDiv;
                }
            }

            // 4. payout_schedule (endast PUBLIC, strikt 0/25/50/75/100 %)
            $cleanSchedule = [];
            if ($cat === 'PUBLIC') {
                $rawSched = $item['payout_schedule'] ?? ($item['payout_schedule_json'] ?? null);
                if (is_string($rawSched)) {
                    $rawSched = json_decode($rawSched, true);
                }
                if (is_array($rawSched) && $rawSched !== []) {
                    $byMonth = [];
                    foreach ($rawSched as $st) {
                        if (!is_array($st)) {
                            continue;
                        }
                        $sm = trim((string) ($st['start_month'] ?? ''));
                        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $sm) !== 1) {
                            $warnings[] = "Ogiltig månad ({$sm}) i uttagsschema för {$label} ignorerades.";
                            continue;
                        }
                        $pctStr = trim((string) ($st['payout_pct'] ?? ''));
                        if (preg_match('/^(0|25|50|75|100)$/', $pctStr) !== 1) {
                            $warnings[] = "Ogiltig uttagsgrad ({$pctStr} %) för {$label} ignorerades (tillåtna: 0/25/50/75/100 %).";
                            continue;
                        }
                        $byMonth[$sm] = ['start_month' => $sm, 'payout_pct' => (int) $pctStr];
                    }
                    ksort($byMonth);
                    $cleanSchedule = array_values($byMonth);
                    // Synka startMonth till första aktiva steget
                    foreach ($cleanSchedule as $cs) {
                        if ($cs['payout_pct'] > 0) {
                            $startMonth = $cs['start_month'];
                            break;
                        }
                    }
                }
            }

            // 5. payout_events (endast OCCUPATIONAL/PRIVATE, 2025 års regler inkl. spärr mot förkortning)
            $cleanEvents = [];
            if ($cat !== 'PUBLIC') {
                $rawEvs = $item['payout_events'] ?? ($item['payout_events_json'] ?? null);
                if (is_string($rawEvs)) {
                    $rawEvs = json_decode($rawEvs, true);
                }
                if (is_array($rawEvs) && $rawEvs !== []) {
                    try {
                        $cleanEvents = $this->projectionService->validateAndNormalizePayoutEvents(
                            $rawEvs,
                            $cat,
                            $durType,
                            $durYears,
                            $startMonth
                        );
                    } catch (InvalidArgumentException $e) {
                        // Om en enstaka händelse (t.ex. ogiltig EXTEND-förkortning) fallerar, validera händelserna en i taget
                        $accepted = [];
                        foreach ($rawEvs as $ev) {
                            if (!is_array($ev)) {
                                continue;
                            }
                            $trial = array_merge($accepted, [$ev]);
                            try {
                                $accepted = $this->projectionService->validateAndNormalizePayoutEvents(
                                    $trial,
                                    $cat,
                                    $durType,
                                    $durYears,
                                    $startMonth
                                );
                            } catch (InvalidArgumentException $evErr) {
                                $warnings[] = "Händelse för {$label} avvisades: " . $evErr->getMessage();
                            }
                        }
                        $cleanEvents = $accepted;
                    }
                }
            }

            $rationale = isset($item['rationale']) && trim((string) $item['rationale']) !== ''
                ? mb_substr(PiiScrubber::scrubString(trim((string) $item['rationale'])), 0, 500, 'UTF-8')
                : null;

            $overridesOut[] = [
                'account_id'            => $aid,
                'payout_start_month'    => $startMonth,
                'payout_duration_type'  => $durType,
                'payout_duration_years' => $durYears,
                'custom_divisor'        => $customDiv,
                'payout_events'         => $cleanEvents,
                'payout_schedule'       => $cleanSchedule,
                'rationale'             => $rationale,
            ];
        }

        return [
            'overrides'               => $overridesOut,
            'work_end_month_override' => $workEndOverride,
            'warnings'                => $warnings,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeOptimizationRules(array $raw): array
    {
        $boolOrDefault = static function (array $src, string $key, bool $def): bool {
            if (!array_key_exists($key, $src)) {
                return $def;
            }
            $v = $src[$key];
            return !($v === false || $v === 0 || $v === '0' || strtolower(trim((string) $v)) === 'false' || $v === null || $v === '');
        };

        $targetNet = null;
        if (isset($raw['target_net_monthly_sek']) && trim((string) $raw['target_net_monthly_sek']) !== '') {
            $norm = DecimalMath::normalize((string) $raw['target_net_monthly_sek'], 2);
            if (DecimalMath::compare($norm, '0.00', 2) > 0) {
                $targetNet = $norm;
            }
        }

        $workEnd = null;
        if (isset($raw['work_end_month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim((string) $raw['work_end_month'])) === 1) {
            $workEnd = trim((string) $raw['work_end_month']);
        }

        $customRules = PiiScrubber::scrubString(trim((string) ($raw['custom_rules'] ?? '')));

        return [
            'withdraw_no_repayment_protection_first' => $boolOrDefault($raw, 'withdraw_no_repayment_protection_first', true),
            'avoid_state_tax'                        => $boolOrDefault($raw, 'avoid_state_tax', true),
            'preserve_tax_free_as_buffer'            => $boolOrDefault($raw, 'preserve_tax_free_as_buffer', true),
            'defer_high_return_funds'                => $boolOrDefault($raw, 'defer_high_return_funds', false),
            'smooth_net_income'                      => $boolOrDefault($raw, 'smooth_net_income', true),
            'target_net_monthly_sek'                 => $targetNet,
            'work_end_month'                         => $workEnd,
            'custom_rules'                           => mb_substr($customRules, 0, 1000, 'UTF-8'),
        ];
    }

    /**
     * Packar rekursivt upp MindStudio-svaret (objekt, nästlade arrayer, JSON-strängar,
     * dubbelkodade JSON-strängar och markdown-kodblock) fram till objektet med `account_overrides`.
     *
     * @return array<string, mixed>
     */
    public function unwrapOptimizerPayload(mixed $raw, int $maxDepth = 6): array
    {
        $current = $raw;
        $wrapKeys = [
            'optimizer_result',
            'optimization_result',
            'pension_optimizer_result',
            'result',
            'output',
            'Output',
            'response',
            'data',
            'payload',
            'json',
            'proposal',
            'plan',
        ];

        for ($step = 0; $step < max(1, $maxDepth); $step++) {
            if (is_string($current)) {
                $str = $current;
                if (str_starts_with($str, "\xEF\xBB\xBF")) {
                    $str = substr($str, 3);
                }
                $str = trim($str);
                if ($str === '') {
                    break;
                }
                // Strippa ev. markdown-stängsel (```json ... ``` eller ``` ... ```)
                if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $str, $m) === 1) {
                    $str = trim($m[1]);
                } elseif (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $str, $m) === 1) {
                    $str = trim($m[1]);
                }

                $decoded = json_decode($str, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    if (is_string($decoded)) {
                        // Dubbelkodad JSON-sträng — avkoda en gång till i nästa varv
                        $current = $decoded;
                        continue;
                    }
                    if (is_array($decoded)) {
                        $current = $decoded;
                        // Faller vidare ned till array-kontrollen direkt i samma varv
                    } else {
                        break;
                    }
                } else {
                    // Fallback: extrahera substring från första '{' till sista '}' och försök igen
                    $firstBrace = strpos($str, '{');
                    $lastBrace = strrpos($str, '}');
                    if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                        $slice = substr($str, $firstBrace, $lastBrace - $firstBrace + 1);
                        $decodedSlice = json_decode($slice, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            if (is_string($decodedSlice)) {
                                $current = $decodedSlice;
                                continue;
                            }
                            if (is_array($decodedSlice)) {
                                $current = $decodedSlice;
                            } else {
                                break;
                            }
                        } else {
                            break;
                        }
                    } else {
                        break;
                    }
                }
            }

            if (!is_array($current)) {
                break;
            }

            // Redan uppackad om account_overrides (eller overrides) finns som array på denna nivå
            if (
                (isset($current['account_overrides']) && is_array($current['account_overrides']))
                || (isset($current['overrides']) && is_array($current['overrides']))
            ) {
                return $current;
            }

            // Leta i kända omslagsnycklar (array eller icke-tom sträng)
            $unwrapped = false;
            foreach ($wrapKeys as $wrapKey) {
                if (!array_key_exists($wrapKey, $current)) {
                    continue;
                }
                $candidate = $current[$wrapKey];
                if (is_array($candidate) || (is_string($candidate) && trim($candidate) !== '')) {
                    $current = $candidate;
                    $unwrapped = true;
                    break;
                }
            }
            if ($unwrapped) {
                continue;
            }

            // Om arrayen bara har en enda nyckel (och den inte är account_overrides), packa upp värdet om det är en array eller JSON-lik sträng
            if (count($current) === 1) {
                $onlyVal = reset($current);
                if (is_array($onlyVal)) {
                    $current = $onlyVal;
                    continue;
                }
                if (is_string($onlyVal)) {
                    $trimmedOnly = trim($onlyVal);
                    if ($trimmedOnly !== '' && (str_contains($trimmedOnly, '{') || str_contains($trimmedOnly, '```') || str_starts_with($trimmedOnly, '"'))) {
                        $current = $onlyVal;
                        continue;
                    }
                }
            }

            // Sista fallback: skanna övriga nycklar efter ett objekt som innehåller account_overrides/overrides/accounts
            foreach ($current as $val) {
                if (!is_array($val) && !(is_string($val) && trim($val) !== '')) {
                    continue;
                }
                $probe = is_array($val) ? $val : json_decode(trim($val), true);
                if (
                    is_array($probe)
                    && (
                        (isset($probe['account_overrides']) && is_array($probe['account_overrides']))
                        || (isset($probe['overrides']) && is_array($probe['overrides']))
                        || (isset($probe['accounts']) && is_array($probe['accounts']))
                    )
                ) {
                    $current = $probe;
                    $unwrapped = true;
                    break;
                }
            }
            if (!$unwrapped) {
                break;
            }
        }

        if (!is_array($current)) {
            if (is_string($raw)) {
                throw new RuntimeException('AI-pensionsoptimeraren returnerade inte giltig JSON.', 502);
            }
            throw new RuntimeException('AI-pensionsoptimeraren returnerade ett tomt eller ogiltigt svar.', 502);
        }

        return $current;
    }
}
