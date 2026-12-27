<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;

/**
 * Central sanningskälla för den primitiv-baserade, självlärande och bankoberoende
 * importmotorn i Min Ekonomi (v2.4.0, Zero AI Math).
 *
 * Definierar 10 fasta bokföringsprimitiver som alla mäklare och banker mappas mot,
 * samt 4-nivås uppslag/lagring i `import_type_mappings`.
 */
final class ImportPrimitiveRegistry
{
    /** @var array<string, array<string, mixed>> */
    public const PRIMITIVES = [
        'TRADE_BUY' => [
            'code'                         => 'TRADE_BUY',
            'label'                        => 'Köp av värdepapper',
            'description'                  => 'Kassa −, antal +, uppdaterar GAV. Kräver belopp, antal och ISIN/namn. FX-spärr för utländsk valuta.',
            'requires_amount'              => true,
            'requires_quantity'            => true,
            'requires_security'            => true,
            'allows_empty_description'     => false,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => true,
            'is_ignored'                   => false,
            'affects_quantity'             => true,
            'affects_cost_basis'           => true,
            'affects_cash'                 => true,
        ],
        'TRADE_SELL' => [
            'code'                         => 'TRADE_SELL',
            'label'                        => 'Sälj av värdepapper',
            'description'                  => 'Kassa +, antal −, beräknar realiserat resultat. Kräver belopp, antal och ISIN/namn. FX-spärr för utländsk valuta.',
            'requires_amount'              => true,
            'requires_quantity'            => true,
            'requires_security'            => true,
            'allows_empty_description'     => false,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => true,
            'is_ignored'                   => false,
            'affects_quantity'             => true,
            'affects_cost_basis'           => true,
            'affects_cash'                 => true,
        ],
        'INCOME_CASH' => [
            'code'                         => 'INCOME_CASH',
            'label'                        => 'Utdelning, ränta eller aktielån',
            'description'                  => 'Kassa +, ändrar aldrig antal andelar (även om antal står i filen). Kräver belopp; tom beskrivning tillåts.',
            'requires_amount'              => true,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => false,
            'affects_cost_basis'           => false,
            'affects_cash'                 => true,
        ],
        'EXPENSE_OR_TAX' => [
            'code'                         => 'EXPENSE_OR_TAX',
            'label'                        => 'Skatt, avgift eller skuldränta',
            'description'                  => 'Kassa −, ändrar aldrig antal andelar (även om antal står i filen). Kräver belopp; tom beskrivning tillåts.',
            'requires_amount'              => true,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => false,
            'affects_cost_basis'           => false,
            'affects_cash'                 => true,
        ],
        'CASH_DEPOSIT' => [
            'code'                         => 'CASH_DEPOSIT',
            'label'                        => 'Insättning eller kapitalflytt in',
            'description'                  => 'Kassa +, antal oförändrat (inkl. flytt från annat bolag). Kräver belopp.',
            'requires_amount'              => true,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => false,
            'affects_cost_basis'           => false,
            'affects_cash'                 => true,
        ],
        'CASH_WITHDRAWAL' => [
            'code'                         => 'CASH_WITHDRAWAL',
            'label'                        => 'Uttag',
            'description'                  => 'Kassa −, antal oförändrat. Kräver belopp.',
            'requires_amount'              => true,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => false,
            'affects_cost_basis'           => false,
            'affects_cash'                 => true,
        ],
        'INTERNAL_TRANSFER' => [
            'code'                         => 'INTERNAL_TRANSFER',
            'label'                        => 'Intern överföring',
            'description'                  => 'Påverkar kassa (om belopp != 0) och/eller antal (om antal != 0) utan att räknas som extern insättning/avkastning.',
            'requires_amount'              => false,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> true,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => true,
            'affects_cost_basis'           => false,
            'affects_cash'                 => true,
        ],
        'SECURITY_QTY_ADJUST' => [
            'code'                         => 'SECURITY_QTY_ADJUST',
            'label'                        => 'Värdepappershändelse: Byte, Split, Inlösen, Sakutdelning, Inbokning',
            'description'                  => 'Justerar antal (+ eller −) för ISIN/namn. Belopp är valfritt (sätts till 0,00 kr om tomt). Ingen FX-spärr.',
            'requires_amount'              => false,
            'requires_quantity'            => true,
            'requires_security'            => true,
            'allows_empty_description'     => false,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => true,
            'affects_cost_basis'           => false,
            'affects_cash'                 => false,
        ],
        'COST_ADJUST_ONLY' => [
            'code'                         => 'COST_ADJUST_ONLY',
            'label'                        => 'Betalning / anskaffningsjustering utan dubbelräknat antal (t.ex. Teckning likvid)',
            'description'                  => 'Bokför kassaflöde och ökar anskaffningsvärde (GAV) utan att dubbelräkna aktieantal.',
            'requires_amount'              => true,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => false,
            'affects_quantity'             => false,
            'affects_cost_basis'           => true,
            'affects_cash'                 => true,
        ],
        'IGNORE_INFO_ROW' => [
            'code'                         => 'IGNORE_INFO_ROW',
            'label'                        => 'Ignorera informations- eller sammanfattningsrad',
            'description'                  => 'Hoppas över rent utan karantän och utan att sänka giltighetsprocenten.',
            'requires_amount'              => false,
            'requires_quantity'            => false,
            'requires_security'            => false,
            'allows_empty_description'     => true,
            'requires_any_of_amount_or_qty'=> false,
            'enforces_fx_quarantine'       => false,
            'is_ignored'                   => true,
            'affects_quantity'             => false,
            'affects_cost_basis'           => false,
            'affects_cash'                 => false,
        ],
    ];

