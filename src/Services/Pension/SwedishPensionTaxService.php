<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use MinEkonomi\Core\DecimalMath;

/**
 * Deterministisk svensk skatte- och schablonmodul för pensionskalkylatorn (Zero AI Math, 100 % bcmath).
 *
 * Omfattar:
 *   - Automatisk riktålder utifrån födelseår (eller manuellt val 60–75)
 *   - Årlig avkastningsskatt (15 % × max(SLR, 0,50 %) för pensionsförsäkring,
 *     ISK/KF-schablon med 300 000 kr fribelopp för skattefria uttagskonton)
 *   - Åldersbaserad arvsvinstschablon vid avbockat återbetalningsskydd
 *   - Svensk inkomstskatt per kalenderår med PBB-skalat grundavdrag (normalt resp. förhöjt
 *     fr.o.m. kalenderåret man fyller riktåldern), kommunalskatt, +20 % statlig skatt över
 *     skiktgräns samt exakt brytpunktsberäkning i bruttoinkomst.
 */
final class SwedishPensionTaxService
{
    private const WORK_SCALE = 12;

    /** @var array<int, string> Åldersbaserad årlig arvsvinstschablon (%) vid avbockat återbetalningsskydd */
    private const INHERITANCE_GAIN_ANCHORS = [
        60 => '0.0500',
        65 => '0.1500',
        70 => '0.3500',
        75 => '0.6500',
        80 => '1.2000',
        85 => '2.2000',
        90 => '3.5000',
    ];

    /**
     * Löser riktålder från manuellt override eller svenskt födelseår.
     */
    public function resolveTargetAge(?string $birthMonth, ?int $overrideAge = null): int
    {
        if ($overrideAge !== null && $overrideAge >= 60 && $overrideAge <= 75) {
            return $overrideAge;
        }
        if ($birthMonth !== null && preg_match('/^(\d{4})-/', trim($birthMonth), $m) === 1) {
            $birthYear = (int) $m[1];
            if ($birthYear <= 1959) {
                return 66;
            }
            if ($birthYear <= 1966) {
                return 67;
            }
            if ($birthYear <= 1978) {
                return 68;
            }
            return 69;
        }
        return 67;
    }

    /**
     * Beräknar årlig avkastningsskatt inne i försäkringen / ISK-schablon.
     *
     * - Allmän pension (PUBLIC) och förmånsbestämd pension (DEFINED_BENEFIT): 0,00 kr.
     * - Skattefritt konto (is_tax_free_payout = true, t.ex. ISK/KF):
     *   max(0, kapital − 300 000) × max(SLR + 1,00 %, 1,25 %) × 30 %.
     * - Tjänstepensions- och privat pensionsförsäkring:
     *   kapital × max(SLR, 0,50 %) × 15 %.
     */
    public function calculateAnnualYieldTax(
        string $jan1CapitalSek,
        string $slrRatePct,
        string $category,
        bool $isTaxFreePayout,
        string $subtype = 'FUND'
    ): string {
        $cap = DecimalMath::normalize($jan1CapitalSek, 2);
        if (bccomp($cap, '0.00', 2) <= 0) {
            return '0.00';
        }

        $cat = strtoupper(trim($category));
        $sub = strtoupper(trim($subtype));
        if ($cat === 'PUBLIC') {
            return '0.00';
        }
        if (!$isTaxFreePayout && $sub === 'DEFINED_BENEFIT') {
            return '0.00';
        }

        $slr = DecimalMath::normalize($slrRatePct, 4);

        if ($isTaxFreePayout) {
            // ISK/KF-schablon med 300 000 kr fribelopp
            $taxableCap = bcsub($cap, '300000.00', self::WORK_SCALE);
            if (bccomp($taxableCap, '0', self::WORK_SCALE) <= 0) {
                return '0.00';
            }
            $schablonRatePct = bcadd($slr, '1.0000', self::WORK_SCALE);
            if (bccomp($schablonRatePct, '1.2500', self::WORK_SCALE) < 0) {
                $schablonRatePct = '1.2500';
            }
            $rateDec = bcdiv($schablonRatePct, '100', self::WORK_SCALE);
            $tax = bcmul(bcmul($taxableCap, $rateDec, self::WORK_SCALE), '0.30', self::WORK_SCALE);
            return DecimalMath::round($tax, 2);
        }

        // Pensionsförsäkring: max(SLR, 0,50 %) × 15 %
        $effSlrPct = bccomp($slr, '0.5000', self::WORK_SCALE) < 0 ? '0.5000' : $slr;
        $rateDec = bcdiv($effSlrPct, '100', self::WORK_SCALE);
        $tax = bcmul(bcmul($cap, $rateDec, self::WORK_SCALE), '0.15', self::WORK_SCALE);
        return DecimalMath::round($tax, 2);
    }

