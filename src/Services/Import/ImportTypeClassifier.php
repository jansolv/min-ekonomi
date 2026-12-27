<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;

/**
 * Skannar hela filen efter okända transaktionstyper, bygger 100 % PII-fria
 * statistiska strukturprofiler och klassificerar varje typ mot de 10 fasta
 * bokföringsprimitiverna via MindStudio (om konfigurerat) + stark lokal
 * svensk/engelsk heuristik-fallback.
 */
final class ImportTypeClassifier
{
    /**
     * Bygger en strikt PII-fri statistisk profil per okänd `raw_type` över SAMTLIGA rader i filen.
     * Inkluderar ALDRIG kontonummer, personnamn, e-post eller fritextbeskrivningar.
     *
     * @param list<array{row_index?: int, cells?: list<string>}> $rows
     * @param array<string, mixed> $colMap
     * @param array<string, mixed> $parsingRules
     * @param array<string, mixed> $knownNormalizedMap nycklar = normaliserad raw_type som redan är känd
     * @return list<array<string, mixed>>
     */
    public static function buildStatisticalProfiles(
        array $rows,
        array $colMap,
        array $parsingRules,
        array $knownNormalizedMap,
        ?string $institutionHint = null,
        int $headerRowIndex = 0
    ): array {
        $headers = ImportProfileMatcher::extractHeadersAtRow($rows, $headerRowIndex);
        $colIdxByName = [];
        foreach ($headers as $idx => $h) {
            if ($h !== '' && !isset($colIdxByName[$h])) {
                $colIdxByName[$h] = $idx;
            }
            $norm = BankRowNormalizer::normalizeHeader($h);
            if ($norm !== '' && !isset($colIdxByName['__norm:' . $norm])) {
                $colIdxByName['__norm:' . $norm] = $idx;
            }
        }

        $resolveIdx = static function (array $keys) use ($colMap, $colIdxByName): ?int {
            foreach ($keys as $k) {
                if (!isset($colMap[$k])) {
                    continue;
                }
                $target = $colMap[$k];
                if (is_int($target) && $target >= 0) {
                    return $target;
                }
                if (is_string($target) && trim($target) !== '') {
                    $t = trim(BankRowNormalizer::stripBom($target));
                    if (isset($colIdxByName[$t])) {
                        return $colIdxByName[$t];
                    }
                    $tn = BankRowNormalizer::normalizeHeader($t);
                    if (isset($colIdxByName['__norm:' . $tn])) {
                        return $colIdxByName['__norm:' . $tn];
                    }
                }
            }
            return null;
        };

        $typeIdx = $resolveIdx(['broker_type_raw', 'transaction_type', 'type']);
        if ($typeIdx === null) {
            return [];
        }
        $amtIdx = $resolveIdx(['amount_sek', 'amount', 'total_amount']);
        $qtyIdx = $resolveIdx(['quantity', 'units', 'volume', 'shares']);
        $isinIdx = $resolveIdx(['isin']);
        $priceIdx = $resolveIdx(['price_native', 'price']);
        $decimalSep = (($parsingRules['decimal_separator'] ?? ',') === '.') ? '.' : ',';
        $dataStartIdx = isset($parsingRules['data_start_row_index']) && is_numeric($parsingRules['data_start_row_index'])
            ? max($headerRowIndex + 1, (int) $parsingRules['data_start_row_index'])
            : ($headerRowIndex + 1);

        $safeInst = $institutionHint !== null ? mb_substr(trim(PiiScrubber::scrubString($institutionHint)), 0, 80) : null;
        if ($safeInst === '') {
            $safeInst = null;
        }

        $agg = [];
        $totalRows = count($rows);
        for ($i = $dataStartIdx; $i < $totalRows; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            $rawType = trim(BankRowNormalizer::stripBom((string) ($cells[$typeIdx] ?? '')));
            if ($rawType === '') {
                continue;
            }
            $norm = ImportPrimitiveRegistry::normalizeRawType($rawType);
            if ($norm === '' || isset($knownNormalizedMap[$norm])) {
                continue;
            }

            if (!isset($agg[$norm])) {
                $scrubbedSample = mb_substr(trim(PiiScrubber::scrubString($rawType)), 0, 120);
                $agg[$norm] = [
                    'raw_type'            => $scrubbedSample !== '' ? $scrubbedSample : $norm,
                    'raw_type_normalized' => $norm,
                    'row_count'           => 0,
                    'has_amount_count'    => 0,
                    'amt_pos'             => 0,
                    'amt_neg'             => 0,
                    'amt_zero'            => 0,
                    'has_qty_count'       => 0,
                    'qty_pos'             => 0,
                    'qty_neg'             => 0,
                    'qty_zero'            => 0,
                    'has_isin_count'      => 0,
                    'has_price_count'     => 0,
                ];
            }

            $agg[$norm]['row_count']++;

            if ($amtIdx !== null && array_key_exists($amtIdx, $cells)) {
                $amtVal = self::parseOptionalNumber((string) $cells[$amtIdx], $decimalSep, 2);
                if ($amtVal !== null) {
                    $cmp = DecimalMath::compare($amtVal, '0.00', 2);
                    if ($cmp !== 0) {
                        $agg[$norm]['has_amount_count']++;
                        if ($cmp > 0) {
                            $agg[$norm]['amt_pos']++;
                        } else {
                            $agg[$norm]['amt_neg']++;
                        }
                    } else {
                        $agg[$norm]['amt_zero']++;
                    }
                }
            }

            if ($qtyIdx !== null && array_key_exists($qtyIdx, $cells)) {
                $qtyVal = self::parseOptionalNumber((string) $cells[$qtyIdx], $decimalSep, 6);
                if ($qtyVal !== null) {
                    $cmp = DecimalMath::compare($qtyVal, '0.000000', 6);
                    if ($cmp !== 0) {
                        $agg[$norm]['has_qty_count']++;
                        if ($cmp > 0) {
                            $agg[$norm]['qty_pos']++;
                        } else {
                            $agg[$norm]['qty_neg']++;
                        }
                    } else {
                        $agg[$norm]['qty_zero']++;
                    }
                }
            }

            if ($isinIdx !== null && trim((string) ($cells[$isinIdx] ?? '')) !== '' && trim((string) ($cells[$isinIdx] ?? '')) !== '-') {
                $agg[$norm]['has_isin_count']++;
            }

            if ($priceIdx !== null && self::parseOptionalNumber((string) ($cells[$priceIdx] ?? ''), $decimalSep, 6) !== null) {
                $agg[$norm]['has_price_count']++;
            }
        }

        $profiles = [];
        foreach ($agg as $a) {
            $n = max(1, (int) $a['row_count']);
            $hasAmtPct = (int) round(($a['has_amount_count'] / $n) * 100);
            $hasQtyPct = (int) round(($a['has_qty_count'] / $n) * 100);
            $hasIsinPct = (int) round(($a['has_isin_count'] / $n) * 100);
            $hasPricePct = (int) round(($a['has_price_count'] / $n) * 100);

            $amtSign = self::computeSign($a['amt_pos'], $a['amt_neg']);
            $qtySign = self::computeSign($a['qty_pos'], $a['qty_neg']);

            $badgeParts = [];
            if ($hasQtyPct > 0 && $hasAmtPct === 0) {
                $badgeParts[] = 'Endast antal';
                $badgeParts[] = 'Inget belopp';
            } elseif ($hasAmtPct > 0 && $hasQtyPct === 0) {
                $badgeParts[] = $amtSign === 'negative' ? 'Negativt belopp' : ($amtSign === 'positive' ? 'Positivt belopp' : 'Har belopp');
                $badgeParts[] = 'Inget antal';
            } elseif ($hasAmtPct > 0 && $hasQtyPct > 0) {
                $badgeParts[] = $amtSign === 'negative' ? 'Neg. belopp' : ($amtSign === 'positive' ? 'Pos. belopp' : 'Belopp');
                $badgeParts[] = $qtySign === 'negative' ? 'Neg. antal' : ($qtySign === 'positive' ? 'Pos. antal' : 'Antal');
            } else {
                $badgeParts[] = 'Inget belopp/antal';
            }
            if ($hasIsinPct > 0) {
                $badgeParts[] = 'Har ISIN';
            }

            $profiles[] = [
                'raw_type'            => $a['raw_type'],
                'raw_type_normalized' => $a['raw_type_normalized'],
                'row_count'           => (int) $a['row_count'],
                'has_amount_pct'      => $hasAmtPct,
                'amount_sign'         => $amtSign,
                'has_quantity_pct'    => $hasQtyPct,
                'quantity_sign'       => $qtySign,
                'has_isin_pct'        => $hasIsinPct,
                'has_price_pct'       => $hasPricePct,
                'institution_hint'    => $safeInst,
                'pattern_badge'       => implode(' · ', $badgeParts),
            ];
        }

        usort($profiles, static fn (array $x, array $y): int => $y['row_count'] <=> $x['row_count']);
        return $profiles;
    }

