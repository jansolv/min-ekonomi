<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;

/**
 * Hanterar användarens privata alternativa uttagsplaner (scenarier) för `/pension → Uttagsprognos`.
 *
 * Designprincip:
 *   - Strikt isolerad till inloggad användares egna konton (`family_id` + `user_id`).
 *   - Basplanen är alltid användarens ordinarie `pension_account_plans`.
 *   - Grunddata (kapital, avkastning, avgifter, återbetalningsskydd, skattefrihet, inbetalningsregler)
 *     delas med alla scenarier; `pension_scenario_account_overrides` överstyr enbart uttagstidpunkt,
 *     uttagslängd, delningstal, 2025 års paus-/förlängningshändelser och PUBLIC-uttagsschema.
 */
final class PensionScenarioService
{
    public const VALID_SOURCE_TYPES = ['MANUAL', 'AI_OPTIMIZER'];

    private ?PDO $injectedPdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
    }

    /**
     * Hämtar alltid en levande PDO-anslutning (SQLite-test-PDO behålls; MySQL via Database::ensureAlive()).
     */
    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    public function hasTables(): bool
    {
        return CorporateActionEngine::hasTable($this->db(), 'pension_scenarios')
            && CorporateActionEngine::hasTable($this->db(), 'pension_scenario_account_overrides');
    }

    /**
     * Listar inloggad användares egna alternativa uttagsplaner.
     *
     * @return list<array<string, mixed>>
     */
    public function listScenarios(int $familyId, int $userId): array
    {
        if (!$this->hasTables()) {
            return [];
        }

        $stmt = $this->db()->prepare(
            'SELECT s.id, s.family_id, s.user_id, s.name, s.description, s.source_type,
                    s.work_end_month_override, s.ai_rationale_json, s.created_at, s.updated_at,
                    (SELECT COUNT(*) FROM pension_scenario_account_overrides o WHERE o.scenario_id = s.id) AS override_count
             FROM pension_scenarios s
             WHERE s.family_id = :fid AND s.user_id = :uid
             ORDER BY s.created_at DESC, s.id DESC'
        );
        $stmt->execute([':fid' => $familyId, ':uid' => $userId]);
        $rows = $stmt->fetchAll() ?: [];

        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->formatScenarioRow($r);
        }
        return $out;
    }

    /**
     * Hämtar ett enskilt scenario och verifierar strikt att det tillhör familjen och inloggad användare.
     *
     * @return array<string, mixed>
     */
    public function getScenarioForUser(int $familyId, int $userId, int $scenarioId): array
    {
        if ($scenarioId <= 0) {
            throw new InvalidArgumentException('Ogiltigt scenario-ID.');
        }
        if (!$this->hasTables()) {
            throw new RuntimeException('Scenariotabellerna saknas. Kör migreringen 2027_01_02_pension_scenarios_and_optimizer.sql.', 500);
        }

        $stmt = $this->db()->prepare(
            'SELECT id, family_id, user_id, name, description, source_type,
                    work_end_month_override, ai_rationale_json, created_at, updated_at
             FROM pension_scenarios
             WHERE id = :sid
             LIMIT 1'
        );
        $stmt->execute([':sid' => $scenarioId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Den alternativa uttagsplanen hittades inte.', 404);
        }
        if ((int) $row['family_id'] !== $familyId || (int) $row['user_id'] !== $userId) {
            throw new RuntimeException('Åtkomst nekad. Du kan endast hantera dina egna alternativa uttagsplaner.', 403);
        }

        $cntStmt = $this->db()->prepare('SELECT COUNT(*) FROM pension_scenario_account_overrides WHERE scenario_id = :sid');
        $cntStmt->execute([':sid' => $scenarioId]);
        $row['override_count'] = (int) $cntStmt->fetchColumn();

        return $this->formatScenarioRow($row);
    }

    /**
     * Laddar samtliga kontoöverstyrningar för ett scenario nycklat på `account_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadScenarioOverrides(int $scenarioId): array
    {
        if ($scenarioId <= 0 || !$this->hasTables()) {
            return [];
        }

        $stmt = $this->db()->prepare(
            'SELECT account_id, payout_start_month, payout_duration_type, payout_duration_years,
                    custom_divisor, payout_events_json, payout_schedule_json, rationale
             FROM pension_scenario_account_overrides
             WHERE scenario_id = :sid'
        );
        $stmt->execute([':sid' => $scenarioId]);

        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $aid = (int) $r['account_id'];
            $map[$aid] = [
                'account_id'            => $aid,
                'payout_start_month'    => $r['payout_start_month'] !== null && $r['payout_start_month'] !== '' ? (string) $r['payout_start_month'] : null,
                'payout_duration_type'  => $r['payout_duration_type'] !== null && $r['payout_duration_type'] !== '' ? strtoupper((string) $r['payout_duration_type']) : null,
                'payout_duration_years' => $r['payout_duration_years'] !== null ? (int) $r['payout_duration_years'] : null,
                'custom_divisor'        => $r['custom_divisor'] !== null && $r['custom_divisor'] !== '' ? DecimalMath::normalize((string) $r['custom_divisor'], 2) : null,
                'payout_events_json'    => $r['payout_events_json'] !== null && $r['payout_events_json'] !== '' ? (string) $r['payout_events_json'] : null,
                'payout_events'         => PensionPayoutProjectionService::decodePayoutEvents($r['payout_events_json'] ?? null),
                'payout_schedule_json'  => $r['payout_schedule_json'] !== null && $r['payout_schedule_json'] !== '' ? (string) $r['payout_schedule_json'] : null,
                'payout_schedule'       => PensionPayoutProjectionService::decodePayoutSchedule($r['payout_schedule_json'] ?? null),
                'rationale'             => $r['rationale'] !== null && $r['rationale'] !== '' ? (string) $r['rationale'] : null,
            ];
        }
        return $map;
    }

    /**
     * Skapar eller klonar en alternativ uttagsplan (från Basplan, annat eget scenario eller explicita AI-overrides).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createOrCloneScenario(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $this->assertTablesReady();

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Ange ett namn för den alternativa uttagsplanen.');
        }
        $name = mb_substr($name, 0, 120, 'UTF-8');

        $description = isset($input['description']) ? trim((string) $input['description']) : '';
        $descriptionVal = $description !== '' ? $description : null;

        $sourceType = strtoupper(trim((string) ($input['source_type'] ?? 'MANUAL')));
        if (!in_array($sourceType, self::VALID_SOURCE_TYPES, true)) {
            $sourceType = 'MANUAL';
        }

        $workEndOverride = $this->parseOptionalYearMonth($input['work_end_month_override'] ?? null, 'Sista arbetsmånad (scenario)');

        $aiRationaleJson = null;
        if (array_key_exists('ai_rationale', $input) && $input['ai_rationale'] !== null) {
            if (is_array($input['ai_rationale'])) {
                $aiRationaleJson = json_encode($input['ai_rationale'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
            } elseif (is_string($input['ai_rationale']) && trim($input['ai_rationale']) !== '') {
                $aiRationaleJson = trim($input['ai_rationale']);
            }
        }

        $rawExplicitOverrides = array_key_exists('account_overrides', $input) && is_array($input['account_overrides'])
            ? $input['account_overrides']
            : (array_key_exists('overrides', $input) && is_array($input['overrides']) ? $input['overrides'] : null);
        $hasExplicitOverrides = ($rawExplicitOverrides !== null);
        $sourceScenarioIdRaw = $input['source_scenario_id'] ?? null;
        $sourceScenarioId = ($sourceScenarioIdRaw !== null && $sourceScenarioIdRaw !== '' && strtoupper((string) $sourceScenarioIdRaw) !== 'BASE')
            ? (int) $sourceScenarioIdRaw
            : null;

        // Förbered käll-overrides (efter ägarkontroll)
        $overridesToWrite = [];
        $ownAccountIds = $this->loadOwnPensionAccountIds($familyId, $ctx->userId);
        $ownSet = array_flip($ownAccountIds);

        if ($hasExplicitOverrides) {
            foreach ($rawExplicitOverrides as $ovr) {
                if (!is_array($ovr)) {
                    continue;
                }
                $aid = (int) ($ovr['account_id'] ?? 0);
                if ($aid <= 0 || !isset($ownSet[$aid])) {
                    continue;
                }
                $overridesToWrite[$aid] = $ovr;
            }
        } elseif ($sourceScenarioId !== null && $sourceScenarioId > 0) {
            $this->getScenarioForUser($familyId, $ctx->userId, $sourceScenarioId);
            $srcOverrides = $this->loadScenarioOverrides($sourceScenarioId);
            // Säkerställ att även eventuella nya egna konton från basplanen följer med om de saknar override
            $basePlans = $this->loadOwnBasePlansMap($familyId, $ctx->userId);
            foreach ($ownAccountIds as $aid) {
                if (isset($srcOverrides[$aid])) {
                    $overridesToWrite[$aid] = $srcOverrides[$aid];
                } elseif (isset($basePlans[$aid])) {
                    $overridesToWrite[$aid] = $basePlans[$aid];
                }
            }
        } else {
            // Klona uttagsinställningarna från Basplanen (pension_account_plans)
            $overridesToWrite = $this->loadOwnBasePlansMap($familyId, $ctx->userId);
        }

        $pdo = $this->db();
        $inTx = $pdo->inTransaction();
        if (!$inTx) {
            $pdo->beginTransaction();
        }
        try {
            $ins = $pdo->prepare(
                'INSERT INTO pension_scenarios (
                    family_id, user_id, name, description, source_type,
                    work_end_month_override, ai_rationale_json
                 ) VALUES (
                    :fid, :uid, :name, :descr, :stype,
                    :wend, :airat
                 )'
            );
            $ins->execute([
                ':fid'   => $familyId,
                ':uid'   => $ctx->userId,
                ':name'  => $name,
                ':descr' => $descriptionVal,
                ':stype' => $sourceType,
                ':wend'  => $workEndOverride,
                ':airat' => $aiRationaleJson,
            ]);
            $newScenarioId = (int) $pdo->lastInsertId();

            foreach ($overridesToWrite as $aid => $ovr) {
                $this->upsertAccountOverride($newScenarioId, (int) $aid, $ovr, $pdo);
            }

            if (!$inTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if (!$inTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->safeAuditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_SCENARIO_CREATED', (string) $newScenarioId, [
            'name'        => $name,
            'source_type' => $sourceType,
            'overrides'   => count($overridesToWrite),
        ]);

        $created = $this->getScenarioForUser($familyId, $ctx->userId, $newScenarioId);
        $created['saved_overrides_count'] = count($overridesToWrite);
        return $created;
    }

    /**
     * Uppdaterar namn, beskrivning och ev. sista arbetsmånad för ett eget scenario.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function renameScenario(TenantContext $ctx, int $scenarioId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->getScenarioForUser($familyId, $ctx->userId, $scenarioId);

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        if ($name === '') {
            throw new InvalidArgumentException('Namn på den alternativa uttagsplanen kan inte vara tomt.');
        }
        $name = mb_substr($name, 0, 120, 'UTF-8');

        $description = array_key_exists('description', $input)
            ? (trim((string) ($input['description'] ?? '')) ?: null)
            : $existing['description'];

        $workEndOverride = array_key_exists('work_end_month_override', $input)
            ? $this->parseOptionalYearMonth($input['work_end_month_override'], 'Sista arbetsmånad (scenario)')
            : $existing['work_end_month_override'];

        $this->db()->prepare(
            'UPDATE pension_scenarios
             SET name = :name,
                 description = :descr,
                 work_end_month_override = :wend
             WHERE id = :sid AND family_id = :fid AND user_id = :uid'
        )->execute([
            ':name'  => $name,
            ':descr' => $description,
            ':wend'  => $workEndOverride,
            ':sid'   => $scenarioId,
            ':fid'   => $familyId,
            ':uid'   => $ctx->userId,
        ]);

        $this->safeAuditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_SCENARIO_UPDATED', (string) $scenarioId, [
            'name' => $name,
        ]);

        return $this->getScenarioForUser($familyId, $ctx->userId, $scenarioId);
    }

    /**
     * Raderar ett eget scenario (Basplanen kan aldrig raderas).
     *
     * @return array{deleted_id: int}
     */
    public function deleteScenario(TenantContext $ctx, int $scenarioId): array
    {
        $familyId = $ctx->requireFamilyId();
        $this->getScenarioForUser($familyId, $ctx->userId, $scenarioId);

        $this->db()->prepare('DELETE FROM pension_scenario_account_overrides WHERE scenario_id = :sid')
            ->execute([':sid' => $scenarioId]);
        $this->db()->prepare('DELETE FROM pension_scenarios WHERE id = :sid AND family_id = :fid AND user_id = :uid')
            ->execute([':sid' => $scenarioId, ':fid' => $familyId, ':uid' => $ctx->userId]);

        $this->safeAuditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_SCENARIO_DELETED', (string) $scenarioId, []);

        return ['deleted_id' => $scenarioId];
    }

    /**
     * Kopierar ett scenarios uttagsinställningar till användarens ordinarie `pension_account_plans` (Basplan).
     * Rör aldrig kontots grunddata (avkastning, avgifter, återbetalningsskydd, skattefrihet, inbetalningsregler).
     *
     * @return array{scenario_id: int, updated_accounts: int}
     */
    public function promoteToBase(TenantContext $ctx, int $scenarioId): array
    {
        $familyId = $ctx->requireFamilyId();
        $scenario = $this->getScenarioForUser($familyId, $ctx->userId, $scenarioId);
        $overrides = $this->loadScenarioOverrides($scenarioId);
        $ownIds = $this->loadOwnPensionAccountIds($familyId, $ctx->userId);
        $ownSet = array_flip($ownIds);

        $pdo = $this->db();
        $hasEventsCol = CorporateActionEngine::hasColumn($pdo, 'pension_account_plans', 'payout_events_json');
        $hasScheduleCol = CorporateActionEngine::hasColumn($pdo, 'pension_account_plans', 'payout_schedule_json');

        $updatedCount = 0;
        $inTx = $pdo->inTransaction();
        if (!$inTx) {
            $pdo->beginTransaction();
        }
        try {
            foreach ($overrides as $aid => $ovr) {
                if (!isset($ownSet[$aid])) {
                    continue;
                }
                $chk = $pdo->prepare('SELECT account_id FROM pension_account_plans WHERE account_id = :aid AND family_id = :fid LIMIT 1');
                $chk->execute([':aid' => $aid, ':fid' => $familyId]);
                $exists = $chk->fetchColumn() !== false;

                $durType = $ovr['payout_duration_type'] === 'FIXED_YEARS' ? 'FIXED_YEARS' : 'LIFETIME';
                $durYears = $durType === 'FIXED_YEARS' ? $ovr['payout_duration_years'] : null;

                if ($exists) {
                    $params = [
                        ':start_m'  => $ovr['payout_start_month'],
                        ':dur_type' => $durType,
                        ':dur_yrs'  => $durYears,
                        ':div_ov'   => $ovr['custom_divisor'],
                        ':aid'      => $aid,
                        ':fid'      => $familyId,
                    ];
                    $extraSql = '';
                    if ($hasScheduleCol) {
                        $extraSql .= ', payout_schedule_json = :p_sched';
                        $params[':p_sched'] = $ovr['payout_schedule_json'];
                    }
                    if ($hasEventsCol) {
                        $extraSql .= ', payout_events_json = :p_events';
                        $params[':p_events'] = $ovr['payout_events_json'];
                    }
                    $pdo->prepare(
                        "UPDATE pension_account_plans
                         SET payout_start_month = :start_m,
                             payout_duration_type = :dur_type,
                             payout_duration_years = :dur_yrs,
                             divisor_override = :div_ov{$extraSql}
                         WHERE account_id = :aid AND family_id = :fid"
                    )->execute($params);
                } else {
                    $params = [
                        ':aid'      => $aid,
                        ':fid'      => $familyId,
                        ':start_m'  => $ovr['payout_start_month'],
                        ':dur_type' => $durType,
                        ':dur_yrs'  => $durYears,
                        ':div_ov'   => $ovr['custom_divisor'],
                    ];
                    $colSql = '';
                    $valSql = '';
                    if ($hasScheduleCol) {
                        $colSql .= ', payout_schedule_json';
                        $valSql .= ', :p_sched';
                        $params[':p_sched'] = $ovr['payout_schedule_json'];
                    }
                    if ($hasEventsCol) {
                        $colSql .= ', payout_events_json';
                        $valSql .= ', :p_events';
                        $params[':p_events'] = $ovr['payout_events_json'];
                    }
                    $pdo->prepare(
                        "INSERT INTO pension_account_plans (
                            account_id, family_id, pension_category, pension_subtype,
                            expected_annual_return_pct, payout_start_month,
                            payout_duration_type, payout_duration_years, divisor_override{$colSql}
                         ) VALUES (
                            :aid, :fid, 'OCCUPATIONAL', 'FUND',
                            2.10, :start_m,
                            :dur_type, :dur_yrs, :div_ov{$valSql}
                         )"
                    )->execute($params);
                }
                $updatedCount++;
            }

            if ($scenario['work_end_month_override'] !== null && CorporateActionEngine::hasTable($pdo, 'pension_user_profiles')) {
                $pChk = $pdo->prepare('SELECT id FROM pension_user_profiles WHERE family_id = :fid AND user_id = :uid LIMIT 1');
                $pChk->execute([':fid' => $familyId, ':uid' => $ctx->userId]);
                $profId = $pChk->fetchColumn();
                if ($profId !== false) {
                    $pdo->prepare(
                        'UPDATE pension_user_profiles SET work_end_month = :wend WHERE id = :pid AND family_id = :fid AND user_id = :uid'
                    )->execute([
                        ':wend' => $scenario['work_end_month_override'],
                        ':pid'  => (int) $profId,
                        ':fid'  => $familyId,
                        ':uid'  => $ctx->userId,
                    ]);
                }
            }

            if (!$inTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if (!$inTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->safeAuditLog($familyId, $ctx->userId, $ctx->actorRole(), 'PENSION_SCENARIO_PROMOTED_TO_BASE', (string) $scenarioId, [
            'updated_accounts' => $updatedCount,
        ]);

        return [
            'scenario_id'      => $scenarioId,
            'updated_accounts' => $updatedCount,
        ];
    }

    /**
     * Atomär upsert av en kontoöverstyrning i `pension_scenario_account_overrides`.
     *
     * @param array<string, mixed> $override
     */
    public function upsertAccountOverride(int $scenarioId, int $accountId, array $override, ?PDO $conn = null): void
    {
        $pdo = $conn ?? $this->db();
        $startMonth = $this->parseOptionalYearMonth($override['payout_start_month'] ?? null, 'Uttagsstart');
        $durType = null;
        if (isset($override['payout_duration_type']) && trim((string) $override['payout_duration_type']) !== '') {
            $dt = strtoupper(trim((string) $override['payout_duration_type']));
            $durType = $dt === 'FIXED_YEARS' ? 'FIXED_YEARS' : 'LIFETIME';
        }
        $durYears = ($durType === 'FIXED_YEARS' && isset($override['payout_duration_years']) && is_numeric($override['payout_duration_years']) && (int) $override['payout_duration_years'] > 0)
            ? min(60, max(1, (int) $override['payout_duration_years']))
            : null;

        $customDiv = null;
        $rawDiv = $override['custom_divisor'] ?? ($override['divisor_override'] ?? null);
        if ($rawDiv !== null && trim((string) $rawDiv) !== '') {
            $customDiv = DecimalMath::normalize((string) $rawDiv, 2);
        }

        $eventsJson = null;
        if (array_key_exists('payout_events_json', $override)) {
            $eventsJson = ($override['payout_events_json'] !== null && trim((string) $override['payout_events_json']) !== '')
                ? (string) $override['payout_events_json']
                : null;
        } elseif (array_key_exists('payout_events', $override) && is_array($override['payout_events']) && $override['payout_events'] !== []) {
            $eventsJson = json_encode($override['payout_events'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }

        $scheduleJson = null;
        if (array_key_exists('payout_schedule_json', $override)) {
            $scheduleJson = ($override['payout_schedule_json'] !== null && trim((string) $override['payout_schedule_json']) !== '')
                ? (string) $override['payout_schedule_json']
                : null;
        } elseif (array_key_exists('payout_schedule', $override) && is_array($override['payout_schedule']) && $override['payout_schedule'] !== []) {
            $scheduleJson = json_encode($override['payout_schedule'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }

        $rationale = null;
        if (isset($override['rationale']) && trim((string) $override['rationale']) !== '') {
            $rationale = mb_substr(trim((string) $override['rationale']), 0, 500, 'UTF-8');
        }

        $driver = '';
        try {
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (\Throwable) {
            $driver = '';
        }

        if ($driver === 'mysql') {
            $pdo->prepare(
                'INSERT INTO pension_scenario_account_overrides (
                    scenario_id, account_id, payout_start_month, payout_duration_type,
                    payout_duration_years, custom_divisor, payout_events_json,
                    payout_schedule_json, rationale
                 ) VALUES (
                    :sid, :aid, :start_m, :dur_type,
                    :dur_yrs, :c_div, :p_events,
                    :p_sched, :rat
                 ) ON DUPLICATE KEY UPDATE
                    payout_start_month = :u_start_m,
                    payout_duration_type = :u_dur_type,
                    payout_duration_years = :u_dur_yrs,
                    custom_divisor = :u_c_div,
                    payout_events_json = :u_p_events,
                    payout_schedule_json = :u_p_sched,
                    rationale = :u_rat'
            )->execute([
                ':sid'        => $scenarioId,
                ':aid'        => $accountId,
                ':start_m'    => $startMonth,
                ':dur_type'   => $durType,
                ':dur_yrs'    => $durYears,
                ':c_div'      => $customDiv,
                ':p_events'   => $eventsJson,
                ':p_sched'    => $scheduleJson,
                ':rat'        => $rationale,
                ':u_start_m'  => $startMonth,
                ':u_dur_type' => $durType,
                ':u_dur_yrs'  => $durYears,
                ':u_c_div'    => $customDiv,
                ':u_p_events' => $eventsJson,
                ':u_p_sched'  => $scheduleJson,
                ':u_rat'      => $rationale,
            ]);
            return;
        }

        $chk = $pdo->prepare(
            'SELECT id FROM pension_scenario_account_overrides WHERE scenario_id = :sid AND account_id = :aid LIMIT 1'
        );
        $chk->execute([':sid' => $scenarioId, ':aid' => $accountId]);
        $existingId = $chk->fetchColumn();

        if ($existingId !== false) {
            $pdo->prepare(
                'UPDATE pension_scenario_account_overrides
                 SET payout_start_month = :start_m,
                     payout_duration_type = :dur_type,
                     payout_duration_years = :dur_yrs,
                     custom_divisor = :c_div,
                     payout_events_json = :p_events,
                     payout_schedule_json = :p_sched,
                     rationale = :rat
                 WHERE id = :oid AND scenario_id = :sid AND account_id = :aid'
            )->execute([
                ':start_m'  => $startMonth,
                ':dur_type' => $durType,
                ':dur_yrs'  => $durYears,
                ':c_div'    => $customDiv,
                ':p_events' => $eventsJson,
                ':p_sched'  => $scheduleJson,
                ':rat'      => $rationale,
                ':oid'      => (int) $existingId,
                ':sid'      => $scenarioId,
                ':aid'      => $accountId,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO pension_scenario_account_overrides (
                    scenario_id, account_id, payout_start_month, payout_duration_type,
                    payout_duration_years, custom_divisor, payout_events_json,
                    payout_schedule_json, rationale
                 ) VALUES (
                    :sid, :aid, :start_m, :dur_type,
                    :dur_yrs, :c_div, :p_events,
                    :p_sched, :rat
                 )'
            )->execute([
                ':sid'      => $scenarioId,
                ':aid'      => $accountId,
                ':start_m'  => $startMonth,
                ':dur_type' => $durType,
                ':dur_yrs'  => $durYears,
                ':c_div'    => $customDiv,
                ':p_events' => $eventsJson,
                ':p_sched'  => $scheduleJson,
                ':rat'      => $rationale,
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function loadOwnPensionAccountIds(int $familyId, int $userId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT id FROM accounts
             WHERE family_id = :fid AND account_category = 'PENSION' AND owner_user_id = :uid AND is_active = 1"
        );
        $stmt->execute([':fid' => $familyId, ':uid' => $userId]);
        return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadOwnBasePlansMap(int $familyId, int $userId): array
    {
        $ownIds = $this->loadOwnPensionAccountIds($familyId, $userId);
        if ($ownIds === [] || !CorporateActionEngine::hasTable($this->db(), 'pension_account_plans')) {
            return [];
        }
        $hasScheduleCol = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'payout_schedule_json');
        $hasEventsCol = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'payout_events_json');
        $extra = ($hasScheduleCol ? ', payout_schedule_json' : '') . ($hasEventsCol ? ', payout_events_json' : '');
        $ph = implode(',', array_fill(0, count($ownIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT account_id, payout_start_month, payout_duration_type, payout_duration_years, divisor_override{$extra}
             FROM pension_account_plans
             WHERE family_id = ? AND account_id IN ({$ph})"
        );
        $stmt->execute(array_merge([$familyId], $ownIds));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $aid = (int) $r['account_id'];
            $out[$aid] = [
                'payout_start_month'    => $r['payout_start_month'] ?? null,
                'payout_duration_type'  => $r['payout_duration_type'] ?? 'LIFETIME',
                'payout_duration_years' => $r['payout_duration_years'] ?? null,
                'custom_divisor'        => $r['divisor_override'] ?? null,
                'payout_schedule_json'  => $hasScheduleCol ? ($r['payout_schedule_json'] ?? null) : null,
                'payout_events_json'    => $hasEventsCol ? ($r['payout_events_json'] ?? null) : null,
                'rationale'             => null,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatScenarioRow(array $row): array
    {
        $aiRationale = null;
        if (!empty($row['ai_rationale_json'])) {
            $decoded = json_decode((string) $row['ai_rationale_json'], true);
            if (is_array($decoded)) {
                $aiRationale = $decoded;
            }
        }
        return [
            'id'                      => (int) $row['id'],
            'name'                    => (string) $row['name'],
            'description'             => $row['description'] !== null ? (string) $row['description'] : null,
            'source_type'             => strtoupper((string) ($row['source_type'] ?? 'MANUAL')),
            'work_end_month_override' => $row['work_end_month_override'] !== null && $row['work_end_month_override'] !== '' ? (string) $row['work_end_month_override'] : null,
            'ai_rationale'            => $aiRationale,
            'override_count'          => (int) ($row['override_count'] ?? 0),
            'created_at'              => (string) ($row['created_at'] ?? ''),
            'updated_at'              => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function assertTablesReady(): void
    {
        if (!$this->hasTables()) {
            throw new RuntimeException(
                'Tabellerna pension_scenarios / pension_scenario_account_overrides saknas. Kör migreringen 2027_01_02_pension_scenarios_and_optimizer.sql.',
                500
            );
        }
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
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $str) !== 1) {
            throw new InvalidArgumentException("{$label} måste ha formatet YYYY-MM.");
        }
        return $str;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function safeAuditLog(int $familyId, int $userId, string $role, string $action, string $entityId, array $meta): void
    {
        if (!CorporateActionEngine::hasTable($this->db(), 'audit_logs')) {
            return;
        }
        try {
            Auth::auditLog($familyId, $userId, $role, $action, 'pension_scenario', $entityId, $meta);
        } catch (\Throwable) {
        }
    }
}
