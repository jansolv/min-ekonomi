<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Konfigurerbar CSV/XLSX-adapter för övriga banker (SHB, SEB, Swedbank, Nordea m.fl.).
 * Läser och sparar familjespecifika kolumnmappningar i column_header_aliases utan kodändring.
 */
final class GenericBankCsvImporter
{
    public const VALID_CANONICAL_FIELDS = [
        'booking_date',
        'value_date',
        'description',
        'amount_sek',
        'running_balance_sek',
    ];

    private const FALLBACK_ALIASES = [
        'bokföringsdag'    => 'booking_date',
        'bokföringsdatum'  => 'booking_date',
        'bokf.dag'         => 'booking_date',
        'bokf. datum'      => 'booking_date',
        'bokf.datum'       => 'booking_date',
        'bokf datum'       => 'booking_date',
        'bokf. dag'        => 'booking_date',
        'transaktionsdag'  => 'booking_date',
        'transaktionsdatum'=> 'booking_date',
        'datum'            => 'booking_date',
        'date'             => 'booking_date',
        'valutadag'        => 'value_date',
        'reskontradatum'   => 'value_date',
        'beskrivning'      => 'description',
        'text'             => 'description',
        'rubrik'           => 'description',
        'mottagare'        => 'description',
        'referens'         => 'description',
        'meddelande'       => 'description',
        'description'      => 'description',
        'belopp'           => 'amount_sek',
        'belopp (sek)'     => 'amount_sek',
        'summa'            => 'amount_sek',
        'amount'           => 'amount_sek',
        'saldo'            => 'running_balance_sek',
        'balance'          => 'running_balance_sek',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Inspekterar kolumnrubriker och de första 5 dataraderna för kolumnmappning i UI.
     *
     * @return array{
     *   headers: list<string>,
     *   sample_rows: list<list<string>>,
     *   suggested_mapping: array<string, string>,
     *   saved_aliases: array<string, string>
     * }
     */
    public function inspectHeadersAndSample(
        string $filePath,
        string $originalFilename,
        int $familyId,
        string $sourceProfile = 'GENERIC_BANK'
    ): array {
        $rows = $this->readRawTabularRows($filePath, $originalFilename);
        if ($rows === []) {
            throw new RuntimeException('Filen innehåller inga rader.');
        }

        $savedAliases = $this->loadAliases($familyId, $sourceProfile);
        $headerIdx = $this->detectHeaderRowIndex($rows, $savedAliases);
        $headers = $rows[$headerIdx];
        $sampleRows = array_slice($rows, $headerIdx + 1, 5);

        $suggested = [];
        foreach ($headers as $h) {
            $norm = BankRowNormalizer::normalizeHeader($h);
            if ($norm !== '' && isset($savedAliases[$norm])) {
                $canonical = $savedAliases[$norm];
                if (!isset($suggested[$canonical])) {
                    $suggested[$canonical] = $h;
                }
            }
        }

        return [
            'headers'           => $headers,
            'sample_rows'       => $sampleRows,
            'suggested_mapping' => $suggested,
            'saved_aliases'     => $savedAliases,
        ];
    }

    /**
     * Sparar kolumnmappning i column_header_aliases för familjen och angiven bankprofil.
     *
     * @param array<string, string> $canonicalToHeader t.ex. ['booking_date' => 'Transaktionsdag', 'description' => 'Text', 'amount_sek' => 'Belopp']
     * @return int Antal sparade alias
     */
    public function saveColumnMappings(
        TenantContext $ctx,
        string $sourceProfile,
        array $canonicalToHeader
    ): int {
        $familyId = $ctx->requireFamilyId();
        $profile = $this->normalizeProfile($sourceProfile);

        // Portabel kontroll före INSERT/UPDATE så både MySQL och SQLite fungerar 100 %.
        $selectStmt = $this->pdo->prepare(
            'SELECT id FROM column_header_aliases WHERE scope_key = :scope_key LIMIT 1'
        );
        $insertStmt = $this->pdo->prepare(
            'INSERT INTO column_header_aliases (family_id, scope_key, source_profile, source_header, canonical_field, is_active)
             VALUES (:fid, :scope_key, :profile, :header, :canonical, 1)'
        );
        $updateStmt = $this->pdo->prepare(
            'UPDATE column_header_aliases
             SET source_header = :header, canonical_field = :canonical, is_active = 1
             WHERE id = :id AND family_id = :fid'
        );

        $saved = 0;
        foreach ($canonicalToHeader as $canonical => $header) {
            if (!in_array($canonical, self::VALID_CANONICAL_FIELDS, true)) {
                continue;
            }
            $cleanHeader = trim((string) $header);
            if ($cleanHeader === '') {
                continue;
            }

            $slug = $this->slugifyHeader($cleanHeader);
            $scopeKey = sprintf('family:%d:%s:%s', $familyId, $profile, $slug);

            $selectStmt->execute([':scope_key' => $scopeKey]);
            $existing = $selectStmt->fetch();
            if (is_array($existing)) {
                $updateStmt->execute([
                    ':header'    => mb_substr($cleanHeader, 0, 120),
                    ':canonical' => $canonical,
                    ':id'        => (int) $existing['id'],
                    ':fid'       => $familyId,
                ]);
            } else {
                $insertStmt->execute([
                    ':fid'       => $familyId,
                    ':scope_key' => mb_substr($scopeKey, 0, 160),
                    ':profile'   => $profile,
                    ':header'    => mb_substr($cleanHeader, 0, 120),
                    ':canonical' => $canonical,
                ]);
            }
            $saved++;
        }

        return $saved;
    }

    /**
     * Hämtar sparade familje- och globala kolumnalias för en profil.
     *
     * @return list<array<string, mixed>>
     */
    public function listAliases(int $familyId, ?string $sourceProfile = null): array
    {
        $sql = "SELECT id, family_id, source_profile, source_header, canonical_field
                FROM column_header_aliases
                WHERE is_active = 1
                  AND source_profile <> 'AVANZA_ACCOUNT_ALIAS'
                  AND (family_id IS NULL OR family_id = :fid)";
        $params = [':fid' => $familyId];

        if ($sourceProfile !== null && trim($sourceProfile) !== '') {
            $sql .= ' AND source_profile = :profile';
            $params[':profile'] = $this->normalizeProfile($sourceProfile);
        }

        $sql .= ' ORDER BY CASE WHEN family_id IS NULL THEN 1 ELSE 0 END ASC, source_profile ASC, id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(static fn (array $r): array => [
            'id'              => (int) $r['id'],
            'is_global'       => $r['family_id'] === null,
            'source_profile'  => (string) $r['source_profile'],
            'source_header'   => (string) $r['source_header'],
            'canonical_field' => (string) $r['canonical_field'],
        ], $stmt->fetchAll());
    }

    /**
     * Parsar en generisk bank-CSV eller -XLSX med angiven eller sparad kolumnmappning.
     *
     * @param array<string, string> $explicitMapping t.ex. ['booking_date' => 'Datum', 'description' => 'Text', 'amount_sek' => 'Belopp']
     * @return array<string, mixed>
     */
    public function parseFile(
        TenantContext $ctx,
        string $filePath,
        string $originalFilename,
        string $sourceProfile = 'GENERIC_BANK',
        array $explicitMapping = [],
        bool $persistMapping = true
    ): array {
        $familyId = $ctx->requireFamilyId();
        $profile = $this->normalizeProfile($sourceProfile);
        $rows = $this->readRawTabularRows($filePath, $originalFilename);

        if ($rows === []) {
            throw new RuntimeException('Filen innehåller inga datarader.');
        }

        if ($persistMapping && $explicitMapping !== []) {
            $this->saveColumnMappings($ctx, $profile, $explicitMapping);
        }

        $aliases = $this->loadAliases($familyId, $profile);
        foreach ($explicitMapping as $canonical => $headerName) {
            if (in_array($canonical, self::VALID_CANONICAL_FIELDS, true) && trim((string) $headerName) !== '') {
                $aliases[BankRowNormalizer::normalizeHeader((string) $headerName)] = $canonical;
            }
        }

        $headerIdx = $this->detectHeaderRowIndex($rows, $aliases);
        $headers = $rows[$headerIdx];

        $colMap = [];
        foreach ($headers as $idx => $h) {
            $norm = BankRowNormalizer::normalizeHeader((string) $h);
            if ($norm !== '' && isset($aliases[$norm])) {
                $canonical = $aliases[$norm];
                if (!isset($colMap[$canonical])) {
                    $colMap[$canonical] = $idx;
                }
            }
        }

        if (!isset($colMap['booking_date'], $colMap['description'], $colMap['amount_sek'])) {
            throw new InvalidArgumentException(
                'Kunde inte mappa obligatoriska kolumner (datum, beskrivning, belopp). Ange kolumnmappning och försök igen.'
            );
        }

        $parsedRows = [];
        $count = count($rows);
        for ($i = $headerIdx + 1; $i < $count; $i++) {
            $row = $rows[$i];
            $rawDate = (string) ($row[$colMap['booking_date']] ?? '');
            $rawValueDate = isset($colMap['value_date']) ? (string) ($row[$colMap['value_date']] ?? '') : '';
            $rawDesc = (string) ($row[$colMap['description']] ?? '');
            $rawAmount = (string) ($row[$colMap['amount_sek']] ?? '');
            $rawBalance = isset($colMap['running_balance_sek']) ? (string) ($row[$colMap['running_balance_sek']] ?? '') : '';

            $bookingDate = BankRowNormalizer::normalizeDate($rawDate);
            $valueDate = $rawValueDate !== '' ? BankRowNormalizer::normalizeDate($rawValueDate) : null;
            $descClean = BankRowNormalizer::cleanDescription($rawDesc);
            $amountSek = BankRowNormalizer::normalizeAmount($rawAmount);
            $balanceSek = $rawBalance !== '' ? BankRowNormalizer::normalizeAmount($rawBalance) : null;

            $errors = [];
            if ($bookingDate === null) {
                $errors[] = 'Ogiltigt eller saknat datum';
            }
            if ($descClean === '') {
                $errors[] = 'Saknad beskrivning';
            }
            if ($amountSek === null) {
                $errors[] = 'Ogiltigt eller saknat belopp';
            }

            $assoc = [];
            foreach ($row as $idx => $val) {
                $key = isset($headers[$idx]) && trim($headers[$idx]) !== ''
                    ? trim($headers[$idx])
                    : ('col_' . ($idx + 1));
                $assoc[$key] = $val;
            }

            $parsedRows[] = [
                'row_index'           => $i + 1,
                'valid'               => $errors === [],
                'booking_date'        => $bookingDate,
                'value_date'          => $valueDate,
                'description_clean'   => $descClean,
                'amount_sek'          => $amountSek,
                'running_balance_sek' => $balanceSek,
                'error_message'       => $errors !== [] ? implode('; ', $errors) : null,
                'raw_row'             => $assoc,
            ];
        }

        return [
            'source_type'             => 'GENERIC_CSV',
            'sub_profile'             => $profile,
            'institution'             => $profile,
            'detected_account_number' => null,
            'rows'                    => $parsedRows,
        ];
    }

    /**
     * @return list<list<string>>
     */
    private function readRawTabularRows(string $filePath, string $originalFilename): array
    {
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if ($ext === '') {
            $head = @file_get_contents($filePath, false, null, 0, 4);
            if ($head !== false && str_starts_with($head, 'PK')) {
                $ext = 'xlsx';
            }
        }
        if ($ext === 'xlsx' || $ext === 'xlsm') {
            $reader = new XlsxReader($filePath);
            $sheets = $reader->getSheetNames();
            if ($sheets === []) {
                throw new RuntimeException('Excel-filen saknar arbetsblad.');
            }
            $best = [];
            foreach ($sheets as $sheet) {
                $candidate = $reader->readSheetRows($sheet);
                if (count($candidate) > count($best)) {
                    $best = $candidate;
                }
            }
            return $best;
        }

        $parsed = BankRowNormalizer::parseCsvFile($filePath);
        return $parsed['rows'];
    }

    /**
     * @param list<list<string>> $rows
     * @param array<string, string> $aliases
     */
    private function detectHeaderRowIndex(array $rows, array $aliases): int
    {
        $limit = min(15, count($rows));
        $bestIdx = 0;
        $bestScore = -1;

        for ($i = 0; $i < $limit; $i++) {
            $score = 0;
            foreach ($rows[$i] as $cell) {
                $norm = BankRowNormalizer::normalizeHeader((string) $cell);
                if ($norm !== '' && isset($aliases[$norm])) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $i;
            }
        }

        return $bestIdx;
    }

    /**
     * @return array<string, string>
     */
    private function loadAliases(int $familyId, string $profile): array
    {
        $map = self::FALLBACK_ALIASES;

        try {
            $stmt = $this->pdo->prepare(
                 'SELECT source_header, canonical_field, family_id
                 FROM column_header_aliases
                 WHERE is_active = 1
                   AND source_profile <> \'AVANZA_ACCOUNT_ALIAS\'
                   AND (family_id IS NULL OR family_id = :fid)
                   AND (source_profile = :profile OR family_id IS NULL)
                 ORDER BY CASE WHEN family_id IS NULL THEN 0 ELSE 1 END ASC'
            );
            $stmt->execute([
                ':fid'     => $familyId,
                ':profile' => $profile,
            ]);
            foreach ($stmt->fetchAll() as $row) {
                $norm = BankRowNormalizer::normalizeHeader((string) $row['source_header']);
                if ($norm !== '') {
                    $map[$norm] = (string) $row['canonical_field'];
                }
            }
        } catch (\Throwable) {
            // Fallback till standardalias
        }

        return $map;
    }

    private function normalizeProfile(string $profile): string
    {
        $clean = strtoupper(preg_replace('/[^a-zA-Z0-9_]+/', '_', trim($profile)) ?? 'GENERIC_BANK');
        $clean = trim($clean, '_');
        return $clean !== '' ? mb_substr($clean, 0, 64) : 'GENERIC_BANK';
    }

    private function slugifyHeader(string $header): string
    {
        $lower = mb_strtolower(trim($header), 'UTF-8');
        $trans = str_replace(['å', 'ä', 'ö', 'é', 'ü'], ['a', 'a', 'o', 'e', 'u'], $lower);
        $slug = preg_replace('/[^a-z0-9]+/', '_', $trans) ?? $trans;
        return trim($slug, '_') ?: 'col';
    }
}