    /** @var array<string, string> Mapping från äldre canonical_behavior_code -> primitiv */
    private const LEGACY_TO_PRIMITIVE = [
        'BUY'                      => 'TRADE_BUY',
        'SELL'                     => 'TRADE_SELL',
        'DIVIDEND'                 => 'INCOME_CASH',
        'LENDING_INTEREST'         => 'INCOME_CASH',
        'INTEREST_INCOME'          => 'INCOME_CASH',
        'FOREIGN_TAX_REFUND'       => 'INCOME_CASH',
        'TAX_REFUND'               => 'INCOME_CASH',
        'WITHHOLDING_TAX_REFUND'   => 'INCOME_CASH',
        'REDEMPTION_CASH'          => 'INCOME_CASH',
        'WITHHOLDING_TAX'          => 'EXPENSE_OR_TAX',
        'FOREIGN_TAX_CHARGE'       => 'EXPENSE_OR_TAX',
        'PRELIMINARY_TAX'          => 'EXPENSE_OR_TAX',
        'ACCOUNT_TAX'              => 'EXPENSE_OR_TAX',
        'MARGIN_INTEREST'          => 'EXPENSE_OR_TAX',
        'TAX'                      => 'EXPENSE_OR_TAX',
        'FEE'                      => 'EXPENSE_OR_TAX',
        'OTHER_FEE_OR_ADJUSTMENT'  => 'EXPENSE_OR_TAX',
        'CASH_DEPOSIT'             => 'CASH_DEPOSIT',
        'CASH_WITHDRAWAL'          => 'CASH_WITHDRAWAL',
        'INTERNAL_TRANSFER'        => 'INTERNAL_TRANSFER',
        'SECURITY_QTY_ADJUST'      => 'SECURITY_QTY_ADJUST',
        'SECURITY_TRANSFER'        => 'SECURITY_QTY_ADJUST',
        'SECURITY_TRANSFER_IN'     => 'SECURITY_QTY_ADJUST',
        'SECURITY_TRANSFER_OUT'    => 'SECURITY_QTY_ADJUST',
        'SECURITY_CONVERSION'      => 'SECURITY_QTY_ADJUST',
        'SPLIT'                    => 'SECURITY_QTY_ADJUST',
        'REVERSE_SPLIT'            => 'SECURITY_QTY_ADJUST',
        'REDEMPTION'               => 'SECURITY_QTY_ADJUST',
        'REDEMPTION_EXPIRATION'    => 'SECURITY_QTY_ADJUST',
        'RIGHTS_ISSUE'             => 'SECURITY_QTY_ADJUST',
        'RIGHTS_ALLOTMENT'         => 'SECURITY_QTY_ADJUST',
        'RIGHTS_EXERCISE_OUT'      => 'SECURITY_QTY_ADJUST',
        'SUBSCRIPTION_DELIVERY_IN' => 'SECURITY_QTY_ADJUST',
        'STOCK_DIVIDEND_IN_KIND'   => 'SECURITY_QTY_ADJUST',
        'SPINOFF'                  => 'SECURITY_QTY_ADJUST',
        'MERGER'                   => 'SECURITY_QTY_ADJUST',
        'NAME_OR_ISIN_CHANGE'      => 'SECURITY_QTY_ADJUST',
        'FUND_SWITCH'              => 'SECURITY_QTY_ADJUST',
        'COST_ADJUST_ONLY'         => 'COST_ADJUST_ONLY',
        'SUBSCRIPTION_PAYMENT_CASH'=> 'COST_ADJUST_ONLY',
        'SUBSCRIPTION'             => 'COST_ADJUST_ONLY',
        'IGNORE_INFO_ROW'          => 'IGNORE_INFO_ROW',
    ];

