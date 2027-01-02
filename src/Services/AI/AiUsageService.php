<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Live AI-kostnadsuppföljning (Fas 1.5, v1.0.0) med strikt RBAC & Tenant-isolering.
 *
 * - FAMILY_ADMIN: ser hela familjens aggregerade AI-kostnad per månad, workflow och användare.
 * - FAMILY_MEMBER: ser ENBART sin egen AI-användning (scope = 'SELF').
 * - SYSTEM_ADMIN (scope=system): ser systemaggregerad översikt per familj & workflow utan privata texter.
 */
final class AiUsageService
{
    public const WORKFLOW_LABELS = [
        'CATEGORIZE_BATCH'      => 'Kategorisering (batch)',
        'ANALYZE_IMPORT_FORMAT' => 'Formatanalys (Spår 1)',
        'IMPORT_TYPE_CLASSIFY'  => 'Typklassificering (import)',
        'EXTRACT_DOCUMENT_ROWS' => 'PDF & skärmdump (Spår 2)',
        'FINANCE_CHAT'          => 'AI-Chatt',
        'VISION_OCR'            => 'Vision/OCR (äldre)',
        'CHAT_SIMPLE'           => 'Chatt enkel (äldre)',
        'CHAT_DEEP'             => 'Chatt djup (äldre)',
        'REPORT_ANALYSIS'       => 'Rapportanalys',
        'NEWS_SWEEP'            => 'Nyhetssvep',
        'QUARTERLY_REPORT'      => 'Kvartalsrapport (AI)',
        'REPORT_REWRITE'        => 'Lättläst omskrivning',
        'ENTITY_DISCOVERY'      => 'Entitetsupptäckt',
        'DAILY_NEWS_SWEEP'      => 'Dagligt nyhetssvep',
        'WEEKLY_NEWSLETTER'     => 'Veckobrev',
        'SINGLE_ASSET_ANALYSIS' => 'Bolagsanalys (On-demand)',
        'PENSION_OPTIMIZE'      => 'Pensionsoptimerare (AI)',
    ];