    /**
     * Åldersbaserad årlig arvsvinstschablon (%) vid avbockat återbetalningsskydd.
     * Gäller enbart kapitalbaserad tjänstepension och privat pensionsförsäkring.
     */
    public function getAnnualInheritanceGainPct(
        float $ageYears,
        bool $hasRepaymentProtection,
        string $category,
        string $subtype
    ): string {
        if ($hasRepaymentProtection) {
            return '0.0000';
        }
        $cat = strtoupper(trim($category));
        $sub = strtoupper(trim($subtype));
        if ($cat === 'PUBLIC' || $sub === 'DEFINED_BENEFIT') {
            return '0.0000';
        }

        $ages = array_keys(self::INHERITANCE_GAIN_ANCHORS);
        $minAge = $ages[0];
        $maxAge = $ages[count($ages) - 1];

        if ($ageYears <= $minAge) {
            return self::INHERITANCE_GAIN_ANCHORS[$minAge];
        }
        if ($ageYears >= $maxAge) {
            return self::INHERITANCE_GAIN_ANCHORS[$maxAge];
        }

        $ageStr = number_format($ageYears, 6, '.', '');
        $prevAge = $minAge;
        foreach ($ages as $a) {
            if ($a < $ageYears) {
                $prevAge = $a;
                continue;
            }
            if ($a === (int) $ageYears && bccomp($ageStr, (string) $a, 6) === 0) {
                return self::INHERITANCE_GAIN_ANCHORS[$a];
            }
            $span = (string) ($a - $prevAge);
            $offset = bcsub($ageStr, (string) $prevAge, self::WORK_SCALE);
            $ratio = bcdiv($offset, $span, self::WORK_SCALE);
            $vPrev = self::INHERITANCE_GAIN_ANCHORS[$prevAge];
            $vCurr = self::INHERITANCE_GAIN_ANCHORS[$a];
            $val = bcadd($vPrev, bcmul(bcsub($vCurr, $vPrev, self::WORK_SCALE), $ratio, self::WORK_SCALE), self::WORK_SCALE);
            return DecimalMath::round($val, 4);
        }

        return self::INHERITANCE_GAIN_ANCHORS[$maxAge];
    }

    /**
     * PBB-skalad svensk grundavdragsschablon (normalt resp. förhöjt fr.o.m. året man fyller riktåldern).
     */
    public function calculateBasicDeduction(
        string $totalTaxableGrossAnnualSek,
        string $pbbSek,
        bool $enhanced
    ): string {
        $gross = DecimalMath::normalize($totalTaxableGrossAnnualSek, 2);
        $pbb = DecimalMath::normalize($pbbSek, 2);
        if (bccomp($gross, '0.00', 2) <= 0 || bccomp($pbb, '0.00', 2) <= 0) {
            return '0.00';
        }

        $u = bcdiv($gross, $pbb, self::WORK_SCALE);

        if (!$enhanced) {
            // Normalt grundavdrag (före riktålder)
            if (bccomp($u, '0.99', self::WORK_SCALE) <= 0) {
                $ga = bcmul('0.423', $pbb, self::WORK_SCALE);
            } elseif (bccomp($u, '2.72', self::WORK_SCALE) <= 0) {
                $base = bcmul('0.423', $pbb, self::WORK_SCALE);
                $excess = bcsub($gross, bcmul('0.99', $pbb, self::WORK_SCALE), self::WORK_SCALE);
                $ga = bcadd($base, bcmul('0.20', $excess, self::WORK_SCALE), self::WORK_SCALE);
                $cap = bcmul('0.772', $pbb, self::WORK_SCALE);
                if (bccomp($ga, $cap, self::WORK_SCALE) > 0) {
                    $ga = $cap;
                }
            } elseif (bccomp($u, '3.11', self::WORK_SCALE) <= 0) {
                $ga = bcmul('0.772', $pbb, self::WORK_SCALE);
            } elseif (bccomp($u, '7.88', self::WORK_SCALE) < 0) {
                $drop = bcmul('0.10', bcsub($u, '3.11', self::WORK_SCALE), self::WORK_SCALE);
                $factor = bcsub('0.772', $drop, self::WORK_SCALE);
                if (bccomp($factor, '0.293', self::WORK_SCALE) < 0) {
                    $factor = '0.293';
                }
                $ga = bcmul($factor, $pbb, self::WORK_SCALE);
            } else {
                $ga = bcmul('0.293', $pbb, self::WORK_SCALE);
            }
        } else {
            // Förhöjt grundavdrag (fr.o.m. kalenderåret man fyller riktåldern)
            if (bccomp($u, '1.00', self::WORK_SCALE) <= 0) {
                $ga = $pbb;
            } elseif (bccomp($u, '2.50', self::WORK_SCALE) <= 0) {
                $factor = bcadd('1.00', bcmul('0.30', bcsub($u, '1.00', self::WORK_SCALE), self::WORK_SCALE), self::WORK_SCALE);
                $ga = bcmul($factor, $pbb, self::WORK_SCALE);
            } elseif (bccomp($u, '6.00', self::WORK_SCALE) <= 0) {
                $ga = bcmul('1.45', $pbb, self::WORK_SCALE);
            } elseif (bccomp($u, '9.50', self::WORK_SCALE) <= 0) {
                $slope = bcdiv('0.20', '3.50', self::WORK_SCALE);
                $factor = bcsub('1.45', bcmul($slope, bcsub($u, '6.00', self::WORK_SCALE), self::WORK_SCALE), self::WORK_SCALE);
                $ga = bcmul($factor, $pbb, self::WORK_SCALE);
            } elseif (bccomp($u, '14.50', self::WORK_SCALE) < 0) {
                $slope = bcdiv('0.40', '5.00', self::WORK_SCALE);
                $factor = bcsub('1.25', bcmul($slope, bcsub($u, '9.50', self::WORK_SCALE), self::WORK_SCALE), self::WORK_SCALE);
                $ga = bcmul($factor, $pbb, self::WORK_SCALE);
            } else {
                $ga = bcmul('0.85', $pbb, self::WORK_SCALE);
            }
        }

        if (bccomp($ga, $gross, self::WORK_SCALE) > 0) {
            $ga = $gross;
        }
        return DecimalMath::round($ga, 2);
    }