    /** @var array<string, array{sample: string, primitive: string, reason: string}> */
    private const GLOBAL_SEED_MAP = [
        // 31 historiska Avanza-typer
        'köp'                              => ['sample' => 'Köp',                              'primitive' => 'TRADE_BUY',           'reason' => 'Standardmappning (Avanza/svenska): köp av värdepapper'],
        'sälj'                             => ['sample' => 'Sälj',                             'primitive' => 'TRADE_SELL',          'reason' => 'Standardmappning (Avanza/svenska): sälj av värdepapper'],
        'insättning'                       => ['sample' => 'Insättning',                       'primitive' => 'CASH_DEPOSIT',        'reason' => 'Standardmappning: likvidinsättning till konto'],
        'uttag'                            => ['sample' => 'Uttag',                            'primitive' => 'CASH_WITHDRAWAL',     'reason' => 'Standardmappning: likviduttag från konto'],
        'utdelning'                        => ['sample' => 'Utdelning',                        'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning: kontantutdelning (ändrar ej antal)'],
        'utbetalning aktielån'             => ['sample' => 'Utbetalning aktielån',             'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning: ersättning för aktieutlåning'],
        'inlåningsränta'                   => ['sample' => 'Inlåningsränta',                   'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning: ränteintäkt på likvida medel'],
        'utlåningsränta'                   => ['sample' => 'Utlåningsränta',                   'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: skuldränta / avgift'],
        'ränta'                            => ['sample' => 'Ränta',                            'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning: ränteintäkt'],
        'avkastningsskatt'                 => ['sample' => 'Avkastningsskatt',                 'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: schablon-/avkastningsskatt'],
        'utländsk källskatt'               => ['sample' => 'Utländsk källskatt',               'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: utländsk källskatt på utdelning'],
        'preliminärskatt'                 => ['sample' => 'Preliminärskatt',                 'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: preliminärskatt'],
        'preliminärskatt kapitalränta'    => ['sample' => 'Preliminärskatt kapitalränta',    'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: preliminärskatt på kapitalränta'],
        'preliminärskatt utdelning'       => ['sample' => 'Preliminärskatt utdelning',       'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: preliminärskatt på utdelning (ändrar ej antal)'],
        'prelskatt utdelning'              => ['sample' => 'Prelskatt utdelning',              'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning: preliminärskatt på utdelning (kortform)'],
        'återbetalning utländsk källskatt' => ['sample' => 'Återbetalning utländsk källskatt', 'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning: återbetald källskatt'],
        'flytt från annat pensionsbolag'   => ['sample' => 'Flytt från annat pensionsbolag',   'primitive' => 'CASH_DEPOSIT',        'reason' => 'Standardmappning: kapitalflytt in'],
        'överföring'                       => ['sample' => 'Överföring',                       'primitive' => 'INTERNAL_TRANSFER',   'reason' => 'Standardmappning: intern överföring'],
        'byte'                             => ['sample' => 'Byte',                             'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: värdepappersbyte / ISIN-byte'],
        'byte värdepapper'                 => ['sample' => 'Byte värdepapper',                 'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: byte av värdepapper / ISIN'],
        'inlösen'                          => ['sample' => 'Inlösen',                          'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: inlösen eller förfall'],
        'nyemission'                       => ['sample' => 'Nyemission',                       'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: tilldelning/inlägg i nyemission'],
        'teckning likvid'                  => ['sample' => 'Teckning likvid',                  'primitive' => 'COST_ADJUST_ONLY',    'reason' => 'Standardmappning: betalningsben vid teckning (ej dubbelräknat antal)'],
        'teckning inlägg'                  => ['sample' => 'Teckning inlägg',                  'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: inläggning av tecknade andelar'],
        'teckning rätter'                  => ['sample' => 'Teckning rätter',                  'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: teckning med teckningsrätter'],
        'tilldelning nyemission'           => ['sample' => 'Tilldelning nyemission',           'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: tilldelning i nyemission'],
        'utdelning värdepapper'            => ['sample' => 'Utdelning värdepapper',            'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: sakutdelning av värdepapper'],
        'värdepappersinsättning'           => ['sample' => 'Värdepappersinsättning',           'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: inkommande värdepappersflytt'],
        'värdepappersuttag'                => ['sample' => 'Värdepappersuttag',                'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: utgående värdepappersflytt'],
        'inbokning'                        => ['sample' => 'Inbokning',                        'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning: inbokning av värdepapper'],
        'övrigt'                           => ['sample' => 'Övrigt',                           'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning (polymorf): värdepappershändelse eller kassaflöde beroende på radens belopp/antal'],
        // 13 Nordnet / svenska / engelska standardtermer
        'köpt'                             => ['sample' => 'KÖPT',                             'primitive' => 'TRADE_BUY',           'reason' => 'Standardmappning (Nordnet): köp av värdepapper'],
        'sålt'                             => ['sample' => 'SÅLT',                             'primitive' => 'TRADE_SELL',          'reason' => 'Standardmappning (Nordnet): sälj av värdepapper'],
        'omvandling inlägg'                => ['sample' => 'OMVANDLING INLÄGG',                'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning (Nordnet): inlägg vid bolagshändelse'],
        'omvandling uttag'                 => ['sample' => 'OMVANDLING UTTAG',                 'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning (Nordnet): uttag vid bolagshändelse'],
        'buy'                              => ['sample' => 'BUY',                              'primitive' => 'TRADE_BUY',           'reason' => 'Standardmappning (EN): köp av värdepapper'],
        'sell'                             => ['sample' => 'SELL',                             'primitive' => 'TRADE_SELL',          'reason' => 'Standardmappning (EN): sälj av värdepapper'],
        'dividend'                         => ['sample' => 'DIVIDEND',                         'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning (EN): kontantutdelning'],
        'withholding tax'                  => ['sample' => 'WITHHOLDING TAX',                  'primitive' => 'EXPENSE_OR_TAX',      'reason' => 'Standardmappning (EN): källskatt'],
        'deposit'                          => ['sample' => 'DEPOSIT',                          'primitive' => 'CASH_DEPOSIT',        'reason' => 'Standardmappning (EN): insättning'],
        'withdrawal'                       => ['sample' => 'WITHDRAWAL',                       'primitive' => 'CASH_WITHDRAWAL',     'reason' => 'Standardmappning (EN): uttag'],
        'interest'                         => ['sample' => 'INTEREST',                         'primitive' => 'INCOME_CASH',         'reason' => 'Standardmappning (EN): ränteintäkt'],
        'split'                            => ['sample' => 'SPLIT',                            'primitive' => 'SECURITY_QTY_ADJUST', 'reason' => 'Standardmappning (EN): aktiesplit'],
        'transfer'                         => ['sample' => 'TRANSFER',                         'primitive' => 'INTERNAL_TRANSFER',   'reason' => 'Standardmappning (EN): intern överföring'],
    ];