    /**
     * Klassificerar okända transaktionstyper med MindStudio (om tillgängligt) och
     * deterministisk lokal svensk/engelsk heuristik-fallback.
     *
     * @param list<array<string, mixed>> $profiles
     * @return list<array<string, mixed>>
     */
    public static function classifyUnknownTypes(
        TenantContext $ctx,
        array $profiles,
        ?MindStudioClient $ai = null
    ): array {
        if ($profiles === []) {
            return [];
        }

        $aiSuggestionsByNorm = [];
        $client = $ai;
        if ($client !== null && $client->isConfigured()) {
            try {
                // Skicka enbart anonymiserad statistikprofil (0 kontonummer, 0 namn, 0 fritext)
                $cleanPayload = array_map(static fn (array $p): array => [
                    'raw_type'         => (string) $p['raw_type'],
                    'row_count'        => (int) $p['row_count'],
                    'has_amount_pct'   => (int) $p['has_amount_pct'],
                    'amount_sign'      => (string) $p['amount_sign'],
                    'has_quantity_pct' => (int) $p['has_quantity_pct'],
                    'quantity_sign'    => (string) $p['quantity_sign'],
                    'has_isin_pct'     => (int) $p['has_isin_pct'],
                    'has_price_pct'    => (int) $p['has_price_pct'],
                    'institution_hint' => $p['institution_hint'] ?? null,
                ], $profiles);

                $instHint = $profiles[0]['institution_hint'] ?? null;
                $aiRes = $client->classifyImportTypes(
                    $ctx,
                    $cleanPayload,
                    ImportPrimitiveRegistry::getUiOptions(),
                    is_string($instHint) ? $instHint : null
                );

                if (is_array($aiRes) && is_array($aiRes['classifications'] ?? null)) {
                    foreach ($aiRes['classifications'] as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $rawT = trim((string) ($item['raw_type'] ?? ''));
                        $norm = ImportPrimitiveRegistry::normalizeRawType($rawT);
                        $prim = ImportPrimitiveRegistry::toPrimitive((string) ($item['primitive_code'] ?? ''));
                        if ($norm === '' || $prim === null) {
                            continue;
                        }
                        $aiSuggestionsByNorm[$norm] = [
                            'primitive_code' => $prim,
                            'confidence'     => max(0, min(100, (int) ($item['confidence'] ?? 80))),
                            'ai_reason'      => mb_substr(trim(PiiScrubber::scrubString((string) ($item['reason'] ?? 'AI-klassificering baserad på namn och kolumnmönster.'))), 0, 255),
                            'source'         => 'AI',
                        ];
                    }
                }
            } catch (\Throwable $e) {
                error_log('[MinEkonomi ImportTypeClassifier] AI-fallback till lokal heuristik: ' . $e->getMessage());
            }
        }

        $out = [];
        foreach ($profiles as $p) {
            $norm = (string) $p['raw_type_normalized'];
            if (isset($aiSuggestionsByNorm[$norm])) {
                $sug = $aiSuggestionsByNorm[$norm];
            } else {
                $sug = self::classifyLocally($p);
            }

            $out[] = [
                'raw_type'            => (string) $p['raw_type'],
                'raw_type_normalized' => $norm,
                'row_count'           => (int) $p['row_count'],
                'pattern_badge'       => (string) $p['pattern_badge'],
                'stats'               => [
                    'has_amount_pct'   => (int) $p['has_amount_pct'],
                    'amount_sign'      => (string) $p['amount_sign'],
                    'has_quantity_pct' => (int) $p['has_quantity_pct'],
                    'quantity_sign'    => (string) $p['quantity_sign'],
                    'has_isin_pct'     => (int) $p['has_isin_pct'],
                    'has_price_pct'    => (int) $p['has_price_pct'],
                ],
                'suggested_primitive' => $sug['primitive_code'],
                'confidence'          => (int) $sug['confidence'],
                'ai_reason'           => (string) $sug['ai_reason'],
                'source'              => (string) $sug['source'],
            ];
        }

        return $out;
    }