    /**
     * Beräknar svensk inkomstskatt per kalenderår (kommunal + 20 % statlig skatt över skiktgräns).
     *
     * Alla beloppsparametrar ska anges i samma skala (t.ex. årets nominella kronor).
     *
     * @return array{
     *   total_taxable_gross_sek: string,
     *   grundavdrag_sek: string,
     *   taxable_base_sek: string,
     *   municipal_tax_sek: string,
     *   state_tax_sek: string,
     *   total_tax_sek: string,
     *   effective_tax_rate_pct: string,
     *   is_above_state_tax_threshold: bool,
     *   state_tax_excess_sek: string,
     *   break_even_gross_annual_sek: string,
     *   break_even_gross_monthly_sek: string,
     *   has_enhanced_basic_deduction: bool
     * }
     */
    public function calculateAnnualIncomeTax(
        string $taxablePensionAnnualSek,
        string $taxableSalaryAnnualSek,
        ?int $ageAtYearEnd,
        int $targetRetirementAge,
        string $municipalTaxRatePct,
        string $stateTaxThresholdSek,
        string $pbbSek
    ): array {
        $hasEnhanced = ($ageAtYearEnd !== null && $ageAtYearEnd >= $targetRetirementAge);
        $pension = DecimalMath::normalize($taxablePensionAnnualSek, 2);
        $salary = DecimalMath::normalize($taxableSalaryAnnualSek, 2);
        $threshold = DecimalMath::normalize($stateTaxThresholdSek, 2);
        $pbb = DecimalMath::normalize($pbbSek, 2);
        $munRatePct = DecimalMath::normalize($municipalTaxRatePct, 2);

        $totalGross = bcadd($pension, $salary, 2);
        if (bccomp($totalGross, '0.00', 2) < 0) {
            $totalGross = '0.00';
        }

        $grundavdrag = $this->calculateBasicDeduction($totalGross, $pbb, $hasEnhanced);
        $taxableBase = bcsub($totalGross, $grundavdrag, 2);
        if (bccomp($taxableBase, '0.00', 2) < 0) {
            $taxableBase = '0.00';
        }

        $munRateDec = bcdiv($munRatePct, '100', self::WORK_SCALE);
        $municipalTax = DecimalMath::round(bcmul($taxableBase, $munRateDec, self::WORK_SCALE), 2);

        $stateExcess = bcsub($taxableBase, $threshold, 2);
        $isAbove = bccomp($stateExcess, '0.00', 2) > 0;
        if (!$isAbove) {
            $stateExcess = '0.00';
        }
        $stateTax = $isAbove
            ? DecimalMath::round(bcmul($stateExcess, '0.20', self::WORK_SCALE), 2)
            : '0.00';

        $totalTax = bcadd($municipalTax, $stateTax, 2);
        $effRate = bccomp($totalGross, '0.00', 2) > 0
            ? DecimalMath::round(bcmul(bcdiv($totalTax, $totalGross, self::WORK_SCALE), '100', self::WORK_SCALE), 2)
            : '0.00';

        // Fixpunktsiteration (5 steg) för brytpunkt i bruttoinkomst per år
        $g = bcadd(
            $threshold,
            $this->calculateBasicDeduction(bcmul($threshold, '1.10', 2), $pbb, $hasEnhanced),
            2
        );
        for ($i = 0; $i < 5; $i++) {
            $g = bcadd($threshold, $this->calculateBasicDeduction($g, $pbb, $hasEnhanced), 2);
        }
        $breakEvenMonthly = DecimalMath::div($g, '12', 2);

        return [
            'total_taxable_gross_sek'      => $totalGross,
            'grundavdrag_sek'              => $grundavdrag,
            'taxable_base_sek'             => $taxableBase,
            'municipal_tax_sek'            => $municipalTax,
            'state_tax_sek'                => $stateTax,
            'total_tax_sek'                => $totalTax,
            'effective_tax_rate_pct'       => $effRate,
            'is_above_state_tax_threshold' => $isAbove,
            'state_tax_excess_sek'         => $stateExcess,
            'break_even_gross_annual_sek'  => $g,
            'break_even_gross_monthly_sek' => $breakEvenMonthly,
            'has_enhanced_basic_deduction' => $hasEnhanced,
        ];
    }
}