    /** @var list<string> Slasktyper vars innebörd avgörs per rad av belopp, antal och ISIN */
    public const POLYMORPHIC_RAW_TYPES = [
        'övrigt',
        'other',
        'diverse',
        'misc',
        'övrig transaktion',
    ];

    public static function normalizeRawType(string $rawType): string
    {
        $clean = trim($rawType);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        return mb_substr(mb_strtolower($clean, 'UTF-8'), 0, 120);
    }

    public static function isPolymorphicRawType(string $rawType): bool
    {
        $norm = self::normalizeRawType($rawType);
        return $norm !== '' && in_array($norm, self::POLYMORPHIC_RAW_TYPES, true);
    }

    /**
     * Rad-smart (polymorf) resolver för slasktyper (`övrigt`, `other`, `diverse`, `misc`,
     * `övrig transaktion`) samt för kända typer där belopp saknas men giltigt Antal + ISIN finns.
     *
     * @param array<string, mixed> $row
     */
    public static function resolveRowPrimitive(
        ?string $basePrimitive,
        string $rawType,
        array $row,
        bool $hasPairedZeroDelivery = false,
        bool $deduplicatePairedActive = true
    ): ?string {
        $amtRaw = $row['amount_sek'] ?? null;
        $hasAmount = false;
        $amtCmp = 0;
        if ($amtRaw !== null && trim((string) $amtRaw) !== '') {
            try {
                $amtNorm = DecimalMath::normalize((string) $amtRaw, 2);
                $hasAmount = true;
                $amtCmp = DecimalMath::compare($amtNorm, '0.00', 2);
            } catch (\Throwable) {
                $hasAmount = false;
                $amtCmp = 0;
            }
        }

        $qtyRaw = $row['quantity'] ?? null;
        $qtyCmp = 0;
        if ($qtyRaw !== null && trim((string) $qtyRaw) !== '') {
            try {
                $qtyNorm = DecimalMath::normalize((string) $qtyRaw, 6);
                $qtyCmp = DecimalMath::compare($qtyNorm, '0.000000', 6);
            } catch (\Throwable) {
                $qtyCmp = 0;
            }
        }

        $isin = trim((string) ($row['isin'] ?? ''));

        // Fall A: Polymorfa slasktyper (övrigt, other, diverse, misc, övrig transaktion)
        if (self::isPolymorphicRawType($rawType)) {
            if ($basePrimitive === 'IGNORE_INFO_ROW') {
                return 'IGNORE_INFO_ROW';
            }

            // 1. Har Antal != 0 och tomt/0 Belopp -> SECURITY_QTY_ADJUST
            if ($qtyCmp !== 0 && (!$hasAmount || $amtCmp === 0)) {
                return 'SECURITY_QTY_ADJUST';
            }

            // 2. Har Antal != 0 och Belopp != 0
            if ($qtyCmp !== 0 && $hasAmount && $amtCmp !== 0) {
                if ($qtyCmp > 0 && $amtCmp < 0) {
                    if ($hasPairedZeroDelivery && $deduplicatePairedActive) {
                        return 'COST_ADJUST_ONLY';
                    }
                    return 'TRADE_BUY';
                }
                if ($qtyCmp < 0 && $amtCmp > 0) {
                    return 'TRADE_SELL';
                }
                return 'SECURITY_QTY_ADJUST';
            }

            // 3. Har Belopp != 0 och tomt/0 Antal -> INCOME_CASH (+) / EXPENSE_OR_TAX (−)
            if ($hasAmount && $amtCmp !== 0) {
                return $amtCmp > 0 ? 'INCOME_CASH' : 'EXPENSE_OR_TAX';
            }

            return $basePrimitive ?? 'SECURITY_QTY_ADJUST';
        }

        // Fall B: Icke-polymorf känd typ som saknar belopp men har giltigt Antal != 0 + ISIN
        // (Rör aldrig okända typer där $basePrimitive === null så Transaktionstyper-steget triggas.)
        if (
            $basePrimitive !== null
            && !in_array($basePrimitive, ['IGNORE_INFO_ROW', 'INTERNAL_TRANSFER', 'SECURITY_QTY_ADJUST'], true)
            && (!$hasAmount || $amtCmp === 0)
            && $qtyCmp !== 0
            && $isin !== ''
        ) {
            return 'SECURITY_QTY_ADJUST';
        }

        return $basePrimitive;
    }

