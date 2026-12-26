<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\Pension\PensionOverviewService;
use PDO;
use Throwable;

/**
 * Bygger kompakt, deterministisk (bcmath) och PII-tvättad familjekontext
 * inför anrop till MindStudio `finance_chat` (Fas 2.1d, v2.0.0).
 *
 * - Privat familjedata och `ai_base_context` passerar alltid `PiiScrubber::scrubArray()`/`scrubString()`
 *   (0 råa kontonummer, personnummer, kortnummer eller e-postadresser lämnar servern).
 * - Publika bolagsdata (`investments` och `focused_asset`) passerar `PiiScrubber::scrubPublicFinanceArray()`
 *   så att ISIN-koder, rapportdatum och finansiella siffertabeller förblir helt intakta.
 */
final class ChatContextBuilder
{
    public const BASE_CONTEXT_MAX_CHARS = 4000;

    private ?PDO $injectedPdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
    }

    private function db(): PDO
    {
        if ($this->injectedPdo === null) {
            return Database::ensureAlive();
        }
        try {
            $driver = strtolower((string) $this->injectedPdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'mysql') {
                $this->injectedPdo->query('SELECT 1');
            }
        } catch (Throwable $e) {
            if (Database::isConnectionLostException($e)) {
                $this->injectedPdo = Database::reconnect();
            }
        }
        return $this->injectedPdo;
    }

    /**
     * Hämtar familjens sparade AI-baskontext ur `family_newsletter_settings`.
     *
     * @return array{ai_base_context: ?string, char_count: int, max_length: int, updated_at: ?string}
     */
    public function getBaseContext(int $familyId): array
    {
        $db = $this->db();
        if (
            !CorporateActionEngine::hasTable($db, 'family_newsletter_settings')
            || !CorporateActionEngine::hasColumn($db, 'family_newsletter_settings', 'ai_base_context')
        ) {
            return [
                'ai_base_context' => null,
                'char_count'      => 0,
                'max_length'      => self::BASE_CONTEXT_MAX_CHARS,
                'updated_at'      => null,
            ];
        }

        $stmt = $db->prepare(
            'SELECT ai_base_context, updated_at
             FROM family_newsletter_settings
             WHERE family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId]);
        $row = $stmt->fetch();

        $text = null;
        $updatedAt = null;
        if (is_array($row)) {
            $raw = $row['ai_base_context'] ?? null;
            if (is_string($raw)) {
                $trimmed = trim(str_replace(["\r\n", "\r"], "\n", $raw));
                if ($trimmed !== '') {
                    $text = $trimmed;
                }
            }
            $updatedAt = isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null;
        }

        return [
            'ai_base_context' => $text,
            'char_count'      => $text !== null ? mb_strlen($text, 'UTF-8') : 0,
            'max_length'      => self::BASE_CONTEXT_MAX_CHARS,
            'updated_at'      => $updatedAt,
        ];
    }

    /**
     * Sparar familjens redigerbara AI-baskontext i `family_newsletter_settings` (endast `FAMILY_ADMIN`).
     *
     * @return array{ai_base_context: ?string, char_count: int, max_length: int, updated_at: ?string}
     */
    public function saveBaseContext(TenantContext $ctx, string $rawText): array
    {
        if (!$ctx->isFamilyAdmin()) {
            throw new ChatException('FORBIDDEN', 'Endast familjeadministratör får ändra familjens AI-baskontext.', 403);
        }

        $familyId = $ctx->requireFamilyId();
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $rawText));
        $len = mb_strlen($clean, 'UTF-8');

        if ($len > self::BASE_CONTEXT_MAX_CHARS) {
            throw new ChatException(
                'AI_CONTEXT_TOO_LONG',
                sprintf(
                    'AI-baskontexten får vara högst %d tecken (nuvarande: %d tecken).',
                    self::BASE_CONTEXT_MAX_CHARS,
                    $len
                ),
                422
            );
        }

        $db = $this->db();
        if (!CorporateActionEngine::hasTable($db, 'family_newsletter_settings')) {
            throw new ChatException(
                'SCHEMA_MISSING',
                'Tabellen family_newsletter_settings saknas. Kör SQL-migreringen för Fas 2.1c/2.1d.',
                500
            );
        }

        $valueToStore = $clean === '' ? null : $clean;
        $now = date('Y-m-d H:i:s');

        $chk = $db->prepare('SELECT id FROM family_newsletter_settings WHERE family_id = :fid LIMIT 1');
        $chk->execute([':fid' => $familyId]);
        $existingId = $chk->fetchColumn();

        if ($existingId !== false) {
            $db->prepare(
                'UPDATE family_newsletter_settings
                 SET ai_base_context = :ctx, updated_by_user_id = :uid, updated_at = :uat
                 WHERE family_id = :fid'
            )->execute([
                ':ctx' => $valueToStore,
                ':uid' => $ctx->userId > 0 ? $ctx->userId : null,
                ':uat' => $now,
                ':fid' => $familyId,
            ]);
        } else {
            $db->prepare(
                'INSERT INTO family_newsletter_settings
                   (family_id, news_sweep_enabled, newsletter_enabled, recipient_mode, ai_base_context, updated_by_user_id, updated_at)
                 VALUES
                   (:fid, 0, 0, \'ALL_ACTIVE\', :ctx, :uid, :uat)'
            )->execute([
                ':fid' => $familyId,
                ':ctx' => $valueToStore,
                ':uid' => $ctx->userId > 0 ? $ctx->userId : null,
                ':uat' => $now,
            ]);
        }

        if (CorporateActionEngine::hasTable($db, 'audit_logs')) {
            try {
                Auth::auditLog(
                    $familyId,
                    $ctx->userId,
                    $ctx->actorRole(),
                    'AI_BASE_CONTEXT_UPDATED',
                    'family_newsletter_settings',
                    (string) $familyId,
                    ['char_count' => $len]
                );
            } catch (Throwable) {
                // Audit-logg får aldrig bryta sparning i minimala miljöer
            }
        }

        return $this->getBaseContext($familyId);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function build(int $familyId, array $filters = [], ?int $contextFamilyAssetId = null, ?int $userId = null): array
    {
        $db = $this->db();
        $visibility = new AccountVisibilityService($db);

        $pensionOnly = !empty($filters['pension_only']) && in_array(strtolower((string) $filters['pension_only']), ['1', 'true', 'yes', 'on'], true);
        $includePension = $pensionOnly || (!empty($filters['include_pension']) && in_array(strtolower((string) $filters['include_pension']), ['1', 'true', 'yes', 'on'], true));
        $filters['include_pension'] = $includePension ? '1' : '0';

        // Verifiera tidigt att ev. fokuserat bolag verkligen tillhör sessionens familj och är synligt för användaren
        if ($contextFamilyAssetId !== null && $contextFamilyAssetId > 0) {
            $this->assertFamilyOwnsAsset($db, $familyId, $contextFamilyAssetId);
            if (!$visibility->canViewAsset($familyId, $userId, $contextFamilyAssetId)) {
                throw new ChatException('CONTEXT_ASSET_NOT_FOUND', 'Valt värdepapper hittades inte eller kräver pensionsfullmakt.', 403);
            }
        }

        $dashboard = (new DashboardAnalyticsService($db))->getOverview($familyId, $filters, $userId);

        $budgetByGroup = [];
        $allSubcats = [];
        foreach ($dashboard['budget_groups'] ?? [] as $g) {
            $budgetByGroup[] = [
                'name'               => (string) $g['name'],
                'role'               => (string) $g['role'],
                'budget_period_sek'  => (string) $g['budget_period'],
                'actual_period_sek'  => (string) $g['actual_period'],
                'variance_sek'       => (string) $g['variance_kr'],
                'variance_pct'       => $g['variance_pct'],
                'forecast_year_sek'  => (string) $g['forecast_full_year'],
                'budget_year_sek'    => (string) $g['budget_full_year'],
                'status'             => (string) $g['status_tone'],
            ];

            foreach ($g['subcategories'] ?? [] as $sub) {
                $absActual = DecimalMath::abs((string) $sub['actual_period'], 2);
                $absVar = DecimalMath::abs((string) $sub['variance_kr'], 2);
                $allSubcats[] = [
                    'group_name'        => (string) $g['name'],
                    'name'              => (string) $sub['name'],
                    'role'              => (string) $sub['role'],
                    'budget_period_sek' => (string) $sub['budget_period'],
                    'actual_period_sek' => (string) $sub['actual_period'],
                    'variance_sek'      => (string) $sub['variance_kr'],
                    'forecast_year_sek' => (string) $sub['forecast_full_year'],
                    '_sort_score'       => (float) DecimalMath::add($absActual, $absVar, 2),
                ];
            }
        }

        usort($allSubcats, static fn (array $a, array $b): int => $b['_sort_score'] <=> $a['_sort_score']);
        $topSubcategories = array_map(static function (array $s): array {
            unset($s['_sort_score']);
            return $s;
        }, array_slice($allSubcats, 0, 25));

        $monthlyCashflow = [];
        foreach ($dashboard['charts']['monthly_cashflow'] ?? [] as $mc) {
            $monthlyCashflow[] = [
                'month'          => (string) $mc['label'],
                'is_actual'      => (bool) $mc['is_actual'],
                'income_sek'     => (string) ($mc['is_actual'] ? $mc['income_actual'] : $mc['income_budget']),
                'expense_sek'    => (string) ($mc['is_actual'] ? $mc['expense_actual'] : $mc['expense_budget']),
                'net_sek'        => (string) ($mc['is_actual'] ? $mc['net_actual'] : $mc['net_budget']),
                'income_budget'  => (string) $mc['income_budget'],
                'expense_budget' => (string) $mc['expense_budget'],
            ];
        }

        // Kontosammanfattning per kontoklass — enbart visningsnamn & maskat suffix
        $accountsSummary = [];
        foreach ($dashboard['accounts_by_class'] ?? [] as $cls) {
            $items = [];
            foreach ($cls['accounts'] ?? [] as $acc) {
                $items[] = [
                    'display_name'          => PiiScrubber::scrubString((string) $acc['display_name']),
                    'account_number_masked' => $acc['account_number_masked'] !== null ? (string) $acc['account_number_masked'] : null,
                    'institution'           => PiiScrubber::scrubString((string) $acc['institution']),
                    'balance_sek'           => (string) $acc['current_balance_sek'],
                    'balance_as_of_date'    => $acc['balance_as_of_date'],
                ];
            }
            $accountsSummary[] = [
                'class_code'   => (string) $cls['class_code'],
                'label'        => (string) $cls['label'],
                'subtotal_sek' => (string) $cls['subtotal_sek'],
                'accounts'     => $items,
            ];
        }

        // Investeringssammanfattning (bakåtkompatibel) + full berikad `investments`-sektion (Fas 2.1d)
        $investmentsSummary = [
            'total_market_value_sek' => (string) ($dashboard['kpis']['net_worth']['investments_sek'] ?? '0.00'),
            'total_cost_basis_sek'   => '0.00',
            'unrealized_pnl_sek'     => '0.00',
            'unrealized_pnl_pct'     => '0.00',
            'cash_balance_sek'       => '0.00',
            'top_holdings'           => [],
        ];
        $investmentsDetailed = [
            'kpis'             => [],
            'holdings'         => [],
            'watchlist'        => [],
            'indirect'         => [],
            'delisted_frozen'  => [],
            'exited_top'       => [],
        ];

        try {
            $invPensionMode = $pensionOnly ? 'only' : ($includePension ? 'include' : 'exclude');
            $poAll = (new PortfolioOverviewService($db))->getOverview($familyId, null, true, 'ALL', $userId, $invPensionMode);
            if (is_array($poAll['kpis'] ?? null)) {
                $investmentsSummary['total_market_value_sek'] = (string) ($poAll['kpis']['total_market_value_sek'] ?? '0.00');
                $investmentsSummary['total_cost_basis_sek'] = (string) ($poAll['kpis']['total_cost_basis_sek'] ?? '0.00');
                $investmentsSummary['unrealized_pnl_sek'] = (string) ($poAll['kpis']['unrealized_pnl_sek'] ?? '0.00');
                $investmentsSummary['unrealized_pnl_pct'] = (string) ($poAll['kpis']['unrealized_pnl_pct'] ?? '0.00');
                $investmentsSummary['cash_balance_sek'] = (string) ($poAll['kpis']['cash_balance_sek'] ?? '0.00');
                $investmentsDetailed['kpis'] = $poAll['kpis'];
            }

            $activeForTop = [];
            $exitedCandidates = [];

            foreach ($poAll['holdings'] ?? [] as $h) {
                $status = strtoupper((string) ($h['status'] ?? 'ACTIVE'));
                $compact = $this->formatHoldingForChat($h);

                if ($status === 'ACTIVE') {
                    $investmentsDetailed['holdings'][] = $compact;
                    $activeForTop[] = [
                        'name'               => (string) ($h['name'] ?? ''),
                        'asset_type'         => (string) ($h['asset_type'] ?? 'STOCK'),
                        'weight_pct'         => (string) ($h['weight_pct'] ?? '0.0'),
                        'market_value_sek'   => (string) ($h['market_value_sek'] ?? '0.00'),
                        'unrealized_pnl_pct' => (string) ($h['unrealized_pnl_pct'] ?? '0.00'),
                    ];
                } elseif ($status === 'WATCHLIST') {
                    $investmentsDetailed['watchlist'][] = $compact;
                } elseif ($status === 'INDIRECT_HOLDING') {
                    $investmentsDetailed['indirect'][] = $compact;
                } elseif ($status === 'DELISTED_FROZEN') {
                    $investmentsDetailed['delisted_frozen'][] = $compact;
                } elseif ($status === 'EXITED') {
                    $realized = (string) ($h['realized_pnl_sek'] ?? '0.00');
                    $divs = (string) ($h['dividends_sek'] ?? '0.00');
                    if (
                        DecimalMath::compare($realized, '0', 2) !== 0
                        || DecimalMath::compare($divs, '0', 2) !== 0
                    ) {
                        $compact['realized_pnl_sek'] = $realized;
                        $compact['dividends_sek'] = $divs;
                        $compact['_abs_sort'] = abs((float) DecimalMath::add($realized, $divs, 2));
                        $exitedCandidates[] = $compact;
                    }
                }
            }

            usort($exitedCandidates, static fn (array $a, array $b): int => $b['_abs_sort'] <=> $a['_abs_sort']);
            $investmentsDetailed['exited_top'] = array_map(static function (array $item): array {
                unset($item['_abs_sort']);
                return $item;
            }, array_slice($exitedCandidates, 0, 15));

            $investmentsSummary['top_holdings'] = array_slice($activeForTop, 0, 15);
        } catch (Throwable) {
            // Ignorera i minimalt testschema
        }

        // Familjens redigerbara AI-baskontext (strikt PII-tvättad)
        $baseCtxInfo = $this->getBaseContext($familyId);
        $baseCtxScrubbed = $baseCtxInfo['ai_base_context'] !== null
            ? PiiScrubber::scrubString($baseCtxInfo['ai_base_context'])
            : null;

        // Privat ekonomidel: full PiiScrubber::scrubArray()
        $privatePart = PiiScrubber::scrubArray([
            'as_of_date'          => (string) ($dashboard['as_of_date'] ?? date('Y-m-d')),
            'period'              => [
                'year'                  => (int) ($dashboard['filters']['year'] ?? date('Y')),
                'period_mode'           => (string) ($dashboard['filters']['period_mode'] ?? 'YTD'),
                'month'                 => (int) ($dashboard['filters']['month'] ?? date('n')),
                'ytd_month'             => (int) ($dashboard['filters']['ytd_month'] ?? date('n')),
                'include_extraordinary' => (bool) ($dashboard['filters']['include_extraordinary'] ?? false),
                'include_real_estate'   => (bool) ($dashboard['filters']['include_real_estate'] ?? true),
                'budget_version'        => (string) ($dashboard['filters']['budget_version'] ?? 'current'),
            ],
            'kpis'                => $dashboard['kpis'] ?? [],
            'budget_by_group'     => $budgetByGroup,
            'top_subcategories'   => $topSubcategories,
            'monthly_cashflow'    => $monthlyCashflow,
            'accounts_summary'    => $accountsSummary,
            'investments_summary' => $investmentsSummary,
        ]);

        // Publik bolagsdel: scrubPublicFinanceArray() bevarar ISIN, datum & finansiella siffertabeller
        $context = array_merge(
            ['ai_base_context' => $baseCtxScrubbed],
            $privatePart,
            ['investments' => PiiScrubber::scrubPublicFinanceArray($investmentsDetailed)]
        );

        // Dedikerad pensionssummering (strikt filtrerad på användarens synliga pensionskonton)
        if ($includePension && $userId !== null && $userId > 0) {
            try {
                $penOverview = (new PensionOverviewService($db))->getOverview($familyId, $userId);
                $context['pension_summary'] = PiiScrubber::scrubArray([
                    'pension_only' => $pensionOnly,
                    'kpis'         => $penOverview['kpis'] ?? [],
                    'accounts'     => array_map(static fn (array $a): array => [
                        'display_name'          => (string) ($a['display_name'] ?? ''),
                        'institution'           => (string) ($a['institution'] ?? ''),
                        'account_number_masked' => $a['account_number_masked'] ?? null,
                        'owner_name'            => $a['owner_name'] ?? null,
                        'is_owner'              => !empty($a['is_owner']),
                        'is_shared_via_grant'   => !empty($a['is_shared_via_grant']),
                        'is_securities_account' => !empty($a['is_securities_account']),
                        'total_value_sek'       => (string) ($a['total_value_sek'] ?? '0.00'),
                    ], $penOverview['accounts'] ?? []),
                ]);
            } catch (Throwable) {
            }
        }

        // Fokuserat bolag (när användaren klickat "Fråga AI om detta bolag" eller angett context_asset_id)
        if ($contextFamilyAssetId !== null && $contextFamilyAssetId > 0) {
            $focused = $this->buildFocusedAssetContext($db, $familyId, $contextFamilyAssetId, $userId);
            if ($focused !== null) {
                $context['focused_asset'] = PiiScrubber::scrubPublicFinanceArray($focused);
            }
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $h
     * @return array<string, mixed>
     */
    private function formatHoldingForChat(array $h): array
    {
        $r52 = is_array($h['range_52w'] ?? null) ? $h['range_52w'] : null;
        $val = is_array($h['latest_valuation'] ?? null) ? $h['latest_valuation'] : null;

        $entry = [
            'family_asset_id'     => (int) ($h['id'] ?? 0),
            'name'                => (string) ($h['name'] ?? ''),
            'ticker'              => $h['ticker'] !== null ? (string) $h['ticker'] : null,
            'isin'                => $h['isin'] !== null ? (string) $h['isin'] : null,
            'asset_type'          => (string) ($h['asset_type'] ?? 'STOCK'),
            'status'              => (string) ($h['status'] ?? 'ACTIVE'),
            'sector'              => (string) ($h['sector_name'] ?? 'Övrigt'),
            'weight_pct'          => (string) ($h['weight_pct'] ?? '0.0'),
            'market_value_sek'    => (string) ($h['market_value_sek'] ?? '0.00'),
            'unrealized_pnl_pct'  => (string) ($h['unrealized_pnl_pct'] ?? '0.00'),
            'price_date'          => $h['price_date'] !== null ? (string) $h['price_date'] : null,
            'current_price'       => $h['current_price_native'] !== null ? (string) $h['current_price_native'] : null,
            'instrument_currency' => (string) ($h['currency'] ?? 'SEK'),
            'change_1v_pct'       => $h['change_1v_pct'] !== null ? (string) $h['change_1v_pct'] : null,
            'change_1m_pct'       => $h['change_1m_pct'] !== null ? (string) $h['change_1m_pct'] : null,
            'rsi_14'              => $h['rsi_14'] !== null ? (string) $h['rsi_14'] : null,
            'range_52w'           => $r52 !== null ? [
                'min' => (string) ($r52['low'] ?? ''),
                'max' => (string) ($r52['high'] ?? ''),
                'pct' => $r52['position_pct'] ?? null,
            ] : null,
            'valuation'           => $val !== null ? [
                'period_label'       => (string) ($val['period_label'] ?? ''),
                'valuation_currency' => (string) ($val['valuation_currency'] ?? ($h['currency'] ?? 'SEK')),
                'neg_min'            => (string) ($val['neg_min'] ?? ''),
                'neg_max'            => (string) ($val['neg_max'] ?? ''),
                'neutral_min'        => (string) ($val['neutral_min'] ?? ''),
                'neutral_max'        => (string) ($val['neutral_max'] ?? ''),
                'pos_min'            => (string) ($val['pos_min'] ?? ''),
                'pos_max'            => (string) ($val['pos_max'] ?? ''),
                'zone'               => $val['zone'] ?? null,
            ] : null,
        ];

        if (!empty($h['underlying_asset_id'])) {
            $entry['underlying_asset_id'] = (int) $h['underlying_asset_id'];
            $entry['exposure_direction'] = $h['exposure_direction'] ?? null;
        }
        if (!empty($h['linked_certificates']) && is_array($h['linked_certificates'])) {
            $entry['linked_certificates'] = $h['linked_certificates'];
        }

        return $entry;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function buildFocusedAssetContext(PDO $db, int $familyId, int $familyAssetId, ?int $userId = null): ?array
    {
        $detail = (new AssetDetailService($db))->getAssetDetail($familyId, $familyAssetId, $userId);
        $a = $detail['asset'] ?? null;
        if (!is_array($a) || empty($a['id'])) {
            return null;
        }

        $s = is_array($detail['summary'] ?? null) ? $detail['summary'] : [];
        $ind = is_array($s['indicators'] ?? null) ? $s['indicators'] : [];

        // Senaste kompletta 6-sektions kvartalsrapport (utan rå PDF-text, _meta eller search_profile)
        $latestReport = null;
        foreach ($detail['reports'] ?? [] as $rep) {
            if (!is_array($rep)) {
                continue;
            }
            $analysis = $rep['ai_analysis_json'] ?? $rep['ai_analysis'] ?? null;
            if (!is_array($analysis) || $analysis === []) {
                continue;
            }
            unset($analysis['_meta'], $analysis['search_profile']);
            $repYear = (int) ($rep['year'] ?? $rep['report_year'] ?? 0);
            $repQuarter = (string) ($rep['quarter'] ?? $rep['report_quarter'] ?? '');
            $latestReport = [
                'period'             => (string) ($rep['period_label'] ?? trim($repQuarter . ' ' . $repYear)),
                'report_year'        => $repYear,
                'report_quarter'     => $repQuarter,
                'valuation_currency' => (string) ($rep['valuation_currency'] ?? ($a['currency'] ?? 'SEK')),
                'overall_signal'     => $rep['overall_signal'] ?? null,
                'bands'              => [
                    'neg_min'     => $rep['neg_min'] ?? null,
                    'neg_max'     => $rep['neg_max'] ?? null,
                    'neutral_min' => $rep['neutral_min'] ?? null,
                    'neutral_max' => $rep['neutral_max'] ?? null,
                    'pos_min'     => $rep['pos_min'] ?? null,
                    'pos_max'     => $rep['pos_max'] ?? null,
                ],
                'ai_analysis'        => $analysis,
            ];
            break;
        }

        // Senaste 5 kopplade bolagsnyheterna
        $latestNews = [];
        foreach (array_slice($detail['news'] ?? [], 0, 5) as $n) {
            if (!is_array($n)) {
                continue;
            }
            $latestNews[] = [
                'published_at'           => (string) ($n['published_at'] ?? ''),
                'headline'               => (string) ($n['headline'] ?? ''),
                'news_summary'           => (string) ($n['news_summary'] ?? ''),
                'impact_analysis'        => $n['impact_analysis'] ?? null,
                'overall_sentiment'      => (string) ($n['overall_sentiment'] ?? 'NEUTRAL'),
                'asset_impact_sentiment' => (string) ($n['asset_impact_sentiment'] ?? ($n['overall_sentiment'] ?? 'NEUTRAL')),
                'asset_impact_note'      => $n['asset_impact_note'] ?? null,
                'source_url'             => (string) ($n['source_url'] ?? ''),
            ];
        }

        $latestCard = null;
        if (is_array($detail['latest_analysis_card'] ?? null)) {
            $lc = $detail['latest_analysis_card'];
            $latestCard = [
                'source'           => (string) ($lc['source'] ?? ''),
                'analysis_date'    => (string) ($lc['analysis_date'] ?? ''),
                'year_week'        => (string) ($lc['year_week'] ?? ''),
                'sentiment'        => (string) ($lc['sentiment'] ?? 'NEUTRAL'),
                'signal_label'     => (string) ($lc['signal_label'] ?? ''),
                'signal_direction' => $lc['signal_direction'] ?? null,
                'summary'          => (string) ($lc['summary'] ?? ''),
            ];
        }

        return [
            'family_asset_id'     => (int) $a['id'],
            'name'                => (string) ($a['name'] ?? ''),
            'ticker'              => $a['ticker'] !== null ? (string) $a['ticker'] : null,
            'isin'                => $a['isin'] !== null ? (string) $a['isin'] : null,
            'asset_type'          => (string) ($a['asset_type'] ?? 'STOCK'),
            'status'              => (string) ($a['status'] ?? 'ACTIVE'),
            'sector'              => (string) ($a['sector_name'] ?? 'Övrigt'),
            'country'             => $a['country'] ?? null,
            'currency'            => (string) ($a['currency'] ?? 'SEK'),
            'position'            => [
                'quantity'           => (string) ($s['quantity'] ?? '0'),
                'avg_cost_sek'       => (string) ($s['avg_cost_sek'] ?? '0.00'),
                'current_price'      => $s['current_price_native'] ?? null,
                'current_price_sek'  => $s['current_price_sek'] ?? null,
                'market_value_sek'   => (string) ($s['market_value_sek'] ?? '0.00'),
                'unrealized_pnl_sek' => (string) ($s['unrealized_pnl_sek'] ?? '0.00'),
                'unrealized_pnl_pct' => (string) ($s['unrealized_pnl_pct'] ?? '0.00'),
                'realized_pnl_sek'   => (string) ($s['realized_pnl_sek'] ?? '0.00'),
                'dividends_sek'      => (string) ($s['dividends_sek'] ?? '0.00'),
            ],
            'indicators'          => [
                'change_1d_pct'  => $ind['change_1d_pct'] ?? null,
                'change_1v_pct'  => $ind['change_1v_pct'] ?? null,
                'change_1m_pct'  => $ind['change_1m_pct'] ?? null,
                'change_ytd_pct' => $ind['change_ytd_pct'] ?? null,
                'rsi_14'         => $ind['rsi_14'] ?? null,
                'range_52w'      => $ind['range_52w'] ?? null,
            ],
            'latest_valuation'    => $detail['latest_valuation'] ?? null,
            'latest_report'       => $latestReport,
            'latest_news'         => $latestNews,
            'latest_analysis_card' => $latestCard,
            'underlying_asset'    => $a['underlying_asset'] ?? null,
            'exposure_direction'  => $a['exposure_direction'] ?? null,
            'linked_certificates' => $a['linked_certificates'] ?? [],
        ];
    }

    /**
     * @return array{id: int, name: string, ticker: ?string, status: string}
     */
    private function assertFamilyOwnsAsset(PDO $db, int $familyId, int $familyAssetId): array
    {
        $stmt = $db->prepare(
            'SELECT id, name, ticker, status
             FROM family_assets
             WHERE id = :aid AND family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':aid' => $familyAssetId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new ChatException('CONTEXT_ASSET_NOT_FOUND', 'Valt värdepapper hittades inte i din familj.', 404);
        }
        return [
            'id'     => (int) $row['id'],
            'name'   => (string) $row['name'],
            'ticker' => $row['ticker'] !== null ? (string) $row['ticker'] : null,
            'status' => (string) ($row['status'] ?? 'ACTIVE'),
        ];
    }
}