    public const WORKFLOW_COLORS = [
        'CATEGORIZE_BATCH'      => '#0F766E', // teal-700
        'ANALYZE_IMPORT_FORMAT' => '#0284C7', // sky-600
        'IMPORT_TYPE_CLASSIFY'  => '#0D9488', // teal-600
        'EXTRACT_DOCUMENT_ROWS' => '#2563EB', // blue-600
        'FINANCE_CHAT'          => '#4F46E5', // indigo-600
        'QUARTERLY_REPORT'      => '#7C3AED', // violet-600
        'REPORT_REWRITE'        => '#9333EA', // purple-600
        'ENTITY_DISCOVERY'      => '#D97706', // amber-600
        'DAILY_NEWS_SWEEP'      => '#059669', // emerald-600
        'WEEKLY_NEWSLETTER'     => '#E11D48', // rose-600
        'SINGLE_ASSET_ANALYSIS' => '#0891B2', // cyan-600
        'PENSION_OPTIMIZE'      => '#14B8A6', // teal-500
        'VISION_OCR'            => '#94A3B8',
        'CHAT_SIMPLE'           => '#818CF8',
        'CHAT_DEEP'             => '#4338CA',
        'REPORT_ANALYSIS'       => '#6D28D9',
        'NEWS_SWEEP'            => '#10B981',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getUsageReport(TenantContext $ctx, array $params = []): array
    {
        $requestedScope = strtolower(trim((string) ($params['scope'] ?? '')));
        if ($requestedScope === 'system') {
            if (!$ctx->isSystemAdmin) {
                throw new RuntimeException('Åtkomst nekad. Systemöversikt kräver SYSTEM_ADMIN.');
            }
            return $this->getSystemReport($params);
        }

        $familyId = $ctx->requireFamilyId();
        $isAdmin = $ctx->isFamilyAdmin();
        $scope = $isAdmin ? 'FAMILY' : 'SELF';

        $currentYm = date('Y-m');
        $currentYear = (int) date('Y');
        $yearFilter = isset($params['year']) && is_numeric($params['year'])
            ? max(2020, min(2100, (int) $params['year']))
            : null;
        $monthsCount = isset($params['months']) && is_numeric($params['months'])
            ? max(1, min(24, (int) $params['months']))
            : 6;

        if ($yearFilter !== null) {
            $fromDate = sprintf('%04d-01-01 00:00:00', $yearFilter);
            $toDate = sprintf('%04d-12-31 23:59:59', $yearFilter);
            $monthKeys = [];
            for ($m = 1; $m <= 12; $m++) {
                $monthKeys[] = sprintf('%04d-%02d', $yearFilter, $m);
            }
        } else {
            $startTs = strtotime(sprintf('-%d months', $monthsCount - 1), strtotime(date('Y-m-01')));
            $fromDate = date('Y-m-01 00:00:00', $startTs !== false ? $startTs : time());
            $toDate = date('Y-m-t 23:59:59');
            $monthKeys = [];
            for ($i = $monthsCount - 1; $i >= 0; $i--) {
                $ts = strtotime(sprintf('-%d months', $i), strtotime(date('Y-m-01')));
                $monthKeys[] = date('Y-m', $ts !== false ? $ts : time());
            }
        }

        // Hämta samtliga relevanta rader och summera deterministiskt i PHP (DecimalMath)
        // Standard SQL (SUBSTR fungerar identiskt i MySQL 8 och SQLite).
        $where = 'a.family_id = :fid AND a.created_at >= :from_dt AND a.created_at <= :to_dt';
        $bind = [':fid' => $familyId, ':from_dt' => $fromDate, ':to_dt' => $toDate];
        if (!$isAdmin) {
            $where .= ' AND a.user_id = :uid';
            $bind[':uid'] = $ctx->userId;
        }

        $sql = "SELECT a.workflow_type, a.user_id, a.cost_usd, a.cost_sek, a.fx_usd_sek,
                       a.tokens_in, a.tokens_out, a.status, a.created_at,
                       u.display_name AS user_display_name, u.email AS user_email
                FROM ai_usage_logs a
                LEFT JOIN users u ON u.id = a.user_id
                WHERE {$where}
                ORDER BY a.created_at ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        // Hämta separata YTD- och månadssiffror för innevarande år
        $ytdWhere = 'a.family_id = :fid AND a.created_at >= :ytd_start';
        $ytdBind = [':fid' => $familyId, ':ytd_start' => sprintf('%04d-01-01 00:00:00', $currentYear)];
        if (!$isAdmin) {
            $ytdWhere .= ' AND a.user_id = :uid';
            $ytdBind[':uid'] = $ctx->userId;
        }
        $ytdStmt = $this->pdo->prepare(
            "SELECT a.cost_usd, a.cost_sek, a.fx_usd_sek, a.created_at FROM ai_usage_logs a WHERE {$ytdWhere}"
        );
        $ytdStmt->execute($ytdBind);
        $ytdRows = $ytdStmt->fetchAll();

        $thisMonthUsd = '0.000000';
        $thisMonthSek = '0.00';
        $thisMonthCalls = 0;
        $ytdUsd = '0.000000';
        $ytdSek = '0.00';
        $ytdCalls = 0;
        $latestFx = (new AiUsageLogger($this->pdo))->resolveUsdToSekRate();

        foreach ($ytdRows as $yr) {
            $ytdCalls++;
            $ytdUsd = DecimalMath::add($ytdUsd, (string) $yr['cost_usd'], 6);
            $ytdSek = DecimalMath::add($ytdSek, (string) $yr['cost_sek'], 2);
            if (substr((string) $yr['created_at'], 0, 7) === $currentYm) {
                $thisMonthCalls++;
                $thisMonthUsd = DecimalMath::add($thisMonthUsd, (string) $yr['cost_usd'], 6);
                $thisMonthSek = DecimalMath::add($thisMonthSek, (string) $yr['cost_sek'], 2);
            }
        }

        // Aggregera periodens rader per månad, workflow och användare
        $monthlyByWf = [];
        foreach ($monthKeys as $mk) {
            $monthlyByWf[$mk] = [];
        }
        $byWorkflow = [];
        $byUser = [];
        $periodCalls = 0;
        $periodUsd = '0.000000';
        $periodSek = '0.00';

        foreach ($rows as $r) {
            $wf = (string) $r['workflow_type'];
            $ym = substr((string) $r['created_at'], 0, 7);
            $usd = DecimalMath::normalize((string) $r['cost_usd'], 6);
            $sek = DecimalMath::normalize((string) $r['cost_sek'], 2);
            $tin = (int) $r['tokens_in'];
            $tout = (int) $r['tokens_out'];

            $periodCalls++;
            $periodUsd = DecimalMath::add($periodUsd, $usd, 6);
            $periodSek = DecimalMath::add($periodSek, $sek, 2);

            if (isset($monthlyByWf[$ym])) {
                $monthlyByWf[$ym][$wf] = DecimalMath::add($monthlyByWf[$ym][$wf] ?? '0.000000', $usd, 6);
            }

            if (!isset($byWorkflow[$wf])) {
                $byWorkflow[$wf] = [
                    'workflow_type' => $wf,
                    'label'         => self::WORKFLOW_LABELS[$wf] ?? $wf,
                    'color'         => self::WORKFLOW_COLORS[$wf] ?? '#64748B',
                    'calls'         => 0,
                    'tokens_in'     => 0,
                    'tokens_out'    => 0,
                    'cost_usd'      => '0.000000',
                    'cost_sek'      => '0.00',
                ];
            }
            $byWorkflow[$wf]['calls']++;
            $byWorkflow[$wf]['tokens_in'] += $tin;
            $byWorkflow[$wf]['tokens_out'] += $tout;
            $byWorkflow[$wf]['cost_usd'] = DecimalMath::add($byWorkflow[$wf]['cost_usd'], $usd, 6);
            $byWorkflow[$wf]['cost_sek'] = DecimalMath::add($byWorkflow[$wf]['cost_sek'], $sek, 2);

            $uidKey = $r['user_id'] !== null ? (int) $r['user_id'] : 0;
            if (!isset($byUser[$uidKey])) {
                $byUser[$uidKey] = [
                    'user_id'      => $uidKey > 0 ? $uidKey : null,
                    'is_cron'      => $uidKey === 0,
                    'display_name' => $uidKey > 0
                        ? (string) ($r['user_display_name'] ?: ($r['user_email'] ?: 'Användare'))
                        : 'SYSTEM_CRON (Automatiska jobb)',
                    'calls'        => 0,
                    'cost_usd'     => '0.000000',
                    'cost_sek'     => '0.00',
                ];
            }
            $byUser[$uidKey]['calls']++;
            $byUser[$uidKey]['cost_usd'] = DecimalMath::add($byUser[$uidKey]['cost_usd'], $usd, 6);
            $byUser[$uidKey]['cost_sek'] = DecimalMath::add($byUser[$uidKey]['cost_sek'], $sek, 2);
        }

        // Bygg stapelserie per månad och workflow för ApexCharts
        $workflowKeys = array_keys($byWorkflow);
        $monthlySeries = [];
        foreach ($workflowKeys as $wk) {
            $data = [];
            foreach ($monthKeys as $mk) {
                $data[] = (float) ($monthlyByWf[$mk][$wk] ?? '0.000000');
            }
            $monthlySeries[] = [
                'workflow_type' => $wk,
                'name'          => self::WORKFLOW_LABELS[$wk] ?? $wk,
                'color'         => self::WORKFLOW_COLORS[$wk] ?? '#64748B',
                'data'          => $data,
            ];
        }

        usort($byWorkflow, static fn (array $a, array $b): int => DecimalMath::compare($b['cost_usd'], $a['cost_usd'], 6));
        usort($byUser, static fn (array $a, array $b): int => DecimalMath::compare($b['cost_usd'], $a['cost_usd'], 6));

        return [
            'scope'           => $scope,
            'is_family_admin' => $isAdmin,
            'fx_usd_sek_rate' => $latestFx,
            'kpis'            => [
                'this_month_usd'   => $thisMonthUsd,
                'this_month_sek'   => $thisMonthSek,
                'this_month_calls' => $thisMonthCalls,
                'ytd_usd'          => $ytdUsd,
                'ytd_sek'          => $ytdSek,
                'ytd_calls'        => $ytdCalls,
                'period_usd'       => $periodUsd,
                'period_sek'       => $periodSek,
                'period_calls'     => $periodCalls,
            ],
            'monthly' => [
                'labels' => $monthKeys,
                'series' => $monthlySeries,
            ],
            'by_workflow' => array_values($byWorkflow),
            'by_user'     => $isAdmin ? array_values($byUser) : array_values($byUser),
        ];
    }

    /**
     * Aggregerad systemöversikt för SYSTEM_ADMIN (utan privata prompts eller transaktioner).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function getSystemReport(array $params): array
    {
        $monthsCount = isset($params['months']) && is_numeric($params['months'])
            ? max(1, min(24, (int) $params['months']))
            : 6;
        $startTs = strtotime(sprintf('-%d months', $monthsCount - 1), strtotime(date('Y-m-01')));
        $fromDate = date('Y-m-01 00:00:00', $startTs !== false ? $startTs : time());

        $stmt = $this->pdo->prepare(
            'SELECT a.family_id, f.name AS family_name, a.workflow_type, a.cost_usd, a.cost_sek, a.created_at
             FROM ai_usage_logs a
             INNER JOIN families f ON f.id = a.family_id
             WHERE a.created_at >= :from_dt
             ORDER BY a.created_at ASC'
        );
        $stmt->execute([':from_dt' => $fromDate]);
        $rows = $stmt->fetchAll();

        $totalUsd = '0.000000';
        $totalSek = '0.00';
        $byFamily = [];
        $byWorkflow = [];

        foreach ($rows as $r) {
            $fid = (int) $r['family_id'];
            $wf = (string) $r['workflow_type'];
            $usd = DecimalMath::normalize((string) $r['cost_usd'], 6);
            $sek = DecimalMath::normalize((string) $r['cost_sek'], 2);

            $totalUsd = DecimalMath::add($totalUsd, $usd, 6);
            $totalSek = DecimalMath::add($totalSek, $sek, 2);

            if (!isset($byFamily[$fid])) {
                $byFamily[$fid] = [
                    'family_id'   => $fid,
                    'family_name' => (string) $r['family_name'],
                    'calls'       => 0,
                    'cost_usd'    => '0.000000',
                    'cost_sek'    => '0.00',
                ];
            }
            $byFamily[$fid]['calls']++;
            $byFamily[$fid]['cost_usd'] = DecimalMath::add($byFamily[$fid]['cost_usd'], $usd, 6);
            $byFamily[$fid]['cost_sek'] = DecimalMath::add($byFamily[$fid]['cost_sek'], $sek, 2);

            if (!isset($byWorkflow[$wf])) {
                $byWorkflow[$wf] = [
                    'workflow_type' => $wf,
                    'label'         => self::WORKFLOW_LABELS[$wf] ?? $wf,
                    'calls'         => 0,
                    'cost_usd'      => '0.000000',
                    'cost_sek'      => '0.00',
                ];
            }
            $byWorkflow[$wf]['calls']++;
            $byWorkflow[$wf]['cost_usd'] = DecimalMath::add($byWorkflow[$wf]['cost_usd'], $usd, 6);
            $byWorkflow[$wf]['cost_sek'] = DecimalMath::add($byWorkflow[$wf]['cost_sek'], $sek, 2);
        }

        usort($byFamily, static fn (array $a, array $b): int => DecimalMath::compare($b['cost_usd'], $a['cost_usd'], 6));
        usort($byWorkflow, static fn (array $a, array $b): int => DecimalMath::compare($b['cost_usd'], $a['cost_usd'], 6));

        return [
            'scope'           => 'SYSTEM',
            'fx_usd_sek_rate' => (new AiUsageLogger($this->pdo))->resolveUsdToSekRate(),
            'kpis'            => [
                'period_usd'   => $totalUsd,
                'period_sek'   => $totalSek,
                'period_calls' => count($rows),
            ],
            'by_family'   => array_values($byFamily),
            'by_workflow' => array_values($byWorkflow),
        ];
    }
}