    public static function isValidPrimitive(string $code): bool
    {
        return isset(self::PRIMITIVES[strtoupper(trim($code))]);
    }

    /**
     * @return list<array{code: string, label: string, description: string}>
     */
    public static function getUiOptions(): array
    {
        $out = [];
        foreach (self::PRIMITIVES as $meta) {
            $out[] = [
                'code'        => (string) $meta['code'],
                'label'       => (string) $meta['label'],
                'description' => (string) $meta['description'],
            ];
        }
        return $out;
    }

    /**
     * Översätter valfri primitivkod eller äldre `canonical_behavior_code` till en av de 10 primitiverna.
     */
    public static function toPrimitive(string $codeOrPrimitive): ?string
    {
        $upper = strtoupper(trim($codeOrPrimitive));
        if ($upper === '') {
            return null;
        }
        if (isset(self::PRIMITIVES[$upper])) {
            return $upper;
        }
        return self::LEGACY_TO_PRIMITIVE[$upper] ?? null;
    }

    /**
     * Översätter primitiv + valfri råtyp till bakåtkompatibel DB `canonical_behavior_code`
     * för `investment_transactions` (bevarar nyanser som WITHHOLDING_TAX, LENDING_INTEREST,
     * FOREIGN_TAX_REFUND, STOCK_DIVIDEND_IN_KIND, SECURITY_TRANSFER etc.).
     */
    public static function toDbBehaviorCode(string $primitiveCode, ?string $rawType = null): string
    {
        $prim = self::toPrimitive($primitiveCode) ?? strtoupper(trim($primitiveCode));
        $rawNorm = $rawType !== null ? self::normalizeRawType($rawType) : '';

        return match ($prim) {
            'TRADE_BUY'  => 'BUY',
            'TRADE_SELL' => 'SELL',
            'INCOME_CASH' => match (true) {
                str_contains($rawNorm, 'aktielån') => 'LENDING_INTEREST',
                str_contains($rawNorm, 'återbetalning') && str_contains($rawNorm, 'skatt') => 'FOREIGN_TAX_REFUND',
                str_contains($rawNorm, 'inlåningsränta') || $rawNorm === 'ränta' || $rawNorm === 'interest' => 'INTEREST_INCOME',
                default => 'DIVIDEND',
            },
            'EXPENSE_OR_TAX' => match (true) {
                str_contains($rawNorm, 'prelskatt utdelning') || str_contains($rawNorm, 'preliminärskatt utdelning') => 'WITHHOLDING_TAX',
                str_contains($rawNorm, 'källskatt') || str_contains($rawNorm, 'withholding') => 'WITHHOLDING_TAX',
                str_contains($rawNorm, 'avkastningsskatt') => 'ACCOUNT_TAX',
                str_contains($rawNorm, 'preliminärskatt') => 'PRELIMINARY_TAX',
                str_contains($rawNorm, 'utlåningsränta') || str_contains($rawNorm, 'kreditränta') => 'MARGIN_INTEREST',
                str_contains($rawNorm, 'övrigt') || str_contains($rawNorm, 'avgift') || str_contains($rawNorm, 'fee') => 'OTHER_FEE_OR_ADJUSTMENT',
                default => 'TAX',
            },
            'CASH_DEPOSIT'      => 'CASH_DEPOSIT',
            'CASH_WITHDRAWAL'   => 'CASH_WITHDRAWAL',
            'INTERNAL_TRANSFER' => 'INTERNAL_TRANSFER',
            'COST_ADJUST_ONLY'  => match (true) {
                str_contains($rawNorm, 'teckning likvid') => 'SUBSCRIPTION',
                default => 'COST_ADJUST_ONLY',
            },
            'SECURITY_QTY_ADJUST' => match (true) {
                str_contains($rawNorm, 'utdelning värdepapper') => 'STOCK_DIVIDEND_IN_KIND',
                str_contains($rawNorm, 'tilldelning nyemission') => 'RIGHTS_ALLOTMENT',
                str_contains($rawNorm, 'värdepappersinsättning') || str_contains($rawNorm, 'värdepappersuttag') || str_contains($rawNorm, 'värdepappersöverföring') => 'SECURITY_TRANSFER',
                str_contains($rawNorm, 'split') => str_contains($rawNorm, 'omvänd') ? 'REVERSE_SPLIT' : 'SPLIT',
                default => 'SECURITY_QTY_ADJUST',
            },
            'IGNORE_INFO_ROW' => 'IGNORE_INFO_ROW',
            default => 'OTHER_FEE_OR_ADJUSTMENT',
        };
    }

