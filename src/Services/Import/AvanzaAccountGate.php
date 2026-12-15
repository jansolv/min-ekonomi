<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Avanza Pre-Import Account Gate (FR-4.3):
 * - Skannar unika kontonummer i uppladdade Avanza-filer i minnet innan några rader skrivs till DB.
 * - Klassificerar varje konto som:
 *     1. Registrerat familjekonto (accounts) -> godkänt för import
 *     2. Permanent ignorerat konto (ignored_external_accounts, t.ex. privat pension) -> hoppas över helt i minnet
 *     3. Okänt konto -> pausar i staging så FAMILY_ADMIN kan välja Lägg till eller Ignorera permanent.
 */
final class AvanzaAccountGate
{
    private PDO $pdo;
    private CryptoService $crypto;

    public function __construct(?PDO $pdo = null, ?CryptoService $crypto = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->crypto = $crypto ?? new CryptoService();
    }

    /**
     * Detekterar automatiskt om filen är AVANZA_TRANSACTIONS eller AVANZA_POSITIONS.
     */
    public function detectAvanzaSourceType(string $filePath, string $originalFilename): string
    {
        $parsed = BankRowNormalizer::parseCsvFile($filePath);
        $rows = $parsed['rows'] ?? [];
        $limit = min(10, count($rows));

        for ($i = 0; $i < $limit; $i++) {
            $joined = mb_strtolower(implode(' | ', $rows[$i]), 'UTF-8');
            if (str_contains($joined, 'typ av transaktion') || str_contains($joined, 'courtage') || str_contains($joined, 'värdepapper/beskrivning')) {
                return 'AVANZA_TRANSACTIONS';
            }
            if (str_contains($joined, 'gav') || str_contains($joined, 'marknadsvärde') || str_contains($joined, 'senaste kurs')) {
                return 'AVANZA_POSITIONS';
            }
        }

        $lowerName = mb_strtolower($originalFilename, 'UTF-8');
        if (str_contains($lowerName, 'position') || str_contains($lowerName, 'innehav')) {
            return 'AVANZA_POSITIONS';
        }

        return 'AVANZA_TRANSACTIONS';
    }

