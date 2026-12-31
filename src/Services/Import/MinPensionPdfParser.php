<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\DecimalMath;
use Throwable;

/**
 * Deterministisk parser för PDF-utskrifter från minPension.se (0 AI-tokens, Zero AI Math).
 *
 * Stöder samtliga tre kategorier från minPension.se ("Intjänat"):
 *   - Allmän pension (`PUBLIC`): Inkomstpension + Premiepension (inkl. fondtabell)
 *   - Tjänstepension (`OCCUPATIONAL`): Förmånsbestämd, Traditionell, Fond, Depå (inkl. flersidiga utskrifter)
 *   - Privat pension (`PRIVATE`): Traditionell, Fond, Depå, IPS
 *
 * Returnerar `null` om filen/texten inte känns igen som en minPension.se-utskrift eller
 * om inga pensionskonton kunde tolkas, så att UniversalImportGate kan falla tillbaka till Spår 2.
 */
final class MinPensionPdfParser
{
    /** @var array<string, string> */
    private const MONTH_MAP = [
        'jan' => '01', 'januari' => '01',
        'feb' => '02', 'februari' => '02',
        'mar' => '03', 'mars' => '03',
        'apr' => '04', 'april' => '04',
        'maj' => '05',
        'jun' => '06', 'juni' => '06',
        'jul' => '07', 'juli' => '07',
        'aug' => '08', 'augusti' => '08',
        'sep' => '09', 'sept' => '09', 'september' => '09',
        'okt' => '10', 'oktober' => '10',
        'nov' => '11', 'november' => '11',
        'dec' => '12', 'december' => '12',
    ];

    /** @var list<string> Kända svenska pensionsinstitut (längre namn före kortare för exakt matchning) */
    private const KNOWN_INSTITUTIONS = [
        'Handelsbanken Liv',
        'Swedbank Försäkring',
        'Nordea Liv & Pension',
        'Länsförsäkringar Liv',
        'Länsförsäkringar Fondliv',
        'Länsförsäkringar',
        'Pensionsmyndigheten',
        'Avanza Pension',
        'Nordnet Pension',
        'Futur Pension',
        'KPA Pension',
        'SEB Pension och Försäkring',
        'SEB Trygg Liv',
        'Skandia Liv',
        'Skandia',
        'Alecta',
        'AMF Tjänstepension',
        'AMF',
        'Folksam',
        'SPP',
        'Movestic',
        'Avanza',
        'Nordnet',
        'SEB',
        'Handelsbanken',
        'Swedbank',
        'Nordea',
        'SPV',
        'Kåpan',
        'Kåpan Pensioner',
        'Bliwa',
        'Euroben',
        'Danica',
        'Brummer Life',
        'Garantum',
    ];

    private PdfTextExtractor $extractor;

    public function __construct(?PdfTextExtractor $extractor = null)
    {
        $this->extractor = $extractor ?? new PdfTextExtractor();
    }

    /**
     * Läser en lokal PDF-fil via PdfTextExtractor och parsar minPension.se-innehåll.
     * Returnerar null om PDF:en inte är från minPension.se eller saknar tolkbara konton.
     *
     * @return array<string, mixed>|null
     */
    public function parseFile(string $filePath): ?array
    {
        try {
            $doc = $this->extractor->extractStructuredDocument($filePath);
        } catch (Throwable) {
            return null;
        }

        return $this->parseStructuredDocument($doc);
    }