    /**
     * Enda sanningskällan för om `FX = 1.0`-karantänspärren ska gälla.
     * Enbart TRADE_BUY och TRADE_SELL får någonsin karantänsättas för saknad växelkurs!
     */
    public static function requiresFxQuarantine(string $primitiveOrDbCode): bool
    {
        $prim = self::toPrimitive($primitiveOrDbCode);
        if ($prim === null) {
            return false;
        }
        return !empty(self::PRIMITIVES[$prim]['enforces_fx_quarantine']);
    }

    /**
     * Returnerar true om primitivens beskrivningsfält får vara tomt (fallback till raw_type).
     */
    public static function allowsEmptyDescription(string $primitiveCode): bool
    {
        $prim = self::toPrimitive($primitiveCode);
        if ($prim === null) {
            return false;
        }
        return !empty(self::PRIMITIVES[$prim]['allows_empty_description']);
    }

    /**
     * Returnerar true om radens primitiv ska hoppas över rent utan karantän.
     */
    public static function isIgnoredPrimitive(string $primitiveCode): bool
    {
        $prim = self::toPrimitive($primitiveCode);
        if ($prim === null) {
            return false;
        }
        return !empty(self::PRIMITIVES[$prim]['is_ignored']);
    }

    /**
     * Primitiv-styrd radvalidering — den ENDA valideringen som används av både
     * `UniversalImportGate` (95 %-spärren) och `CanonicalImportDispatcher`.
     *
     * @param array<string, mixed> $row
     * @return array{valid: bool, ignore: bool, error: ?string}
     */
    public static function validateRow(string $primitiveCode, array $row): array
    {
        $prim = self::toPrimitive($primitiveCode);
        $txDate = trim((string) ($row['transaction_date'] ?? ''));
        $rawType = trim((string) ($row['broker_type_raw'] ?? ''));

        if ($txDate === '') {
            return ['valid' => false, 'ignore' => false, 'error' => 'Rad avvisades: saknar giltigt transaktionsdatum'];
        }
        if ($rawType === '') {
            return ['valid' => false, 'ignore' => false, 'error' => 'Rad avvisades: saknar transaktionstyp'];
        }
        if ($prim === null) {
            return [
                'valid'  => false,
                'ignore' => false,
                'error'  => sprintf('Okänd transaktionstyp "%s" — bekräfta mappning i steget Transaktionstyper.', $rawType),
            ];
        }

        $meta = self::PRIMITIVES[$prim];
        if (!empty($meta['is_ignored'])) {
            return ['valid' => true, 'ignore' => true, 'error' => null];
        }

        $amtRaw = $row['amount_sek'] ?? null;
        $hasAmount = $amtRaw !== null && trim((string) $amtRaw) !== '';
        $nonZeroAmount = false;
        if ($hasAmount) {
            try {
                $nonZeroAmount = DecimalMath::compare(DecimalMath::normalize((string) $amtRaw, 2), '0.00', 2) !== 0;
            } catch (\Throwable) {
                $hasAmount = false;
            }
        }

        $qtyRaw = $row['quantity'] ?? null;
        $nonZeroQty = false;
        if ($qtyRaw !== null && trim((string) $qtyRaw) !== '') {
            try {
                $nonZeroQty = DecimalMath::compare(DecimalMath::normalize((string) $qtyRaw, 6), '0.000000', 6) !== 0;
            } catch (\Throwable) {
                $nonZeroQty = false;
            }
        }

        $isin = trim((string) ($row['isin'] ?? ''));
        $instName = trim((string) ($row['instrument_name'] ?? ''));
        $hasSecurity = ($isin !== '' || $instName !== '');

        $missing = [];
        if (!empty($meta['requires_amount']) && !$hasAmount) {
            $missing[] = 'saknar giltigt belopp';
        }
        if (!empty($meta['requires_quantity']) && !$nonZeroQty) {
            $missing[] = 'saknar antal (st)';
        }
        if (!empty($meta['requires_security']) && !$hasSecurity) {
            $missing[] = 'saknar ISIN eller värdepappersnamn';
        }
        if (!empty($meta['requires_any_of_amount_or_qty']) && !$nonZeroAmount && !$nonZeroQty) {
            $missing[] = 'kräver antingen belopp eller antal';
        }

        if ($missing !== []) {
            return [
                'valid'  => false,
                'ignore' => false,
                'error'  => 'Rad avvisades (' . $meta['label'] . '): ' . implode(', ', $missing),
            ];
        }

        return ['valid' => true, 'ignore' => false, 'error' => null];
    }

    /**
     * @return array<string, array{sample: string, primitive: string, reason: string}>
     */
    public static function globalSeedMappings(): array
    {
        return self::GLOBAL_SEED_MAP;
    }

    public static function buildScopeKey(?int $familyId, ?int $profileId, string $rawTypeNormalized): string
    {
        $fPart = $familyId !== null && $familyId > 0 ? ('f' . $familyId) : 'global';
        $pPart = $profileId !== null && $profileId > 0 ? ('p' . $profileId) : 'any';
        $norm = self::normalizeRawType($rawTypeNormalized);
        return mb_substr($fPart . ':' . $pPart . ':' . $norm, 0, 191);
    }