    /**
     * Skannar en Avanza CSV-fil i minnet och klassificerar varje unikt kontonummer via Blind Index.
     *
     * @return array{
     *   headers: list<string>,
     *   header_row_idx: int,
     *   account_col_idx: int,
     *   data_rows: array<int, list<string>>,
     *   known_accounts: array<string, array<string, mixed>>,
     *   ignored_accounts: array<string, array<string, mixed>>,
     *   unknown_accounts: list<array<string, mixed>>,
     *   total_data_rows: int,
     *   ignored_rows_count: int
     * }
     */
    public function scanCsvFile(int $familyId, string $filePath, string $sourceType = 'AVANZA_TRANSACTIONS'): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Avanza-filen kunde inte läsas.');
        }

        $parsed = BankRowNormalizer::parseCsvFile($filePath);
        $rows = $parsed['rows'];
        if ($rows === []) {
            throw new RuntimeException('Avanza-filen innehåller inga rader.');
        }

        $headerInfo = $this->locateHeaderAndAccountColumn($familyId, $rows, $sourceType);
        $headerIdx = $headerInfo['header_idx'];
        $accountColIdx = $headerInfo['account_col_idx'];
        $headers = $rows[$headerIdx];

        $knownStmt = $this->pdo->prepare(
            'SELECT id, display_name, account_number_masked, account_category
             FROM accounts
             WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1
             LIMIT 1'
        );
        $ignoredStmt = $this->pdo->prepare(
            'SELECT id, label_masked, reason
             FROM ignored_external_accounts
             WHERE family_id = :fid AND account_number_bidx = :bidx
             LIMIT 1'
        );

        $knownAccounts = [];
        $ignoredAccounts = [];
        $unknownAccounts = [];
        $dataRows = [];
        $totalDataRows = 0;
        $ignoredRowsCount = 0;

        $rowCount = count($rows);
        for ($i = $headerIdx + 1; $i < $rowCount; $i++) {
            $row = $rows[$i];
            $rawAcct = trim((string) ($row[$accountColIdx] ?? ''));
            if ($rawAcct === '') {
                continue;
            }

            $totalDataRows++;
            $dataRows[$i + 1] = $row;

            $bidx = $this->crypto->computeBlindIndex($familyId, 'Avanza', $rawAcct);

            if (isset($knownAccounts[$bidx])) {
                $knownAccounts[$bidx]['row_count']++;
                continue;
            }
            if (isset($ignoredAccounts[$bidx])) {
                $ignoredAccounts[$bidx]['row_count']++;
                $ignoredRowsCount++;
                continue;
            }
            if (isset($unknownAccounts[$bidx])) {
                $unknownAccounts[$bidx]['row_count']++;
                continue;
            }

            $knownStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
            $knownRow = $knownStmt->fetch();
            if (is_array($knownRow)) {
                $knownAccounts[$bidx] = [
                    'account_id'            => (int) $knownRow['id'],
                    'display_name'          => (string) $knownRow['display_name'],
                    'account_number_masked' => (string) ($knownRow['account_number_masked'] ?? ''),
                    'account_category'      => (string) $knownRow['account_category'],
                    'account_number_bidx'   => $bidx,
                    'row_count'             => 1,
                ];
                continue;
            }

            $ignoredStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
            $ignoredRow = $ignoredStmt->fetch();
            if (is_array($ignoredRow)) {
                $ignoredAccounts[$bidx] = [
                    'id'                  => (int) $ignoredRow['id'],
                    'label_masked'        => (string) $ignoredRow['label_masked'],
                    'reason'              => $ignoredRow['reason'] !== null ? (string) $ignoredRow['reason'] : null,
                    'account_number_bidx' => $bidx,
                    'row_count'           => 1,
                ];
                $ignoredRowsCount++;
                continue;
            }

            $unknownAccounts[$bidx] = [
                'account_number_bidx' => $bidx,
                'label_masked'        => $this->crypto->maskAccountNumber($rawAcct, 4),
                'row_count'           => 1,
                'raw_account_number'  => $rawAcct,
            ];
        }

        if ($totalDataRows === 0) {
            throw new RuntimeException('Inga giltiga datarader med kontonummer hittades i Avanza-filen.');
        }

        return [
            'headers'            => $headers,
            'header_row_idx'     => $headerIdx,
            'account_col_idx'    => $accountColIdx,
            'data_rows'          => $dataRows,
            'known_accounts'     => $knownAccounts,
            'ignored_accounts'   => $ignoredAccounts,
            'unknown_accounts'   => array_values($unknownAccounts),
            'total_data_rows'    => $totalDataRows,
            'ignored_rows_count' => $ignoredRowsCount,
        ];
    }

    /**
     * Tar bort råa kontonummer innan okända konton skickas till klient eller sparas i JSON.
     *
     * @param list<array<string, mixed>> $unknownAccounts
     * @return list<array<string, mixed>>
     */
    public function stripRawNumbers(array $unknownAccounts): array
    {
        return array_values(array_map(static fn (array $u): array => [
            'account_number_bidx' => (string) $u['account_number_bidx'],
            'label_masked'        => (string) $u['label_masked'],
            'row_count'           => (int) $u['row_count'],
        ], $unknownAccounts));
    }

    /**
     * Skapar en pausad staging-batch i databasen när okända konton kräver beslut av FAMILY_ADMIN.
     *
     * @param array<string, mixed> $scanResult
     * @param array<string, mixed> $extraMeta
     * @return array<string, mixed>
     */
    public function createStagedBatch(
        TenantContext $ctx,
        string $stagingFilePath,
        string $originalFilename,
        string $sourceType,
        array $scanResult,
        array $extraMeta = []
    ): array {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($stagingFilePath) ? (hash_file('sha256', $stagingFilePath) ?: null) : null;
        $unknownPublic = $this->stripRawNumbers($scanResult['unknown_accounts'] ?? []);

        $summary = array_merge($extraMeta, [
            'gate_status'          => 'AWAITING_ACCOUNT_GATE',
            'staging_file'         => basename($stagingFilePath),
            'unknown_accounts'     => $unknownPublic,
            'known_accounts_count' => count($scanResult['known_accounts'] ?? []),
            'ignored_rows_count'   => (int) ($scanResult['ignored_rows_count'] ?? 0),
        ]);

        $stmt = $this->pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, source_type, original_filename, file_hash_sha256,
                status, total_rows, skipped_ignored_accounts, summary_json, uploaded_by_user_id
             ) VALUES (
                :fid, NULL, :stype, :fname, :hash,
                'STAGING', :total, :ignored, :summary, :uid
             )"
        );
        $stmt->execute([
            ':fid'     => $familyId,
            ':stype'   => $sourceType,
            ':fname'   => $safeFilename,
            ':hash'    => $fileHash,
            ':total'   => (int) ($scanResult['total_data_rows'] ?? 0),
            ':ignored' => (int) ($scanResult['ignored_rows_count'] ?? 0),
            ':summary' => PiiScrubber::scrubToJson($summary),
            ':uid'     => $ctx->userId,
        ]);

        $batchId = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'AVANZA_ACCOUNT_GATE_PAUSED',
            'import_batch',
            (string) $batchId,
            ['unknown_count' => count($unknownPublic), 'source_type' => $sourceType]
        );

        return [
            'status'               => 'AWAITING_ACCOUNT_GATE',
            'batch_id'             => $batchId,
            'source_type'          => $sourceType,
            'filename'             => $safeFilename,
            'unknown_accounts'     => $unknownPublic,
            'known_accounts_count' => count($scanResult['known_accounts'] ?? []),
            'ignored_rows_count'   => (int) ($scanResult['ignored_rows_count'] ?? 0),
            'total_rows'           => (int) ($scanResult['total_data_rows'] ?? 0),
        ];
    }

    /**
     * Verkställer FAMILY_ADMINs beslut för okända konton (Lägg till som familjekonto eller Ignorera permanent).
     *
     * @param array<int|string, array<string, mixed>> $decisions
     * @return array<string, mixed>
     */
    public function resolveGateDecisions(TenantContext $ctx, int $batchId, array $decisions): array
    {
        $familyId = $ctx->requireFamilyId();

        $stmt = $this->pdo->prepare(
            "SELECT * FROM import_batches
             WHERE id = :id AND family_id = :fid AND status IN ('STAGING', 'AWAITING_ACCOUNT_GATE')
             LIMIT 1"
        );
        $stmt->execute([':id' => $batchId, ':fid' => $familyId]);
        $batch = $stmt->fetch();
        if (!is_array($batch)) {
            throw new RuntimeException('Den pausade Avanza-importen hittades inte eller har redan slutförts.');
        }

        $summary = is_string($batch['summary_json']) ? json_decode($batch['summary_json'], true) : [];
        if (!is_array($summary) || empty($summary['staging_file'])) {
            throw new RuntimeException('Staging-filen för denna Avanza-import saknas.');
        }

        $stagingPath = $this->resolveStagingPath((string) $summary['staging_file']);
        if (!is_file($stagingPath)) {
            throw new RuntimeException('Den tillfälliga staging-filen finns inte kvar. Ladda upp filen på nytt.');
        }

        // Skanna staging-filen i minnet för att få råa kontonummer (aldrig lagrade i DB innan kryptering)
        $scan = $this->scanCsvFile($familyId, $stagingPath, (string) $batch['source_type']);
        $unknownByBidx = [];
        foreach ($scan['unknown_accounts'] as $u) {
            $unknownByBidx[(string) $u['account_number_bidx']] = $u;
        }

        // Normalisera beslut till [bidx => decision]
        $decisionByBidx = [];
        foreach ($decisions as $k => $d) {
            if (!is_array($d)) {
                continue;
            }
            $bidx = trim((string) ($d['account_number_bidx'] ?? (is_string($k) ? $k : '')));
            if ($bidx !== '') {
                $decisionByBidx[$bidx] = $d;
            }
        }

        foreach ($unknownByBidx as $bidx => $u) {
            if (!isset($decisionByBidx[$bidx])) {
                throw new InvalidArgumentException(sprintf(
                    'Beslut saknas för okänt konto (%s).',
                    (string) $u['label_masked']
                ));
            }
            $action = strtoupper(trim((string) ($decisionByBidx[$bidx]['action'] ?? '')));
            if (!in_array($action, ['ADD_FAMILY_ACCOUNT', 'IGNORE_PERMANENT'], true)) {
                throw new InvalidArgumentException('Ogiltigt beslut för Avanza-konto (ange ADD_FAMILY_ACCOUNT eller IGNORE_PERMANENT).');
            }
            if ($action === 'ADD_FAMILY_ACCOUNT') {
                $name = trim((string) ($decisionByBidx[$bidx]['display_name'] ?? ''));
                if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
                    throw new InvalidArgumentException(sprintf(
                        'Ange ett visningsnamn (2–120 tecken) för konto %s.',
                        (string) $u['label_masked']
                    ));
                }
            }
        }

        $addedAccounts = [];
        $ignoredAccounts = [];

        Database::transaction(function (PDO $db) use (
            $familyId,
            $ctx,
            $unknownByBidx,
            $decisionByBidx,
            &$addedAccounts,
            &$ignoredAccounts
        ): void {
            $insertAcc = $db->prepare(
                "INSERT INTO accounts (
                    family_id, account_category, institution, display_name,
                    account_number_enc, account_number_bidx, account_number_masked,
                    currency, opening_balance_sek, include_in_net_worth, is_active
                 ) VALUES (
                    :fid, 'INVESTMENT', 'Avanza', :name,
                    :enc, :bidx, :masked,
                    'SEK', '0.00', 1, 1
                 )"
            );
            $findIgnored = $db->prepare(
                'SELECT id FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
            );
            $insertIgnored = $db->prepare(
                "INSERT INTO ignored_external_accounts (
                    family_id, institution, account_number_bidx, label_masked, reason, created_by_user_id
                 ) VALUES (
                    :fid, 'Avanza', :bidx, :masked, :reason, :uid
                 )"
            );
            $updateIgnored = $db->prepare(
                'UPDATE ignored_external_accounts SET label_masked = :masked, reason = :reason WHERE id = :id AND family_id = :fid'
            );

            foreach ($unknownByBidx as $bidx => $u) {
                $dec = $decisionByBidx[$bidx];
                $action = strtoupper(trim((string) $dec['action']));
                $masked = (string) $u['label_masked'];
                $rawAcct = (string) $u['raw_account_number'];

                if ($action === 'ADD_FAMILY_ACCOUNT') {
                    $displayName = trim((string) $dec['display_name']);
                    $enc = $this->crypto->encryptAccountNumber($familyId, $rawAcct);

                    $insertAcc->execute([
                        ':fid'    => $familyId,
                        ':name'   => $displayName,
                        ':enc'    => $enc,
                        ':bidx'   => $bidx,
                        ':masked' => $masked,
                    ]);
                    $accId = (int) $db->lastInsertId();

                    Auth::auditLog(
                        $familyId,
                        $ctx->userId,
                        $ctx->actorRole(),
                        'ACCOUNT_CREATED_VIA_AVANZA_GATE',
                        'account',
                        (string) $accId,
                        ['display_name' => $displayName, 'masked' => $masked]
                    );

                    $addedAccounts[] = [
                        'id'                    => $accId,
                        'display_name'          => $displayName,
                        'account_number_masked' => $masked,
                        'account_number_bidx'   => $bidx,
                    ];
                } else {
                    $reason = trim((string) ($dec['reason'] ?? 'Privat pensionskonto (ignorerat via Avanza Gate)'));
                    if ($reason === '') {
                        $reason = 'Privat pensionskonto (ignorerat via Avanza Gate)';
                    }
                    $reason = mb_substr($reason, 0, 160);

                    $findIgnored->execute([':fid' => $familyId, ':bidx' => $bidx]);
                    $existingIgn = $findIgnored->fetch();
                    if (is_array($existingIgn)) {
                        $updateIgnored->execute([
                            ':masked' => $masked,
                            ':reason' => $reason,
                            ':id'     => (int) $existingIgn['id'],
                            ':fid'    => $familyId,
                        ]);
                        $ignId = (int) $existingIgn['id'];
                    } else {
                        $insertIgnored->execute([
                            ':fid'    => $familyId,
                            ':bidx'   => $bidx,
                            ':masked' => $masked,
                            ':reason' => $reason,
                            ':uid'    => $ctx->userId,
                        ]);
                        $ignId = (int) $db->lastInsertId();
                    }

                    Auth::auditLog(
                        $familyId,
                        $ctx->userId,
                        $ctx->actorRole(),
                        'EXTERNAL_ACCOUNT_IGNORED',
                        'ignored_external_account',
                        (string) $ignId,
                        ['institution' => 'Avanza', 'label_masked' => $masked]
                    );

                    $ignoredAccounts[] = [
                        'id'                  => $ignId,
                        'label_masked'        => $masked,
                        'reason'              => $reason,
                        'account_number_bidx' => $bidx,
                    ];
                }
            }
        });

        return [
            'batch'            => $batch,
            'staging_path'     => $stagingPath,
            'summary'          => $summary,
            'added_accounts'   => $addedAccounts,
            'ignored_accounts' => $ignoredAccounts,
        ];
    }

    /**
     * Avbryter en pausad staging-import och raderar den temporära källfilen omedelbart.
     *
     * @return array<string, mixed>
     */
    public function cancelStagedBatch(TenantContext $ctx, int $batchId): array
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare(
            "SELECT id, summary_json FROM import_batches
             WHERE id = :id AND family_id = :fid AND status IN ('STAGING', 'AWAITING_ACCOUNT_GATE')
             LIMIT 1"
        );
        $stmt->execute([':id' => $batchId, ':fid' => $familyId]);
        $batch = $stmt->fetch();
        if (!is_array($batch)) {
            throw new RuntimeException('Den pausade importen hittades inte.');
        }

        $summary = is_string($batch['summary_json']) ? json_decode($batch['summary_json'], true) : [];
        if (is_array($summary) && !empty($summary['staging_file'])) {
            $path = $this->resolveStagingPath((string) $summary['staging_file']);
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->pdo->prepare(
            "UPDATE import_batches SET status = 'CANCELLED' WHERE id = :id AND family_id = :fid"
        )->execute([':id' => $batchId, ':fid' => $familyId]);

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'AVANZA_IMPORT_CANCELLED',
            'import_batch',
            (string) $batchId
        );

        return [
            'batch_id'       => $batchId,
            'status'         => 'CANCELLED',
            'source_deleted' => true,
        ];
    }

    /**
     * Listar permanent ignorerade externa konton för familjen (enbart maskat suffix, aldrig kontonummer).
     *
     * @return list<array<string, mixed>>
     */
    public function listIgnoredAccounts(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, institution, label_masked, reason, created_at
             FROM ignored_external_accounts
             WHERE family_id = :fid
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([':fid' => $familyId]);

        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'institution'  => (string) $r['institution'],
            'label_masked' => (string) $r['label_masked'],
            'reason'       => $r['reason'] !== null ? (string) $r['reason'] : null,
            'created_at'   => (string) $r['created_at'],
        ], $stmt->fetchAll());
    }

    public function deleteIgnoredAccount(TenantContext $ctx, int $ignoredId): void
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare(
            'DELETE FROM ignored_external_accounts WHERE id = :id AND family_id = :fid'
        );
        $stmt->execute([':id' => $ignoredId, ':fid' => $familyId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Det ignorerade kontot hittades inte i din familj.');
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'IGNORED_EXTERNAL_ACCOUNT_DELETED',
            'ignored_external_account',
            (string) $ignoredId
        );
    }

    /**
     * Listar familjens Avanza-importer (inklusive pausade batcher som väntar på Account Gate).
     *
     * @return list<array<string, mixed>>
     */
    public function listAvanzaBatches(int $familyId, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, source_type, original_filename, status, total_rows, inserted_new,
                    skipped_duplicates, skipped_ignored_accounts, quarantined_rows,
                    summary_json, committed_at, created_at
             FROM import_batches
             WHERE family_id = :fid
               AND source_type IN ('AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS')
             ORDER BY created_at DESC, id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([':fid' => $familyId]);

        return array_map(static function (array $r): array {
            $summary = is_string($r['summary_json']) ? json_decode($r['summary_json'], true) : null;
            $isAwaiting = ($r['status'] === 'STAGING' && is_array($summary) && ($summary['gate_status'] ?? '') === 'AWAITING_ACCOUNT_GATE')
                || $r['status'] === 'AWAITING_ACCOUNT_GATE';

            return [
                'id'                       => (int) $r['id'],
                'source_type'              => (string) $r['source_type'],
                'original_filename'        => (string) $r['original_filename'],
                'status'                   => $isAwaiting ? 'AWAITING_ACCOUNT_GATE' : (string) $r['status'],
                'total_rows'               => (int) $r['total_rows'],
                'inserted_new'             => (int) $r['inserted_new'],
                'skipped_duplicates'       => (int) $r['skipped_duplicates'],
                'skipped_ignored_accounts' => (int) $r['skipped_ignored_accounts'],
                'quarantined_rows'         => (int) $r['quarantined_rows'],
                'unknown_accounts'         => is_array($summary['unknown_accounts'] ?? null) ? $summary['unknown_accounts'] : [],
                'summary'                  => is_array($summary) ? $summary : null,
                'committed_at'             => $r['committed_at'] !== null ? (string) $r['committed_at'] : null,
                'created_at'               => (string) $r['created_at'],
            ];
        }, $stmt->fetchAll());
    }

    /**
     * @param list<list<string>> $rows
     * @return array{header_idx: int, account_col_idx: int}
     */
    private function locateHeaderAndAccountColumn(int $familyId, array $rows, string $sourceType): array
    {
        $accountHeaders = ['konto', 'kontonummer', 'account', 'account number'];

        try {
            $stmt = $this->pdo->prepare(
                "SELECT source_header
                 FROM column_header_aliases
                 WHERE is_active = 1
                   AND canonical_field = 'account_number'
                   AND (family_id IS NULL OR family_id = :fid)
                   AND source_profile = :prof"
            );
            $stmt->execute([':fid' => $familyId, ':prof' => $sourceType]);
            foreach ($stmt->fetchAll() as $r) {
                $norm = BankRowNormalizer::normalizeHeader((string) $r['source_header']);
                if ($norm !== '' && !in_array($norm, $accountHeaders, true)) {
                    $accountHeaders[] = $norm;
                }
            }
        } catch (\Throwable) {
            // Använd standardalias
        }

        $limit = min(10, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            foreach ($rows[$i] as $colIdx => $cell) {
                $norm = BankRowNormalizer::normalizeHeader((string) $cell);
                if (in_array($norm, $accountHeaders, true)) {
                    return [
                        'header_idx'      => $i,
                        'account_col_idx' => (int) $colIdx,
                    ];
                }
            }
        }

        throw new RuntimeException('Kunde inte hitta kolumnen "Konto" i den uppladdade Avanza-filen.');
    }

    private function resolveStagingPath(string $filename): string
    {
        $base = basename($filename);
        if ($base === '' || $base === '.' || $base === '..') {
            throw new RuntimeException('Ogiltigt staging-filnamn.');
        }
        $defaultTmpDir = MIN_EKONOMI_ROOT . '/storage/tmp_uploads';
        $tmpDir = Config::isLoaded()
            ? rtrim((string) Config::get('storage.tmp_uploads_path', $defaultTmpDir), '/\\')
            : $defaultTmpDir;

        return $tmpDir . DIRECTORY_SEPARATOR . $base;
    }
}