    /**
     * @param array{rows?: list<array{row_index?: int, cells?: list<string>}>, footer_lines?: list<string>, page_count?: int} $doc
     * @return array<string, mixed>|null
     */
    public function parseStructuredDocument(array $doc): ?array
    {
        $rows = is_array($doc['rows'] ?? null) ? $doc['rows'] : [];
        $footerLines = is_array($doc['footer_lines'] ?? null) ? $doc['footer_lines'] : [];

        $lines = [];
        $tableRows = [];
        foreach ($rows as $row) {
            $cells = is_array($row['cells'] ?? null) ? array_values(array_map('strval', $row['cells'])) : [];
            $joined = $this->cleanWhitespace(implode(' ', $cells));
            if ($joined === '') {
                continue;
            }
            $lines[] = $joined;
            $tableRows[] = ['text' => $joined, 'cells' => $cells];
        }

        $detectionText = implode("\n", array_merge($lines, array_map('strval', $footerLines)));
        if (!$this->isMinPensionDocument($detectionText)) {
            return null;
        }

        $category = $this->detectCategory($detectionText);
        $documentDate = $this->extractDocumentDate($detectionText);
        $cleanedRows = $this->filterPrintNoise($tableRows);

        if ($category === 'PUBLIC') {
            $accounts = $this->parsePublicPension($cleanedRows, $documentDate);
        } else {
            $accounts = $this->parseInsurancePolicies($cleanedRows, $category, $documentDate);
        }

        if ($accounts === []) {
            return null;
        }

        return [
            'source_name'      => 'minPension',
            'pension_category' => $category,
            'document_date'    => $documentDate,
            'page_count'       => (int) ($doc['page_count'] ?? 1),
            'accounts'         => $accounts,
        ];
    }

    /**
     * Parsar ren extraherad text (användbar för tester och text-fallback).
     *
     * @return array<string, mixed>|null
     */
    public function parseText(string $text): ?array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $rawLines = explode("\n", $normalized);
        $rows = [];
        $idx = 0;
        foreach ($rawLines as $line) {
            $trimmed = $this->cleanWhitespace($line);
            if ($trimmed === '') {
                continue;
            }
            $cells = preg_split('/\t+|\s{2,}/u', $trimmed);
            if (!is_array($cells) || $cells === []) {
                $cells = [$trimmed];
            }
            $rows[] = [
                'row_index' => $idx++,
                'cells'     => array_values(array_map('trim', $cells)),
            ];
        }