    /**
     * 4-nivås uppslag (mest specifik vinner):
     *   1. familj + profil
     *   2. familj + generell (profile_id IS NULL)
     *   3. global + profil
     *   4. global + generell (profile_id IS NULL)
     *
     * Faller tillbaka till `GLOBAL_SEED_MAP` om tabellen `import_type_mappings` saknas i äldre SQLite-tester.
     *
     * @return array<string, array{primitive_code: string, source: string, priority: int, raw_type_sample: string, confidence: int, ai_reason: ?string}>
     */
    public static function loadResolvedMappings(PDO $pdo, int $familyId, ?int $profileId = null): array
    {
        $resolved = [];

        if (!CorporateActionEngine::hasTable($pdo, 'import_type_mappings')) {
            foreach (self::GLOBAL_SEED_MAP as $norm => $seed) {
                $resolved[$norm] = [
                    'primitive_code'  => $seed['primitive'],
                    'source'          => 'GLOBAL_SEED',
                    'priority'        => 4,
                    'raw_type_sample' => $seed['sample'],
                    'confidence'      => 100,
                    'ai_reason'       => $seed['reason'],
                ];
            }
            return $resolved;
        }

        // Om tabellen existerar men ännu är helt tom (t.ex. oseedad DB), fall tillbaka till in-memory seed
        $totalRowsInTable = (int) ($pdo->query('SELECT COUNT(*) FROM import_type_mappings')->fetchColumn() ?: 0);
        if ($totalRowsInTable === 0) {
            foreach (self::GLOBAL_SEED_MAP as $norm => $seed) {
                $resolved[$norm] = [
                    'primitive_code'  => $seed['primitive'],
                    'source'          => 'GLOBAL_SEED',
                    'priority'        => 4,
                    'raw_type_sample' => $seed['sample'],
                    'confidence'      => 100,
                    'ai_reason'       => $seed['reason'],
                ];
            }
            return $resolved;
        }

        // OBS: använd aldrig samma namngivna PDO-parameter mer än en gång (ATTR_EMULATE_PREPARES => false).
        if ($profileId !== null && $profileId > 0) {
            $stmt = $pdo->prepare(
                'SELECT family_id, profile_id, raw_type_normalized, raw_type_sample,
                        primitive_code, source, confidence, ai_reason
                 FROM import_type_mappings
                 WHERE (family_id = :fid1 AND profile_id = :pid1)
                    OR (family_id = :fid2 AND profile_id IS NULL)
                    OR (family_id IS NULL AND profile_id = :pid2)
                    OR (family_id IS NULL AND profile_id IS NULL)'
            );
            $stmt->execute([
                ':fid1' => $familyId,
                ':pid1' => $profileId,
                ':fid2' => $familyId,
                ':pid2' => $profileId,
            ]);
        } else {
            $stmt = $pdo->prepare(
                'SELECT family_id, profile_id, raw_type_normalized, raw_type_sample,
                        primitive_code, source, confidence, ai_reason
                 FROM import_type_mappings
                 WHERE (family_id = :fid1 AND profile_id IS NULL)
                    OR (family_id IS NULL AND profile_id IS NULL)'
            );
            $stmt->execute([':fid1' => $familyId]);
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $norm = self::normalizeRawType((string) ($r['raw_type_normalized'] ?? ''));
            $prim = self::toPrimitive((string) ($r['primitive_code'] ?? ''));
            if ($norm === '' || $prim === null) {
                continue;
            }
            $rowFid = $r['family_id'] !== null ? (int) $r['family_id'] : null;
            $rowPid = $r['profile_id'] !== null ? (int) $r['profile_id'] : null;

            $priority = match (true) {
                $rowFid !== null && $rowPid !== null => 1,
                $rowFid !== null && $rowPid === null => 2,
                $rowFid === null && $rowPid !== null => 3,
                default                              => 4,
            };

            if (!isset($resolved[$norm]) || $priority < $resolved[$norm]['priority']) {
                $resolved[$norm] = [
                    'primitive_code'  => $prim,
                    'source'          => (string) ($r['source'] ?? 'GLOBAL_SEED'),
                    'priority'        => $priority,
                    'raw_type_sample' => (string) ($r['raw_type_sample'] ?? $norm),
                    'confidence'      => (int) ($r['confidence'] ?? 100),
                    'ai_reason'       => $r['ai_reason'] !== null ? (string) $r['ai_reason'] : null,
                ];
            }
        }

        return $resolved;
    }