    /**
     * Deterministisk lokal svensk/engelsk heuristik-klassificerare.
     *
     * @param array<string, mixed> $p
     * @return array{primitive_code: string, confidence: int, ai_reason: string, source: string}
     */
    public static function classifyLocally(array $p): array
    {
        $norm = (string) ($p['raw_type_normalized'] ?? '');
        $hasAmt = (int) ($p['has_amount_pct'] ?? 0);
        $amtSign = (string) ($p['amount_sign'] ?? 'none');
        $hasQty = (int) ($p['has_quantity_pct'] ?? 0);
        $qtySign = (string) ($p['quantity_sign'] ?? 'none');
        $hasIsin = (int) ($p['has_isin_pct'] ?? 0);

        // 1. Informations-/sammanfattningsrader (eller saknar både belopp och antal)
        if (preg_match('/\b(info|meddelande|notis|summa|totalt|total|saldo|rubrik|note|comment|message)\b/iu', $norm) === 1
            || ($hasAmt === 0 && $hasQty === 0)
        ) {
            return [
                'primitive_code' => 'IGNORE_INFO_ROW',
                'confidence'     => ($hasAmt === 0 && $hasQty === 0) ? 94 : 88,
                'ai_reason'      => 'Saknar belopp/antal eller ser ut som en informationsrad som kan hoppas över.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 2. Skatter, källskatt, avgifter och skuldränta (kontrolleras FÖRE utdelning så "UTD. KÄLLSKATT" blir EXPENSE_OR_TAX!)
        if (preg_match('/(källskatt|skatt|withholding|tax|avgift|fee|courtage|utlåningsränta|kreditränta|skuldränta|commission)/iu', $norm) === 1) {
            if (str_contains($norm, 'återbetalning') || str_contains($norm, 'refund')) {
                return [
                    'primitive_code' => 'INCOME_CASH',
                    'confidence'     => 93,
                    'ai_reason'      => 'Återbetalning av skatt ger positivt kassaflöde utan att ändra antal andelar.',
                    'source'         => 'HEURISTIC',
                ];
            }
            return [
                'primitive_code' => 'EXPENSE_OR_TAX',
                'confidence'     => 94,
                'ai_reason'      => 'Mönstret tyder på skatt, avgift eller skuldränta (ändrar aldrig antal andelar).',
                'source'         => 'HEURISTIC',
            ];
        }

        // 3. Köp av värdepapper
        if (preg_match('/\b(köp|köpt|buy|purchase|acquired)\b/iu', $norm) === 1
            || (str_contains($norm, 'teckn') && !str_contains($norm, 'likvid') && !str_contains($norm, 'inlägg') && $hasQty > 0 && $amtSign === 'negative')
        ) {
            return [
                'primitive_code' => 'TRADE_BUY',
                'confidence'     => ($amtSign === 'negative' && $qtySign === 'positive') ? 96 : 86,
                'ai_reason'      => 'Nyckelord och/eller kolumnmönster (negativt belopp + positivt antal) tyder på köp.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 4. Sälj av värdepapper
        if (preg_match('/\b(sälj|sålt|sell|sale|avyttr|disposal)\b/iu', $norm) === 1
            || (str_contains($norm, 'avslut') && $amtSign === 'positive' && $qtySign === 'negative')
        ) {
            return [
                'primitive_code' => 'TRADE_SELL',
                'confidence'     => ($amtSign === 'positive' && $qtySign === 'negative') ? 96 : 86,
                'ai_reason'      => 'Nyckelord och/eller kolumnmönster (positivt belopp + negativt antal) tyder på sälj.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 5. Betalningsben för emission / teckning (COST_ADJUST_ONLY)
        if (str_contains($norm, 'likvid') && $hasIsin > 0 && $amtSign === 'negative') {
            return [
                'primitive_code' => 'COST_ADJUST_ONLY',
                'confidence'     => 90,
                'ai_reason'      => 'Betalningsben mot värdepapper (ISIN) — bokför kostnad utan att dubbelräkna antal.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 6. Värdepappershändelser utan belopp eller omvandling/byte/split/inlösen/inlägg
        if (preg_match('/(omvandling|byte|split|inlösen|emission|inlägg|inbokning|sakutdelning|utdelning värdepapper|tilldelning|allotment|merger|fusion|spinoff|avknoppning|värdepappers)/iu', $norm) === 1
            || ($hasAmt === 0 && $hasQty > 0 && $hasIsin > 0)
        ) {
            return [
                'primitive_code' => 'SECURITY_QTY_ADJUST',
                'confidence'     => ($hasAmt === 0 && $hasQty > 0) ? 95 : 87,
                'ai_reason'      => 'Endast värdepappersantal justeras (belopp valfritt) — passar för byte, omvandling, split eller emission.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 7. Utdelning, ränta eller aktielån
        if (preg_match('/(utdeln|utd\.|dividend|ränta|interest|aktielån|coupon|kupong|återbetalning)/iu', $norm) === 1) {
            if ($amtSign === 'negative') {
                return [
                    'primitive_code' => 'EXPENSE_OR_TAX',
                    'confidence'     => 84,
                    'ai_reason'      => 'Negativt kassaflöde kopplat till utdelning/ränta — tolkas som skatt eller kostnad.',
                    'source'         => 'HEURISTIC',
                ];
            }
            return [
                'primitive_code' => 'INCOME_CASH',
                'confidence'     => 92,
                'ai_reason'      => 'Kontantutdelning, ränta eller aktielån — ändrar aldrig antal andelar.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 8. Intern överföring
        if (preg_match('/(överföring|transfer|intern|swish mellan)/iu', $norm) === 1) {
            return [
                'primitive_code' => 'INTERNAL_TRANSFER',
                'confidence'     => 88,
                'ai_reason'      => 'Ser ut som en intern överföring mellan konton.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 9. Insättning / Uttag
        if (preg_match('/(insättning|deposit|flytt in|flytt från|inbetalning)/iu', $norm) === 1) {
            return [
                'primitive_code' => 'CASH_DEPOSIT',
                'confidence'     => 90,
                'ai_reason'      => 'Kapitalinsättning eller flytt in till kontot.',
                'source'         => 'HEURISTIC',
            ];
        }
        if (preg_match('/(uttag|withdrawal|utbetalning)/iu', $norm) === 1) {
            return [
                'primitive_code' => 'CASH_WITHDRAWAL',
                'confidence'     => 88,
                'ai_reason'      => 'Uttag eller kontantutbetalning från kontot.',
                'source'         => 'HEURISTIC',
            ];
        }

        // 10. Ren struktur-fallback när inga nyckelord matchar
        if ($hasAmt > 0 && $hasQty === 0) {
            if ($amtSign === 'positive') {
                return [
                    'primitive_code' => 'INCOME_CASH',
                    'confidence'     => 72,
                    'ai_reason'      => 'Enbart positivt belopp utan antal — kontrollera om det är intäkt/utdelning eller insättning.',
                    'source'         => 'HEURISTIC',
                ];
            }
            if ($amtSign === 'negative') {
                return [
                    'primitive_code' => 'EXPENSE_OR_TAX',
                    'confidence'     => 72,
                    'ai_reason'      => 'Enbart negativt belopp utan antal — kontrollera om det är skatt/avgift eller uttag.',
                    'source'         => 'HEURISTIC',
                ];
            }
        }
        if ($hasQty > 0 && $hasAmt === 0) {
            return [
                'primitive_code' => 'SECURITY_QTY_ADJUST',
                'confidence'     => 76,
                'ai_reason'      => 'Innehåller enbart antal utan belopp — föreslår värdepappershändelse.',
                'source'         => 'HEURISTIC',
            ];
        }

        return [
            'primitive_code' => $amtSign === 'negative' ? 'EXPENSE_OR_TAX' : 'INCOME_CASH',
            'confidence'     => 60,
            'ai_reason'      => 'Okänt typnamn — granska och välj rätt bokföringsprimitiv manuellt.',
            'source'         => 'HEURISTIC',
        ];
    }

    private static function computeSign(int $pos, int $neg): string
    {
        if ($pos > 0 && $neg === 0) {
            return 'positive';
        }
        if ($neg > 0 && $pos === 0) {
            return 'negative';
        }
        if ($pos > 0 && $neg > 0) {
            return 'mixed';
        }
        return 'none';
    }

    private static function parseOptionalNumber(string $raw, string $decimalSep, int $scale): ?string
    {
        $val = trim(BankRowNormalizer::stripBom($raw));
        if ($val === '' || $val === '-') {
            return null;
        }
        $val = str_replace("\u{2013}", '-', $val);
        $val = preg_replace('/\s*(?:SEK|kr|USD|EUR|NOK|DKK|GBP)\s*$/iu', '', $val) ?? $val;
        $val = trim($val);
        if ($val === '' || $val === '-') {
            return null;
        }
        try {
            return DecimalMath::normalize($val, $scale);
        } catch (\Throwable) {
            if ($decimalSep === '.') {
                try {
                    return DecimalMath::normalize(str_replace(',', '', $val), $scale);
                } catch (\Throwable) {
                    return null;
                }
            }
            return null;
        }
    }
}