        return $this->parseStructuredDocument([
            'rows'         => $rows,
            'footer_lines' => [],
            'page_count'   => 1,
        ]);
    }

    public function isMinPensionDocument(string $text): bool
    {
        return preg_match('/minpension\.se|intjänat\s*[-–]\s*minpension|intjanat\/(?:allman-pension|tjanstepension|privat-pension)|minpension\b.*(?:tjänstepension|allmän\s+pension|privat\s+pension)/iu', $text) === 1;
    }

    private function detectCategory(string $text): string
    {
        if (preg_match('/intjanat\/allman-pension/i', $text) === 1) {
            return 'PUBLIC';
        }
        if (preg_match('/intjanat\/tjanstepension/i', $text) === 1) {
            return 'OCCUPATIONAL';
        }
        if (preg_match('/intjanat\/privat-pension/i', $text) === 1) {
            return 'PRIVATE';
        }

        $lower = mb_strtolower($text, 'UTF-8');
        // Kontrollera tydliga rubriker tidigt i dokumentet
        $head = mb_substr($lower, 0, 1200, 'UTF-8');
        if (preg_match('/\ballmän\s+pension\b/u', $head) === 1
            || (str_contains($lower, 'inkomstpension') && str_contains($lower, 'premiepension'))
        ) {
            return 'PUBLIC';
        }
        if (preg_match('/\bprivat\s+pension\b/u', $head) === 1) {
            return 'PRIVATE';
        }
        if (preg_match('/\btjänstepension\b/u', $head) === 1) {
            return 'OCCUPATIONAL';
        }

        return 'OCCUPATIONAL';
    }

    private function extractDocumentDate(string $text): string
    {
        if (preg_match('/(?:värdedatum|utskrivet|datum)\s*:?\s*(\d{4}-\d{2}-\d{2})/iu', $text, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $text, $m) === 1) {
            return $m[1];
        }
        return date('Y-m-d');
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return list<array{text: string, cells: list<string>}>
     */
    private function filterPrintNoise(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $t = $row['text'];
            if ($t === '') {
                continue;
            }
            // Sidnummer från webbläsarutskrift: "1/4", "2 / 5", "Sida 1 av 4", "Sid 1(3)"
            if (preg_match('/^(?:sid(?:a)?|page)?\s*\d+\s*(?:\/|\(|av|of)\s*\d+\)?$/iu', $t) === 1) {
                continue;
            }
            // Rena URL-sidfötter: "https://www.minpension.se/intjanat/..."
            if (preg_match('/^https?:\/\/(?:www\.)?minpension\.se\S*$/iu', $t) === 1) {
                continue;
            }
            // Enbart webbläsartidsstämpel + sidtitel: "2026-12-31 14:22 Intjänat - minPension"
            if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\s+Intjänat/iu', $t) === 1) {
                continue;
            }
            // Enbart kort datum/klockslag i sidhuvud
            if (preg_match('/^\d{4}-\d{2}-\d{2},?\s+\d{2}:\d{2}(?::\d{2})?$/', $t) === 1) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return list<array<string, mixed>>
     */
    private function parsePublicPension(array $rows, string $documentDate): array
    {
        $incomeStart = null;
        $premiumStart = null;

        foreach ($rows as $i => $row) {
            $t = $row['text'];
            if ($incomeStart === null && preg_match('/^inkomstpension\b/iu', $t) === 1) {
                $incomeStart = $i;
                continue;
            }
            if ($premiumStart === null && preg_match('/^premiepension\b/iu', $t) === 1) {
                $premiumStart = $i;
            }
        }

        $accounts = [];

        if ($incomeStart !== null) {
            $incomeEnd = ($premiumStart !== null && $premiumStart > $incomeStart) ? $premiumStart : count($rows);
            $slice = array_slice($rows, $incomeStart, $incomeEnd - $incomeStart);
            $capital = $this->extractCapitalFromRows($slice);
            $valDate = $this->extractValueDateFromRows($slice) ?? $documentDate;
            $payout = $this->extractPayoutInfoFromRows($slice);

            if ($capital !== null) {
                $accounts[] = [
                    'pension_category'             => 'PUBLIC',
                    'pension_subtype'              => 'INCOME_PENSION',
                    'institution'                  => 'Pensionsmyndigheten',
                    'product_name'                 => 'Inkomstpension',
                    'policy_number'                => 'MINPENSION:INKOMSTPENSION',
                    'capital_sek'                  => $capital,
                    'value_date'                   => $valDate,
                    'expected_annual_return_pct'   => '1.60',
                    'agreed_payout_start_month'    => $payout['start_month'],
                    'agreed_payout_duration_type'  => $payout['duration_type'] ?? 'LIFETIME',
                    'agreed_payout_duration_years' => $payout['duration_years'],
                    'earned_monthly_pension_sek'   => null,
                    'funds'                        => [],
                ];
            }
        }

        if ($premiumStart !== null) {
            $premiumEnd = count($rows);
            $slice = array_slice($rows, $premiumStart, $premiumEnd - $premiumStart);
            $capital = $this->extractCapitalFromRows($slice);
            $valDate = $this->extractValueDateFromRows($slice) ?? $documentDate;
            $payout = $this->extractPayoutInfoFromRows($slice);
            $funds = $this->extractFundsFromRows($slice, $valDate);

            if ($capital === null && $funds !== []) {
                $sum = '0.00';
                foreach ($funds as $f) {
                    $sum = DecimalMath::add($sum, (string) $f['value_sek'], 2);
                }
                $capital = $sum;
            }

            if ($capital !== null) {
                $accounts[] = [
                    'pension_category'             => 'PUBLIC',
                    'pension_subtype'              => 'PREMIUM_PENSION',
                    'institution'                  => 'Pensionsmyndigheten',
                    'product_name'                 => 'Premiepension',
                    'policy_number'                => 'MINPENSION:PREMIEPENSION',
                    'capital_sek'                  => $capital,
                    'value_date'                   => $valDate,
                    'expected_annual_return_pct'   => '2.10',
                    'agreed_payout_start_month'    => $payout['start_month'],
                    'agreed_payout_duration_type'  => $payout['duration_type'] ?? 'LIFETIME',
                    'agreed_payout_duration_years' => $payout['duration_years'],
                    'earned_monthly_pension_sek'   => null,
                    'funds'                        => $funds,
                ];
            }
        }

        return $accounts;
    }

    /**
     * Segmenterar och parsar tjänstepensions- eller privatpensionsförsäkringar (flersidessäkert).
     *
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return list<array<string, mixed>>
     */
    private function parseInsurancePolicies(array $rows, string $category, string $documentDate): array
    {
        $segments = $this->segmentPolicyBlocks($rows);
        $accounts = [];
        $seenKeys = [];

        foreach ($segments as $block) {
            $parsed = $this->parseSinglePolicyBlock($block, $category, $documentDate);
            if ($parsed === null) {
                continue;
            }

            // Undvik dubbletter om en policyrubrik upprepas utan nytt innehåll
            $dedupKey = mb_strtolower($parsed['policy_number'] . '|' . $parsed['institution'] . '|' . $parsed['product_name'], 'UTF-8');
            if (isset($seenKeys[$dedupKey])) {
                continue;
            }
            $seenKeys[$dedupKey] = true;
            $accounts[] = $parsed;
        }

        return $accounts;
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return list<list<array{text: string, cells: list<string>}>>
     */
    private function segmentPolicyBlocks(array $rows): array
    {
        $count = count($rows);
        if ($count === 0) {
            return [];
        }

        // Hitta startindex för varje försäkring:
        // 1. Rad med "Försäkringsnummer:" / "Avtalsnummer:" (leta 1–3 rader bakåt för institut/produktnamn)
        // 2. Fallback: rader med "Intjänat kapital" som inte redan tillhör ett pågående block
        $anchorStarts = [];
        $hasPolicyNoAnchor = false;

        for ($i = 0; $i < $count; $i++) {
            $text = $rows[$i]['text'];
            if (preg_match('/^(?:försäkringsnummer|avtalsnummer|policynr|försäkringsnr)\s*:/iu', $text) === 1
                || preg_match('/\bförsäkringsnummer\s*:\s*([A-Za-z0-9\-\/]+)/iu', $text) === 1
            ) {
                $hasPolicyNoAnchor = true;
                $start = $i;
                // Lookback 1–3 rader för att få med institut & produktnamn ovanför "Försäkringsnummer:"
                $lookLimit = max(0, $i - 3);
                $prevAnchorEnd = $anchorStarts !== [] ? $anchorStarts[count($anchorStarts) - 1] + 1 : 0;
                for ($j = $i - 1; $j >= max($lookLimit, $prevAnchorEnd); $j--) {
                    $prev = $rows[$j]['text'];
                    if ($this->isSectionBoundaryOrNoise($prev)) {
                        break;
                    }
                    if ($this->looksLikePolicyDetailLine($prev)) {
                        break;
                    }
                    $start = $j;
                    if ($this->matchKnownInstitution($prev) !== null && $j < $i - 1) {
                        break;
                    }
                }
                if ($anchorStarts === [] || $start > $anchorStarts[count($anchorStarts) - 1]) {
                    $anchorStarts[] = $start;
                }
            }
        }

        // Fallback om försäkringsnummer saknas helt i dokumentet (dela vid kända institut eller "Intjänat kapital")
        if (!$hasPolicyNoAnchor) {
            for ($i = 0; $i < $count; $i++) {
                $text = $rows[$i]['text'];
                if ($this->isSectionBoundaryOrNoise($text)) {
                    continue;
                }
                if ($this->matchKnownInstitution($text) !== null && mb_strlen($text, 'UTF-8') <= 70) {
                    $anchorStarts[] = $i;
                }
            }
        }

        if ($anchorStarts === []) {
            return [$rows];
        }

        $blocks = [];
        $anchorCount = count($anchorStarts);
        for ($k = 0; $k < $anchorCount; $k++) {
            $from = $anchorStarts[$k];
            $to = ($k + 1 < $anchorCount) ? $anchorStarts[$k + 1] : $count;
            $slice = array_slice($rows, $from, $to - $from);
            if ($slice !== []) {
                $blocks[] = $slice;
            }
        }

        return $blocks;
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $block
     * @return array<string, mixed>|null
     */
    private function parseSinglePolicyBlock(array $block, string $category, string $documentDate): ?array
    {
        $joined = implode("\n", array_map(static fn (array $r): string => $r['text'], $block));

        // 1. Försäkringsnummer
        $policyNumber = null;
        if (preg_match('/(?:försäkringsnummer|avtalsnummer|policynr|försäkringsnr)\s*:\s*([A-Za-z0-9\-\/]+)/iu', $joined, $pm) === 1) {
            $policyNumber = trim($pm[1]);
        }

        // 2. Kapital (Intjänat kapital)
        $capital = $this->extractCapitalFromRows($block);
        $valueDate = $this->extractValueDateFromRows($block) ?? $documentDate;
        $funds = $this->extractFundsFromRows($block, $valueDate);

        if ($capital === null && $funds !== []) {
            $sum = '0.00';
            foreach ($funds as $f) {
                $sum = DecimalMath::add($sum, (string) $f['value_sek'], 2);
            }
            $capital = $sum;
        }

        // Om varken kapital, fonder eller försäkringsnummer finns är det bara en rubrik/brus
        if ($capital === null && $funds === []) {
            return null;
        }

        // 3. Institut & Produktnamn (från de första raderna i blocket)
        $institution = '';
        $productName = '';
        $headerCandidates = [];
        foreach (array_slice($block, 0, 5) as $r) {
            $t = $r['text'];
            if ($this->looksLikePolicyDetailLine($t) || $this->isSectionBoundaryOrNoise($t)) {
                break;
            }
            $headerCandidates[] = $t;
        }

        foreach ($headerCandidates as $hc) {
            $matchedInst = $this->matchKnownInstitution($hc);
            if ($matchedInst !== null && $institution === '') {
                $institution = $matchedInst;
                $remainder = trim(preg_replace('/^' . preg_quote($matchedInst, '/') . '[\s\-–·:]*/iu', '', $hc) ?? '');
                if ($remainder !== '' && $productName === '') {
                    $productName = $remainder;
                }
            } elseif ($productName === '') {
                $productName = $hc;
            } elseif ($institution === '') {
                $institution = $hc;
            }
        }

        if ($institution === '') {
            $matchedAny = $this->matchKnownInstitution($joined);
            $institution = $matchedAny ?? 'Pensionsbolag';
        }
        if ($productName === '') {
            $productName = $category === 'PRIVATE' ? 'Privat pension' : 'Tjänstepension';
        }

        // 4. Pensionssubtyp
        $subtype = $this->detectPensionSubtype($joined, $funds !== []);

        // 5. Uttagsregler
        $payout = $this->extractPayoutInfoFromRows($block);

        // 6. Intjänad månadspension (förmånsbestämd pension t.ex. Alecta ITP2: "4 974 kr/mån")
        $earnedMonthly = null;
        if (preg_match('/(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,2})?)\s*kr\s*\/\s*m[åa]n/iu', $joined, $mm) === 1) {
            $earnedMonthly = $this->normalizeSekAmount($mm[1]);
        }

        // Fallback för saknat försäkringsnummer
        if ($policyNumber === null || $policyNumber === '') {
            $slugInst = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '_', $institution));
            $slugProd = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '_', $productName));
            $policyNumber = trim(sprintf('MINPENSION:%s:%s:%s', $category, trim($slugInst, '_'), trim($slugProd, '_')), ':');
        }

        return [
            'pension_category'             => $category,
            'pension_subtype'              => $subtype,
            'institution'                  => mb_substr($institution, 0, 80),
            'product_name'                 => mb_substr($productName, 0, 120),
            'policy_number'                => mb_substr($policyNumber, 0, 80),
            'capital_sek'                  => $capital ?? '0.00',
            'value_date'                   => $valueDate,
            'expected_annual_return_pct'   => '2.10',
            'agreed_payout_start_month'    => $payout['start_month'],
            'agreed_payout_duration_type'  => $payout['duration_type'] ?? 'LIFETIME',
            'agreed_payout_duration_years' => $payout['duration_years'],
            'earned_monthly_pension_sek'   => $earnedMonthly,
            'funds'                        => $funds,
        ];
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     */
    private function extractCapitalFromRows(array $rows): ?string
    {
        $rowCount = count($rows);
        for ($i = 0; $i < $rowCount; $i++) {
            $text = $rows[$i]['text'];
            if (preg_match('/intjänat\s+kapital\s*:?\s*(?:ca\.?\s*)?(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,2})?)\s*kr\b/iu', $text, $m) === 1) {
                return $this->normalizeSekAmount($m[1]);
            }
            if (preg_match('/^intjänat\s+kapital:?$/iu', $text) === 1 && isset($rows[$i + 1])) {
                $next = $rows[$i + 1]['text'];
                if (preg_match('/^(?:ca\.?\s*)?(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,2})?)\s*kr\b/iu', $next, $m) === 1) {
                    return $this->normalizeSekAmount($m[1]);
                }
            }
            // Fallback för "Värde:" eller "Kapital:" på enskild rad om "Intjänat kapital" inte finns
            if (preg_match('/^(?:totalt\s+)?(?:värde|kapital|aktuellt\s+värde)\s*:?\s*(?:ca\.?\s*)?(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,2})?)\s*kr\b/iu', $text, $m) === 1) {
                return $this->normalizeSekAmount($m[1]);
            }
        }
        return null;
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     */
    private function extractValueDateFromRows(array $rows): ?string
    {
        foreach ($rows as $row) {
            if (preg_match('/värdedatum\s*:?\s*(\d{4}-\d{2}-\d{2})/iu', $row['text'], $m) === 1) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return array{start_month: ?string, duration_type: ?string, duration_years: ?int}
     */
    private function extractPayoutInfoFromRows(array $rows): array
    {
        $joined = implode("\n", array_map(static fn (array $r): string => $r['text'], $rows));
        $startMonth = null;
        $durationType = null;
        $durationYears = null;

        // Ex: "Avtalad uttagsålder: 65 år (2028, juni)" eller "65 år, 1 mån (2028, juli)"
        if (preg_match('/uttags(?:ålder|datum|start)[^()\n]{0,40}\(\s*(\d{4})\s*,\s*([a-zåäö]+)\s*\)/iu', $joined, $m) === 1) {
            $yr = $m[1];
            $mName = mb_strtolower($m[2], 'UTF-8');
            if (isset(self::MONTH_MAP[$mName])) {
                $startMonth = $yr . '-' . self::MONTH_MAP[$mName];
            }
        } elseif (preg_match('/uttags(?:ålder|datum|start)\s*:?\s*(\d{4}-\d{2})/iu', $joined, $m) === 1) {
            $startMonth = $m[1];
        }

        // Ex: "Utbetalningstid: Livet ut" / "Livsvarig" / "5 år" / "20 år"
        if (preg_match('/utbetalningstid\s*:?\s*(livet\s+ut|livsvarig(?:t)?|(\d{1,2})\s*år)/iu', $joined, $dm) === 1) {
            if (!empty($dm[2])) {
                $durationType = 'FIXED_YEARS';
                $durationYears = (int) $dm[2];
            } else {
                $durationType = 'LIFETIME';
                $durationYears = null;
            }
        } elseif (preg_match('/\blivet\s+ut\b|\blivsvarig\b/iu', $joined) === 1) {
            $durationType = 'LIFETIME';
            $durationYears = null;
        }

        return [
            'start_month'    => $startMonth,
            'duration_type'  => $durationType,
            'duration_years' => $durationYears,
        ];
    }

    /**
     * Extraherar fondrader från sektionen "Placering i fonder".
     * Hoppar över "Övriga innehav" och skapar aldrig 0-andelspositioner.
     *
     * @param list<array{text: string, cells: list<string>}> $rows
     * @return list<array{fund_name: string, value_sek: string, units: string, nav_price: string, value_date: string}>
     */
    private function extractFundsFromRows(array $rows, string $defaultValueDate): array
    {
        $inFundSection = false;
        $colHeaderSeen = false;
        $funds = [];

        foreach ($rows as $row) {
            $text = $row['text'];
            $cells = $row['cells'];

            if (preg_match('/^placering\s+i\s+fonder\b/iu', $text) === 1) {
                $inFundSection = true;
                $colHeaderSeen = false;
                continue;
            }

            if (!$inFundSection) {
                continue;
            }

            // Avsluta fondsektionen vid "Övriga innehav" eller ny metasektion
            if (preg_match('/^(?:övriga\s+innehav|avtalad\s+uttags|utbetalningstid|efterlevandeskydd|återbetalningsskydd|intjänad\s+pension|förvaltningsform|avgift|summa\b|totalt\b)/iu', $text) === 1) {
                $inFundSection = false;
                continue;
            }

            // Hoppa över fondtabellens rubrikrad
            if (!$colHeaderSeen && preg_match('/\bfond\b/iu', $text) === 1 && preg_match('/(?:värde|andelar|kurs|datum)/iu', $text) === 1) {
                $colHeaderSeen = true;
                continue;
            }

            $parsedFund = $this->parseFundRow($text, $cells, $defaultValueDate);
            if ($parsedFund !== null) {
                $funds[] = $parsedFund;
            }
        }

        return $funds;
    }

    /**
     * @param list<string> $cells
     * @return array{fund_name: string, value_sek: string, units: string, nav_price: string, value_date: string}|null
     */
    private function parseFundRow(string $text, array $cells, string $defaultValueDate): ?array
    {
        // Normalisera värdedatum om det finns på raden (sist eller separat cell)
        $rowDate = $defaultValueDate;
        $workingCells = $cells;

        if (count($workingCells) >= 4) {
            // Kontrollera sista cellen för datum
            $lastIdx = count($workingCells) - 1;
            if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', trim($workingCells[$lastIdx]), $dm) === 1) {
                $rowDate = $dm[1];
                array_pop($workingCells);
            }

            $name = $this->cleanWhitespace((string) ($workingCells[0] ?? ''));
            $numCandidates = array_slice($workingCells, 1);

            if ($name !== '' && count($numCandidates) >= 3) {
                $valSek = $this->normalizeSekAmount($numCandidates[0]);
                $units = $this->normalizeDecimalAmount($numCandidates[1], 6);
                $nav = $this->normalizeDecimalAmount($numCandidates[2], 6);

                // Skapa aldrig 0-andelspositioner
                if ($units !== null && DecimalMath::compare($units, '0', 6) > 0 && $valSek !== null) {
                    if ($nav === null || DecimalMath::compare($nav, '0', 6) <= 0) {
                        $nav = DecimalMath::div($valSek, $units, 6);
                    }
                    if (DecimalMath::compare($nav, '0', 6) > 0) {
                        return [
                            'fund_name'  => mb_substr($name, 0, 160),
                            'value_sek'  => $valSek,
                            'units'      => $units,
                            'nav_price'  => $nav,
                            'value_date' => $rowDate,
                        ];
                    }
                }
            }
        }

        // Fallback: regex mot sammanslagen rad:
        // "AMF Aktiefond Global   123 456 kr   1 234,56   100,00 kr   2026-12-30"
        $line = $text;
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\s*$/', $line, $dm) === 1) {
            $rowDate = $dm[1];
            $line = trim((string) preg_replace('/\b\d{4}-\d{2}-\d{2}\s*$/', '', $line));
        }

        if (preg_match('/^(.+?)\s+(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,2})?)\s*kr\s+(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,6})?)\s+(\d[\d\s\x{00A0}\x{202F}]*(?:[,.]\d{1,6})?)\s*(?:kr)?$/iu', $line, $m) === 1) {
            $name = $this->cleanWhitespace($m[1]);
            $valSek = $this->normalizeSekAmount($m[2]);
            $units = $this->normalizeDecimalAmount($m[3], 6);
            $nav = $this->normalizeDecimalAmount($m[4], 6);

            if ($name !== '' && $units !== null && DecimalMath::compare($units, '0', 6) > 0 && $valSek !== null) {
                if ($nav === null || DecimalMath::compare($nav, '0', 6) <= 0) {
                    $nav = DecimalMath::div($valSek, $units, 6);
                }
                if (DecimalMath::compare($nav, '0', 6) > 0) {
                    return [
                        'fund_name'  => mb_substr($name, 0, 160),
                        'value_sek'  => $valSek,
                        'units'      => $units,
                        'nav_price'  => $nav,
                        'value_date' => $rowDate,
                    ];
                }
            }
        }

        return null;
    }

    private function detectPensionSubtype(string $text, bool $hasFunds): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        if (str_contains($lower, 'förmånsbestämd')) {
            return 'DEFINED_BENEFIT';
        }
        if (str_contains($lower, 'traditionell')) {
            return 'TRADITIONAL';
        }
        if (str_contains($lower, 'depåförsäkring') || str_contains($lower, 'depå')) {
            return 'DEPOT';
        }
        if (str_contains($lower, 'fondförsäkring') || $hasFunds) {
            return 'FUND';
        }
        if (str_contains($lower, 'fond')) {
            return 'FUND';
        }
        return 'TRADITIONAL';
    }

    private function matchKnownInstitution(string $text): ?string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }
        foreach (self::KNOWN_INSTITUTIONS as $inst) {
            if (preg_match('/(?:^|[\s,·|])' . preg_quote($inst, '/') . '(?:$|[\s,·:\-|])/iu', $trimmed) === 1) {
                return $inst;
            }
        }
        return null;
    }

    private function isSectionBoundaryOrNoise(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }
        // Endast fristående sektionsrubriker (t.ex. "Tjänstepension"), inte produktnamn som "Tjänstepension Avanza".
        if (preg_match('/^(?:tjänstepension|privat\s+pension|allmän\s+pension|sammanfattning|dina\s+pensioner)\s*:?$/iu', $trimmed) === 1) {
            return true;
        }
        return preg_match('/^(?:minpension(?:\.se)?|intjänat\s*[-–]\s*minpension|total(?:t)?\s+intjänat)\b/iu', $trimmed) === 1;
    }

    private function looksLikePolicyDetailLine(string $text): bool
    {
        return preg_match('/^(?:intjänat\s+kapital|värdedatum|försäkringsnummer|avtalsnummer|avtalad\s+uttags|utbetalningstid|placering\s+i\s+fonder|övriga\s+innehav|förvaltningsform|intjänad\s+pension|förmånsbestämd|traditionell|fondförsäkring|depåförsäkring|återbetalningsskydd|efterlevandeskydd|ca\.?\s*\d)/iu', $text) === 1;
    }

    private function normalizeSekAmount(string $raw): ?string
    {
        $cleaned = preg_replace('/(?:ca\.?|kr\.?|SEK|\/m[åa]n)/iu', '', $raw) ?? $raw;
        $cleaned = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim($cleaned));
        if ($cleaned === '' || preg_match('/^[+\-\x{2212}]?\d+(?:[.,]\d{1,2})?$/u', $cleaned) !== 1) {
            return null;
        }
        try {
            $norm = DecimalMath::normalize($cleaned, 2);
            return DecimalMath::compare($norm, '0', 2) >= 0 ? $norm : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function normalizeDecimalAmount(string $raw, int $scale): ?string
    {
        $cleaned = preg_replace('/(?:kr\.?|SEK|st\.?|andelar)/iu', '', $raw) ?? $raw;
        $cleaned = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim($cleaned));
        if ($cleaned === '' || preg_match('/^[+\-\x{2212}]?\d+(?:[.,]\d+)?$/u', $cleaned) !== 1) {
            return null;
        }
        try {
            return DecimalMath::normalize($cleaned, $scale);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function cleanWhitespace(string $s): string
    {
        $s = str_replace(["\u{00A0}", "\u{202F}"], ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }
}