    /**
     * Sparar eller uppdaterar typmappningar idempotent via `scope_key`.
     * Vid `source === 'PROMOTED_GLOBAL'` skrivs befintliga `GLOBAL_SEED` eller `USER_MANUAL` aldrig över!
     *
     * @param list<array{raw_type_sample: string, primitive_code: string, source?: string, confidence?: int, ai_reason?: ?string}> $mappings
     * @return int Antal skapade/uppdaterade rader
     */
    public static function saveMappings(PDO $pdo, ?int $familyId, ?int $profileId, array $mappings): int
    {
        if ($mappings === [] || !CorporateActionEngine::hasTable($pdo, 'import_type_mappings')) {
            return 0;
        }

        $saved = 0;
        $chkStmt = $pdo->prepare('SELECT id, source FROM import_type_mappings WHERE scope_key = :sk LIMIT 1');
        $insStmt = $pdo->prepare(
            'INSERT INTO import_type_mappings (
                family_id, profile_id, scope_key, raw_type_normalized, raw_type_sample,
                primitive_code, source, confidence, ai_reason
             ) VALUES (
                :fid, :pid, :sk, :norm, :sample,
                :prim, :src, :conf, :reason
             )'
        );
        $updStmt = $pdo->prepare(
            'UPDATE import_type_mappings
             SET raw_type_sample = :sample,
                 primitive_code = :prim,
                 source = :src,
                 confidence = :conf,
                 ai_reason = :reason,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );

        $validSources = ['GLOBAL_SEED', 'AI_CONFIRMED', 'USER_MANUAL', 'PROMOTED_GLOBAL'];

        foreach ($mappings as $m) {
            if (!is_array($m)) {
                continue;
            }
            $sample = mb_substr(trim((string) ($m['raw_type_sample'] ?? $m['raw_type'] ?? '')), 0, 120);
            $norm = self::normalizeRawType($sample !== '' ? $sample : (string) ($m['raw_type_normalized'] ?? ''));
            $prim = self::toPrimitive((string) ($m['primitive_code'] ?? ''));
            if ($norm === '' || $prim === null) {
                continue;
            }

            $src = strtoupper(trim((string) ($m['source'] ?? 'USER_MANUAL')));
            if (!in_array($src, $validSources, true)) {
                $src = 'USER_MANUAL';
            }
            $conf = max(0, min(100, (int) ($m['confidence'] ?? 100)));
            $reason = isset($m['ai_reason']) && $m['ai_reason'] !== null
                ? mb_substr(trim((string) $m['ai_reason']), 0, 255)
                : null;

            $scopeKey = self::buildScopeKey($familyId, $profileId, $norm);
            $chkStmt->execute([':sk' => $scopeKey]);
            $existing = $chkStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($existing)) {
                $existingSrc = strtoupper((string) ($existing['source'] ?? ''));
                // Skydda manuellt verifierade globala regler och globala seed-regler vid automatisk befordran
                if ($src === 'PROMOTED_GLOBAL' && in_array($existingSrc, ['GLOBAL_SEED', 'USER_MANUAL'], true)) {
                    continue;
                }
                $updStmt->execute([
                    ':sample' => $sample !== '' ? $sample : $norm,
                    ':prim'   => $prim,
                    ':src'    => $src,
                    ':conf'   => $conf,
                    ':reason' => $reason,
                    ':id'     => (int) $existing['id'],
                ]);
                $saved++;
            } else {
                $insStmt->execute([
                    ':fid'    => ($familyId !== null && $familyId > 0) ? $familyId : null,
                    ':pid'    => ($profileId !== null && $profileId > 0) ? $profileId : null,
                    ':sk'     => $scopeKey,
                    ':norm'   => $norm,
                    ':sample' => $sample !== '' ? $sample : $norm,
                    ':prim'   => $prim,
                    ':src'    => $src,
                    ':conf'   => $conf,
                    ':reason' => $reason,
                ]);
                $saved++;
            }
        }

        return $saved;
    }

    /**
     * Hämtar anonymiserade typmappningar bundna till en specifik formatprofil (för System Admin).
     * Exponerar aldrig `family_id`, kontonummer eller personuppgifter.
     *
     * @return list<array{raw_type_normalized: string, raw_type_sample: string, primitive_code: string, primitive_label: string, source: string, confidence: int, ai_reason: ?string}>
     */
    public static function listForProfileAnonymized(PDO $pdo, int $profileId): array
    {
        if ($profileId <= 0 || !CorporateActionEngine::hasTable($pdo, 'import_type_mappings')) {
            return [];
        }

        $stmt = $pdo->prepare(
            'SELECT raw_type_normalized, raw_type_sample, primitive_code, source, confidence, ai_reason
             FROM import_type_mappings
             WHERE profile_id = :pid
             ORDER BY raw_type_sample ASC'
        );
        $stmt->execute([':pid' => $profileId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $prim = self::toPrimitive((string) ($r['primitive_code'] ?? '')) ?? 'EXPENSE_OR_TAX';
            $out[] = [
                'raw_type_normalized' => (string) $r['raw_type_normalized'],
                'raw_type_sample'     => (string) $r['raw_type_sample'],
                'primitive_code'      => $prim,
                'primitive_label'     => (string) (self::PRIMITIVES[$prim]['label'] ?? $prim),
                'source'              => (string) $r['source'],
                'confidence'          => (int) ($r['confidence'] ?? 100),
                'ai_reason'           => $r['ai_reason'] !== null ? (string) $r['ai_reason'] : null,
            ];
        }
        return $out;
    }
}
