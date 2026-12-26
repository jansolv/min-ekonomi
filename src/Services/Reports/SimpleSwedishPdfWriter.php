<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

/**
 * Fristående ren PHP 8.2+ PDF 1.4-skrivare för svenska kvartalsanalyser (0 vendor/-beroenden).
 * Använder inbyggda Type1 Helvetica & Helvetica-Bold med WinAnsiEncoding (Windows-1252),
 * exakta AFM-teckenbredder för ÅÄÖåäö, radbrytning, tabeller, värderingskort och zlib-komprimering.
 */
final class SimpleSwedishPdfWriter
{
    public const PAGE_WIDTH = 595.28;
    public const PAGE_HEIGHT = 841.89;
    public const MARGIN_X = 42.0;
    public const MARGIN_TOP = 42.0;
    public const MARGIN_BOTTOM = 54.0;

    private const CONTENT_WIDTH = 511.28;
    private const MAX_Y = 787.89;

    /** @var list<string> */
    private array $pages = [];
    private int $currentPage = -1;
    private float $y = self::MARGIN_TOP;

    private string $footerLeft = 'Min Ekonomi · Familjeekonomi & Investeringar';
    private string $eyebrow = 'MIN EKONOMI  ·  FAMILJEEKONOMI & INVESTERINGAR';
    private string $docTitle = 'Min Ekonomi Kvartalsanalys';

    /** @var array<int, int> */
    private const HELVETICA_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
        128 => 556, 133 => 1000, 145 => 222, 146 => 222, 147 => 333, 148 => 333, 149 => 350,
        150 => 556, 151 => 1000, 160 => 278, 163 => 556, 167 => 556, 176 => 400, 177 => 584,
        183 => 278,
        196 => 667, 197 => 667, 198 => 1000, 201 => 667, 214 => 778, 216 => 778, 220 => 722,
        228 => 556, 229 => 556, 230 => 889, 233 => 556, 246 => 556, 248 => 611, 252 => 556,
    ];

    /** @var array<int, int> */
    private const HELVETICA_BOLD_WIDTHS = [
        32 => 278, 33 => 333, 34 => 474, 35 => 556, 36 => 556, 37 => 889, 38 => 722, 39 => 238,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 333, 59 => 333, 60 => 584, 61 => 584, 62 => 584, 63 => 611,
        64 => 975, 65 => 722, 66 => 722, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 556, 75 => 722, 76 => 611, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 333, 92 => 278, 93 => 333, 94 => 584, 95 => 556,
        96 => 333, 97 => 556, 98 => 611, 99 => 556, 100 => 611, 101 => 556, 102 => 333, 103 => 611,
        104 => 611, 105 => 278, 106 => 278, 107 => 556, 108 => 278, 109 => 889, 110 => 611, 111 => 611,
        112 => 611, 113 => 611, 114 => 389, 115 => 556, 116 => 333, 117 => 611, 118 => 556, 119 => 778,
        120 => 556, 121 => 556, 122 => 500, 123 => 389, 124 => 280, 125 => 389, 126 => 584,
        128 => 556, 133 => 1000, 145 => 278, 146 => 278, 147 => 500, 148 => 500, 149 => 350,
        150 => 556, 151 => 1000, 160 => 278, 163 => 556, 167 => 556, 176 => 400, 177 => 584,
        183 => 278,
        196 => 722, 197 => 722, 198 => 1000, 201 => 667, 214 => 778, 216 => 778, 220 => 722,
        228 => 556, 229 => 556, 230 => 889, 233 => 556, 246 => 611, 248 => 611, 252 => 611,
    ];

    public function __construct(string $docTitle = 'Min Ekonomi Kvartalsanalys')
    {
        $this->docTitle = $docTitle;
        $this->addPage();
    }

    public function setFooterLeft(string $text): void
    {
        $this->footerLeft = $text;
    }

    public function setEyebrow(string $text): void
    {
        $this->eyebrow = $text;
    }

    public function getContentWidth(): float
    {
        return self::CONTENT_WIDTH;
    }

    public function getPageCount(): int
    {
        return count($this->pages);
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->currentPage = count($this->pages) - 1;
        $this->y = self::MARGIN_TOP;
    }

    public function ensureSpace(float $requiredHeight): void
    {
        if ($this->y + $requiredHeight > self::MAX_Y && $this->y > self::MARGIN_TOP + 1.0) {
            $this->addPage();
        }
    }

    public function addSpacer(float $height = 8.0): void
    {
        $this->y += $height;
        if ($this->y > self::MAX_Y) {
            $this->addPage();
        }
    }

    /**
     * @param array<string, string> $metaItems
     * @param array{neg: string, neu: string, pos: string, currency: string, signal: string} $valuationSummary
     */
    public function addCoverBanner(
        string $companyName,
        string $ticker,
        string $quarterLabel,
        array $metaItems,
        array $valuationSummary,
        ?string $familyName = null
    ): void {
        $bannerTop = $this->y;
        $bannerH = 74.0;
        $this->drawFilledRect(self::MARGIN_X, $bannerTop, self::CONTENT_WIDTH, $bannerH, [15, 118, 110]);

        $eyebrowText = $this->eyebrow;
        if ($familyName !== null && trim($familyName) !== '') {
            $eyebrowText .= '  ·  ' . mb_strtoupper(trim($familyName), 'UTF-8');
        }
        $this->drawTextLine($eyebrowText, self::MARGIN_X + 16.0, $bannerTop + 18.0, 7.6, true, [204, 251, 241]);

        $headline = trim($companyName) . ($ticker !== '' ? " ({$ticker})" : '');
        $titleSize = $this->measureWidth($headline, 18.0, true) > (self::CONTENT_WIDTH - 140.0) ? 14.5 : 18.0;
        $this->drawTextLine($headline, self::MARGIN_X + 16.0, $bannerTop + 42.0, $titleSize, true, [255, 255, 255]);

        $qW = max(68.0, $this->measureWidth($quarterLabel, 10.5, true) + 20.0);
        $qX = self::MARGIN_X + self::CONTENT_WIDTH - 16.0 - $qW;
        $this->drawFilledRect($qX, $bannerTop + 16.0, $qW, 24.0, [17, 94, 89]);
        $this->drawStrokedRect($qX, $bannerTop + 16.0, $qW, 24.0, [94, 234, 212], 0.7);
        $this->drawTextAligned($quarterLabel, $qX, $bannerTop + 31.5, $qW, 10.5, true, [255, 255, 255], 'center');

        $subParts = [];
        foreach ($metaItems as $k => $v) {
            if (trim($v) !== '') {
                $subParts[] = "{$k}: {$v}";
            }
        }
        $subLines = $this->wrapText(implode('  |  ', $subParts), self::CONTENT_WIDTH - 32.0, 8.2, false);
        if (isset($subLines[0])) {
            $this->drawTextLine($subLines[0], self::MARGIN_X + 16.0, $bannerTop + 61.0, 8.2, false, [226, 252, 246]);
        }

        $this->y = $bannerTop + $bannerH + 10.0;

        $stripTop = $this->y;
        $stripH = 44.0;
        $gap = 8.0;
        $boxW = (self::CONTENT_WIDTH - 3 * $gap) / 4.0;

        $sig = strtoupper((string) ($valuationSummary['signal'] ?? 'NEUTRAL'));
        [$sigBg, $sigBorder, $sigTxt] = match ($sig) {
            'POSITIVE' => [[236, 253, 245], [167, 243, 208], [4, 120, 87]],
            'NEGATIVE' => [[255, 241, 242], [254, 205, 211], [190, 18, 60]],
            default    => [[239, 246, 255], [191, 219, 254], [29, 78, 216]],
        };

        $stripBoxes = [
            ['label' => 'SIGNAL MOT KURS', 'value' => self::signalSwedishLabel($sig), 'bg' => $sigBg, 'border' => $sigBorder, 'text' => $sigTxt],
            ['label' => 'NEGATIVT SPANN', 'value' => $valuationSummary['neg'] ?: '-', 'bg' => [255, 241, 242], 'border' => [254, 205, 211], 'text' => [190, 18, 60]],
            ['label' => 'NEUTRALT SPANN', 'value' => $valuationSummary['neu'] ?: '-', 'bg' => [239, 246, 255], 'border' => [191, 219, 254], 'text' => [29, 78, 216]],
            ['label' => 'POSITIVT SPANN', 'value' => $valuationSummary['pos'] ?: '-', 'bg' => [236, 253, 245], 'border' => [167, 243, 208], 'text' => [4, 120, 87]],
        ];

        foreach ($stripBoxes as $idx => $bx) {
            $x = self::MARGIN_X + $idx * ($boxW + $gap);
            $this->drawFilledRect($x, $stripTop, $boxW, $stripH, $bx['bg']);
            $this->drawStrokedRect($x, $stripTop, $boxW, $stripH, $bx['border'], 0.75);
            $this->drawTextLine($bx['label'], $x + 8.0, $stripTop + 14.0, 6.8, true, [100, 116, 139]);
            $valLines = $this->wrapText($bx['value'], $boxW - 16.0, 9.2, true);
            $this->drawTextLine($valLines[0] ?? '-', $x + 8.0, $stripTop + 31.0, 9.2, true, $bx['text']);
        }

        $this->y = $stripTop + $stripH + 14.0;
    }

    public function addSectionHeader(string $sectionNumber, string $title, float $minFollowingHeight = 60.0): void
    {
        $topMargin = ($this->y > self::MARGIN_TOP + 2.0) ? 6.0 : 0.0;
        $ownHeight = $topMargin + 31.0;
        $this->ensureSpace($ownHeight + max(0.0, $minFollowingHeight));

        if ($this->y > self::MARGIN_TOP + 2.0) {
            $this->y += 6.0;
        }

        $top = $this->y;
        $this->drawFilledRect(self::MARGIN_X, $top, 4.0, 20.0, [15, 118, 110]);
        $fullTitle = trim($sectionNumber) !== '' ? "{$sectionNumber}. {$title}" : $title;
        $this->drawTextLine($fullTitle, self::MARGIN_X + 10.0, $top + 14.0, 12.5, true, [15, 118, 110]);
        $this->drawHorizontalRule(self::MARGIN_X, $top + 23.0, self::CONTENT_WIDTH, [226, 232, 240], 0.8);

        $this->y = $top + 31.0;
    }

    /**
     * @param array{int, int, int} $colorRgb
     */
    public function addSubHeading(string $title, array $colorRgb = [15, 23, 42], float $minFollowingHeight = 52.0): void
    {
        $lines = $this->wrapText($title, self::CONTENT_WIDTH, 10.0, true);
        if ($lines === []) {
            return;
        }
        $ownHeight = (count($lines) * 14.0) + 2.0;
        $this->ensureSpace($ownHeight + max(0.0, $minFollowingHeight));

        foreach ($lines as $line) {
            $this->ensureSpace(15.0);
            $this->drawTextLine($line, self::MARGIN_X, $this->y + 10.0, 10.0, true, $colorRgb);
            $this->y += 14.0;
        }
        $this->y += 2.0;
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param list<float> $colWidths
     */
    public function measureTableMinHeight(array $headers, array $rows, array $colWidths): float
    {
        if ($rows === []) {
            return 0.0;
        }
        return 22.0 + $this->measureTableRowHeight($rows[0], $colWidths) + 2.0;
    }

    public function measureInfoBoxHeight(string $title, string $body): float
    {
        $layout = $this->prepareInfoBoxLayout($title, $body);
        if ($layout === null) {
            return 0.0;
        }
        $maxSinglePage = self::MAX_Y - self::MARGIN_TOP - 8.0;
        return $layout['totalH'] <= $maxSinglePage ? ($layout['totalH'] + 7.0) : 72.0;
    }

    public function measureScenarioCardHeight(string $title, string $range, string $body): float
    {
        $heading = $title . '  -  ' . ($range !== '' ? $range : '-');
        return $this->measureInfoBoxHeight($heading, $body);
    }

    /**
     * @param list<array{taxonomy: 'NEGATIVE'|'NEUTRAL'|'POSITIVE', title: string, span: string, body: string}> $cards
     */
    public function measureValuationScenarioHeight(array $cards): float
    {
        if ($cards === []) {
            return 0.0;
        }
        $prepared = $this->prepareSideBySideScenarioCards($cards);
        if (count($prepared['items']) === 3 && $prepared['maxCardH'] <= 380.0) {
            return $prepared['maxCardH'] + 8.0;
        }
        $first = $cards[0];
        return $this->measureScenarioCardHeight($first['title'], $first['span'], $first['body']) + 2.0;
    }

    public function measureSubHeadingHeight(string $title): float
    {
        $lines = $this->wrapText($title, self::CONTENT_WIDTH, 10.0, true);
        return $lines === [] ? 0.0 : ((count($lines) * 14.0) + 2.0);
    }

    /**
     * @param array{int, int, int} $colorRgb
     */
    public function addParagraph(string $text, float $fontSize = 9.2, array $colorRgb = [30, 41, 59], float $indent = 0.0): void
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($normalized === '') {
            return;
        }

        $lineHeight = $fontSize * 1.44;
        $maxW = self::CONTENT_WIDTH - $indent;
        $paragraphs = preg_split('/\n{2,}/', $normalized) ?: [$normalized];

        foreach ($paragraphs as $pIdx => $para) {
            foreach (explode("\n", trim($para)) as $rawLine) {
                $rawLine = trim($rawLine);
                if ($rawLine === '') {
                    continue;
                }
                foreach ($this->wrapText($rawLine, $maxW, $fontSize, false) as $wLine) {
                    $this->ensureSpace($lineHeight + 2.0);
                    $this->drawTextLine($wLine, self::MARGIN_X + $indent, $this->y + $fontSize, $fontSize, false, $colorRgb);
                    $this->y += $lineHeight;
                }
            }
            $this->y += ($pIdx < count($paragraphs) - 1) ? 5.5 : 4.5;
        }
    }

    public function addLabeledBlock(string $label, string $text, float $minFollowingHeight = 42.0): void
    {
        $cleanText = trim($text);
        if ($cleanText === '') {
            return;
        }
        $this->ensureSpace(13.5 + max(28.0, $minFollowingHeight));
        $this->drawTextLine($label, self::MARGIN_X, $this->y + 9.5, 9.5, true, [15, 23, 42]);
        $this->y += 13.5;
        $this->addParagraph($cleanText, 9.0, [51, 65, 85]);
    }

    /**
     * @param list<string> $items
     * @param array{int, int, int} $bulletRgb
     */
    public function addBulletList(array $items, float $fontSize = 9.0, array $bulletRgb = [15, 118, 110]): void
    {
        $lineHeight = $fontSize * 1.44;
        $indent = 13.0;
        $maxW = self::CONTENT_WIDTH - $indent;

        foreach ($items as $item) {
            $clean = trim($item);
            if ($clean === '') {
                continue;
            }
            $wrapped = $this->wrapText($clean, $maxW, $fontSize, false);
            foreach ($wrapped as $idx => $wLine) {
                $this->ensureSpace($lineHeight + 2.0);
                if ($idx === 0) {
                    $this->drawTextLine('•', self::MARGIN_X + 3.0, $this->y + $fontSize, $fontSize, true, $bulletRgb);
                }
                $this->drawTextLine($wLine, self::MARGIN_X + $indent, $this->y + $fontSize, $fontSize, false, [30, 41, 59]);
                $this->y += $lineHeight;
            }
            $this->y += 2.5;
        }
        $this->y += 3.0;
    }

    /**
     * @param array{int, int, int} $accentRgb
     * @param array{int, int, int} $bgRgb
     * @param array{int, int, int} $borderRgb
     * @param array{int, int, int} $titleRgb
     */
    public function addInfoBox(
        string $title,
        string $body,
        array $accentRgb = [15, 118, 110],
        array $bgRgb = [248, 250, 252],
        array $borderRgb = [226, 232, 240],
        array $titleRgb = [15, 23, 42]
    ): void {
        $layout = $this->prepareInfoBoxLayout($title, $body);
        if ($layout === null) {
            return;
        }

        $totalH = $layout['totalH'];
        if ($totalH <= (self::MAX_Y - self::MARGIN_TOP - 8.0)) {
            $this->ensureSpace($totalH + 6.0);
            $top = $this->y;
            $this->drawFilledRect(self::MARGIN_X, $top, self::CONTENT_WIDTH, $totalH, $bgRgb);
            $this->drawStrokedRect(self::MARGIN_X, $top, self::CONTENT_WIDTH, $totalH, $borderRgb, 0.7);
            $this->drawFilledRect(self::MARGIN_X, $top, 3.5, $totalH, $accentRgb);

            $cy = $top + $layout['padY'];
            foreach ($layout['titleLines'] as $tl) {
                $this->drawTextLine($tl, self::MARGIN_X + $layout['padX'] + 2.0, $cy + 9.2, 9.2, true, $titleRgb);
                $cy += 13.0;
            }
            $cy += 3.0;
            foreach ($layout['bodyLines'] as $bl) {
                if ($bl !== '') {
                    $this->drawTextLine($bl, self::MARGIN_X + $layout['padX'] + 2.0, $cy + $layout['fontSize'], $layout['fontSize'], false, [51, 65, 85]);
                }
                $cy += $layout['lineH'];
            }

            $this->y = $top + $totalH + 7.0;
            return;
        }

        $this->addSubHeading($title, $titleRgb, 56.0);
        $this->addParagraph($layout['cleanBody'], $layout['fontSize'], [51, 65, 85], 8.0);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param list<float> $colWidths
     * @param list<string> $alignments
     */
    public function addTable(array $headers, array $rows, array $colWidths, array $alignments = []): void
    {
        if ($rows === []) {
            return;
        }

        $headerFont = 8.0;
        $cellFont = 8.4;
        $cellLineH = 11.8;
        $padX = 6.0;
        $padY = 5.5;
        $tableW = array_sum($colWidths);

        $drawHeader = function (float $minRowHeight) use ($headers, $colWidths, $alignments, $headerFont, $padX, $tableW): void {
            $hHeight = 22.0;
            $this->ensureSpace($hHeight + max(20.0, $minRowHeight));
            $top = $this->y;
            $this->drawFilledRect(self::MARGIN_X, $top, $tableW, $hHeight, [241, 245, 249]);
            $this->drawHorizontalRule(self::MARGIN_X, $top, $tableW, [203, 213, 225], 0.8);
            $this->drawHorizontalRule(self::MARGIN_X, $top + $hHeight, $tableW, [203, 213, 225], 0.8);

            $x = self::MARGIN_X;
            foreach ($headers as $idx => $hdr) {
                $w = $colWidths[$idx] ?? 80.0;
                $align = $alignments[$idx] ?? ($idx === 0 ? 'left' : 'right');
                $this->drawTextAligned($hdr, $x + $padX, $top + 14.0, $w - (2 * $padX), $headerFont, true, [71, 85, 105], $align);
                $x += $w;
            }
            $this->y = $top + $hHeight;
        };

        $drawHeader($this->measureTableRowHeight($rows[0], $colWidths));

        foreach ($rows as $rowIdx => $row) {
            $wrappedCols = $this->wrapTableRow($row, $colWidths);
            $maxLines = 1;
            foreach ($wrappedCols as $lines) {
                if (count($lines) > $maxLines) {
                    $maxLines = count($lines);
                }
            }

            $rowH = max(20.0, (2 * $padY) + ($maxLines * $cellLineH));
            if ($this->y + $rowH > self::MAX_Y) {
                $this->addPage();
                $drawHeader($rowH);
            }

            $top = $this->y;
            if ($rowIdx % 2 === 1) {
                $this->drawFilledRect(self::MARGIN_X, $top, $tableW, $rowH, [248, 250, 252]);
            }

            $x = self::MARGIN_X;
            foreach ($colWidths as $cIdx => $w) {
                $align = $alignments[$cIdx] ?? ($cIdx === 0 ? 'left' : 'right');
                $isBold = ($cIdx === 0);
                $color = $cIdx === 0 ? [15, 23, 42] : [51, 65, 85];
                $cy = $top + $padY;
                foreach ($wrappedCols[$cIdx] as $line) {
                    $this->drawTextAligned($line, $x + $padX, $cy + $cellFont, $w - (2 * $padX), $cellFont, $isBold, $color, $align);
                    $cy += $cellLineH;
                }
                $x += $w;
            }

            $this->drawHorizontalRule(self::MARGIN_X, $top + $rowH, $tableW, [226, 232, 240], 0.5);
            $this->y = $top + $rowH;
        }

        $this->y += 8.0;
    }

    /**
     * @param list<array{taxonomy: 'NEGATIVE'|'NEUTRAL'|'POSITIVE', title: string, span: string, body: string}> $cards
     */
    public function addValuationScenarioCards(array $cards): void
    {
        if ($cards === []) {
            return;
        }

        $prep = $this->prepareSideBySideScenarioCards($cards);
        $prepared = $prep['items'];
        $maxCardH = $prep['maxCardH'];

        if (count($prepared) === 3 && $maxCardH <= 380.0) {
            $this->ensureSpace($maxCardH + 8.0);
            $top = $this->y;

            foreach ($prepared as $idx => $item) {
                $x = self::MARGIN_X + $idx * ($prep['colW'] + $prep['gap']);
                $pal = $item['pal'];
                $this->drawFilledRect($x, $top, $prep['colW'], $maxCardH, $pal['bg']);
                $this->drawStrokedRect($x, $top, $prep['colW'], $maxCardH, $pal['border'], 0.8);
                $this->drawFilledRect($x, $top, $prep['colW'], 3.5, $pal['accent']);

                $cy = $top + $prep['padY'] + 2.0;
                $this->drawTextLine(strtoupper($item['card']['title']), $x + $prep['padX'], $cy + 8.0, 8.0, true, $pal['title']);
                $cy += 14.0;

                foreach ($item['spanLines'] as $sl) {
                    $this->drawTextLine($sl, $x + $prep['padX'], $cy + 10.2, 10.2, true, [15, 23, 42]);
                    $cy += 13.5;
                }
                $cy += 3.0;
                $this->drawHorizontalRule($x + $prep['padX'], $cy, $prep['colW'] - (2 * $prep['padX']), $pal['border'], 0.6);
                $cy += 6.0;

                foreach ($item['bodyLines'] as $bl) {
                    $this->drawTextLine($bl, $x + $prep['padX'], $cy + $prep['bodyFont'], $prep['bodyFont'], false, [51, 65, 85]);
                    $cy += $prep['bodyLineH'];
                }
            }

            $this->y = $top + $maxCardH + 10.0;
            return;
        }

        foreach ($cards as $c) {
            $pal = self::scenarioPalette($c['taxonomy']);
            $heading = $c['title'] . '  -  ' . ($c['span'] ?: '-');
            $this->addInfoBox($heading, $c['body'], $pal['accent'], $pal['bg'], $pal['border'], $pal['title']);
        }
    }

    /**
     * @param list<string> $row
     * @param list<float> $colWidths
     * @return list<list<string>>
     */
    private function wrapTableRow(array $row, array $colWidths): array
    {
        $wrappedCols = [];
        foreach ($colWidths as $cIdx => $w) {
            $val = trim((string) ($row[$cIdx] ?? '-'));
            if ($val === '') {
                $val = '-';
            }
            $lines = $this->wrapText($val, max(16.0, $w - 12.0), 8.4, $cIdx === 0);
            $wrappedCols[$cIdx] = $lines !== [] ? $lines : ['-'];
        }
        return $wrappedCols;
    }

    /**
     * @param list<string> $row
     * @param list<float> $colWidths
     */
    private function measureTableRowHeight(array $row, array $colWidths): float
    {
        $wrappedCols = $this->wrapTableRow($row, $colWidths);
        $maxLines = 1;
        foreach ($wrappedCols as $lines) {
            if (count($lines) > $maxLines) {
                $maxLines = count($lines);
            }
        }
        return max(20.0, 11.0 + ($maxLines * 11.8));
    }

    /**
     * @return ?array{cleanBody: string, padX: float, padY: float, fontSize: float, lineH: float, titleLines: list<string>, bodyLines: list<string>, totalH: float}
     */
    private function prepareInfoBoxLayout(string $title, string $body): ?array
    {
        $cleanBody = str_replace(["\r\n", "\r"], "\n", trim($body));
        if ($cleanBody === '') {
            return null;
        }

        $padX = 12.0;
        $padY = 9.0;
        $fontSize = 8.8;
        $lineH = 12.8;
        $innerW = self::CONTENT_WIDTH - (2 * $padX) - 3.0;

        $titleLines = $this->wrapText($title, $innerW, 9.2, true);
        $bodyLines = [];
        foreach (explode("\n", $cleanBody) as $raw) {
            $raw = trim($raw);
            if ($raw === '') {
                $bodyLines[] = '';
                continue;
            }
            foreach ($this->wrapText($raw, $innerW, $fontSize, false) as $wl) {
                $bodyLines[] = $wl;
            }
        }
        while ($bodyLines !== [] && end($bodyLines) === '') {
            array_pop($bodyLines);
        }

        $totalH = (2 * $padY) + (count($titleLines) * 13.0) + 3.0 + (count($bodyLines) * $lineH);
        return [
            'cleanBody'  => $cleanBody,
            'padX'       => $padX,
            'padY'       => $padY,
            'fontSize'   => $fontSize,
            'lineH'      => $lineH,
            'titleLines' => $titleLines,
            'bodyLines'  => $bodyLines,
            'totalH'     => $totalH,
        ];
    }

    /**
     * @param list<array{taxonomy: 'NEGATIVE'|'NEUTRAL'|'POSITIVE', title: string, span: string, body: string}> $cards
     * @return array{items: list<array<string, mixed>>, maxCardH: float, gap: float, colW: float, padX: float, padY: float, bodyFont: float, bodyLineH: float}
     */
    private function prepareSideBySideScenarioCards(array $cards): array
    {
        $gap = 8.0;
        $colW = (self::CONTENT_WIDTH - (2 * $gap)) / 3.0;
        $padX = 9.0;
        $padY = 9.0;
        $bodyFont = 8.2;
        $bodyLineH = 11.8;

        $prepared = [];
        $maxCardH = 0.0;
        foreach ($cards as $c) {
            $innerW = $colW - (2 * $padX);
            $spanLines = $this->wrapText($c['span'] ?: '-', $innerW, 10.2, true);
            $bodyLines = [];
            foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", trim($c['body']))) as $raw) {
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                foreach ($this->wrapText($raw, $innerW, $bodyFont, false) as $wl) {
                    $bodyLines[] = $wl;
                }
            }
            $h = (2 * $padY) + 14.0 + (count($spanLines) * 13.5) + 6.0 + (count($bodyLines) * $bodyLineH) + 4.0;
            if ($h > $maxCardH) {
                $maxCardH = $h;
            }
            $prepared[] = [
                'card'      => $c,
                'pal'       => self::scenarioPalette($c['taxonomy']),
                'spanLines' => $spanLines,
                'bodyLines' => $bodyLines,
            ];
        }

        return [
            'items'     => $prepared,
            'maxCardH'  => $maxCardH,
            'gap'       => $gap,
            'colW'      => $colW,
            'padX'      => $padX,
            'padY'      => $padY,
            'bodyFont'  => $bodyFont,
            'bodyLineH' => $bodyLineH,
        ];
    }

    /**
     * @return array{bg: array{int,int,int}, border: array{int,int,int}, accent: array{int,int,int}, title: array{int,int,int}}
     */
    private static function scenarioPalette(string $tax): array
    {
        return match (strtoupper($tax)) {
            'POSITIVE' => ['bg' => [236, 253, 245], 'border' => [167, 243, 208], 'accent' => [4, 120, 87], 'title' => [4, 120, 87]],
            'NEGATIVE' => ['bg' => [255, 241, 242], 'border' => [254, 205, 211], 'accent' => [190, 18, 60], 'title' => [190, 18, 60]],
            default    => ['bg' => [239, 246, 255], 'border' => [191, 219, 254], 'accent' => [29, 78, 216], 'title' => [29, 78, 216]],
        };
    }

    public function output(): string
    {
        $totalPages = count($this->pages);
        $finalStreams = [];

        for ($i = 0; $i < $totalPages; $i++) {
            $pageNum = $i + 1;
            $stream = $this->pages[$i];

            $footerRuleY = self::PAGE_HEIGHT - 36.0;
            $footerTextY = self::PAGE_HEIGHT - 22.0;
            $stream .= $this->cmdHorizontalRule(self::MARGIN_X, $footerRuleY, self::CONTENT_WIDTH, [226, 232, 240], 0.6);
            $stream .= $this->cmdTextLine($this->footerLeft, self::MARGIN_X, $footerTextY, 7.8, false, [100, 116, 139]);
            $rightTxt = "Sida {$pageNum} av {$totalPages}";
            $rightW = $this->measureWidth($rightTxt, 7.8, false);
            $stream .= $this->cmdTextLine($rightTxt, self::MARGIN_X + self::CONTENT_WIDTH - $rightW, $footerTextY, 7.8, false, [100, 116, 139]);
            $finalStreams[] = $stream;
        }

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kidRefs = [];
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $encodedTitle = self::encodePdfString($this->docTitle);
        $encodedProducer = self::encodePdfString('Min Ekonomi Pure-PHP PDF 1.4 Engine');
        $creationDate = 'D:' . gmdate('YmdHis') . 'Z';
        $objects[5] = "<< /Title ({$encodedTitle}) /Creator ({$encodedProducer}) /Producer ({$encodedProducer}) /CreationDate ({$creationDate}) >>";

        $nextObjId = 6;
        foreach ($finalStreams as $streamRaw) {
            $pageObjId = $nextObjId++;
            $contentObjId = $nextObjId++;
            $kidRefs[] = "{$pageObjId} 0 R";

            $compressed = function_exists('gzcompress') ? @gzcompress($streamRaw, 6) : false;
            if (is_string($compressed) && $compressed !== '') {
                $len = strlen($compressed);
                $objects[$contentObjId] = "<< /Length {$len} /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream";
            } else {
                $len = strlen($streamRaw);
                $objects[$contentObjId] = "<< /Length {$len} >>\nstream\n{$streamRaw}\nendstream";
            }

            $wStr = self::fmtNum(self::PAGE_WIDTH);
            $hStr = self::fmtNum(self::PAGE_HEIGHT);
            $objects[$pageObjId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$wStr} {$hStr}] "
                . "/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentObjId} 0 R >>";
        }

        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kidRefs) . "] /Count {$totalPages} >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = count($objects);
        $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R /Info 5 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    public static function toWinAnsiBytes(string $utf8): string
    {
        $replacements = [
            "\xEF\xBB\xBF" => '', "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '',
            "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ',
            '→' => '->', '⇒' => '->', '➔' => '->', '➜' => '->', '←' => '<-', '⇐' => '<-', '↔' => '<->',
            '≈' => 'ca ', '≥' => '>=', '≤' => '<=', '≠' => '!=',
            '−' => '-', '–' => '-', '—' => '-', '‑' => '-',
            '●' => '•', '▪' => '•', '◦' => '•',
            '“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"',
            '‘' => "'", '’' => "'", '‚' => "'",
            '…' => '...', '×' => 'x', '÷' => '/', '€' => 'EUR',
        ];

        $clean = strtr($utf8, $replacements);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $clean) ?? $clean;

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
            if (is_string($converted)) {
                return $converted;
            }
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($clean, 'Windows-1252', 'UTF-8');
            if (is_string($converted)) {
                return $converted;
            }
        }

        return preg_replace('/[^\x20-\x7E\xA0-\xFF]/', '?', $clean) ?? $clean;
    }

    public static function encodePdfString(string $utf8): string
    {
        $bytes = self::toWinAnsiBytes($utf8);
        $len = strlen($bytes);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($bytes[$i]);
            if ($ord === 92) {
                $out .= '\\\\';
            } elseif ($ord === 40) {
                $out .= '\\(';
            } elseif ($ord === 41) {
                $out .= '\\)';
            } elseif ($ord >= 32 && $ord <= 126) {
                $out .= $bytes[$i];
            } elseif ($ord >= 128) {
                $out .= sprintf('\\%03o', $ord);
            } else {
                $out .= ' ';
            }
        }
        return $out;
    }

    public function measureWidth(string $utf8, float $fontSize, bool $bold = false): float
    {
        $bytes = self::toWinAnsiBytes($utf8);
        $table = $bold ? self::HELVETICA_BOLD_WIDTHS : self::HELVETICA_WIDTHS;
        $fallback = $bold ? 611 : 556;
        $sum = 0;
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $sum += $table[ord($bytes[$i])] ?? $fallback;
        }
        return ($sum / 1000.0) * $fontSize * 1.02;
    }

    /**
     * @return list<string>
     */
    public function wrapText(string $text, float $maxWidth, float $fontSize, bool $bold = false): array
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($clean === '') {
            return [];
        }
        if ($maxWidth <= 10.0) {
            return [$clean];
        }

        $words = explode(' ', $clean);
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            $candidate = $current === '' ? $word : ($current . ' ' . $word);
            if ($this->measureWidth($candidate, $fontSize, $bold) <= $maxWidth) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
                $current = '';
            }
            if ($this->measureWidth($word, $fontSize, $bold) <= $maxWidth) {
                $current = $word;
                continue;
            }
            $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word];
            $chunk = '';
            foreach ($chars as $ch) {
                if ($chunk !== '' && $this->measureWidth($chunk . $ch, $fontSize, $bold) > $maxWidth) {
                    $lines[] = $chunk;
                    $chunk = $ch;
                } else {
                    $chunk .= $ch;
                }
            }
            $current = $chunk;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private function appendCmd(string $cmd): void
    {
        $this->pages[$this->currentPage] .= $cmd;
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function drawFilledRect(float $x, float $topY, float $w, float $h, array $rgb): void
    {
        $pdfY = self::PAGE_HEIGHT - ($topY + $h);
        $this->appendCmd(sprintf("q %.4F %.4F %.4F rg %.2F %.2F %.2F %.2F re f Q\n", $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0, $x, $pdfY, $w, $h));
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function drawStrokedRect(float $x, float $topY, float $w, float $h, array $rgb, float $lineWidth = 0.7): void
    {
        $pdfY = self::PAGE_HEIGHT - ($topY + $h);
        $this->appendCmd(sprintf("q %.2F w %.4F %.4F %.4F RG %.2F %.2F %.2F %.2F re S Q\n", $lineWidth, $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0, $x, $pdfY, $w, $h));
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function drawHorizontalRule(float $x, float $topY, float $w, array $rgb, float $lineWidth = 0.7): void
    {
        $this->appendCmd($this->cmdHorizontalRule($x, $topY, $w, $rgb, $lineWidth));
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function cmdHorizontalRule(float $x, float $topY, float $w, array $rgb, float $lineWidth = 0.7): string
    {
        $pdfY = self::PAGE_HEIGHT - $topY;
        return sprintf("q %.2F w %.4F %.4F %.4F RG %.2F %.2F m %.2F %.2F l S Q\n", $lineWidth, $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0, $x, $pdfY, $x + $w, $pdfY);
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function drawTextLine(string $text, float $x, float $baselineTopY, float $fontSize, bool $bold, array $rgb): void
    {
        $this->appendCmd($this->cmdTextLine($text, $x, $baselineTopY, $fontSize, $bold, $rgb));
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function drawTextAligned(string $text, float $boxX, float $baselineTopY, float $boxW, float $fontSize, bool $bold, array $rgb, string $align = 'left'): void
    {
        $textW = $this->measureWidth($text, $fontSize, $bold);
        $x = $boxX;
        if ($align === 'right') {
            $x = max($boxX, $boxX + $boxW - $textW);
        } elseif ($align === 'center') {
            $x = max($boxX, $boxX + (($boxW - $textW) / 2.0));
        }
        $this->drawTextLine($text, $x, $baselineTopY, $fontSize, $bold, $rgb);
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private function cmdTextLine(string $text, float $x, float $baselineTopY, float $fontSize, bool $bold, array $rgb): string
    {
        $fontKey = $bold ? '/F2' : '/F1';
        $pdfY = self::PAGE_HEIGHT - $baselineTopY;
        $encoded = self::encodePdfString($text);
        return sprintf("BT %s %.2F Tf %.4F %.4F %.4F rg 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n", $fontKey, $fontSize, $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0, $x, $pdfY, $encoded);
    }

    private static function fmtNum(float $n): string
    {
        return number_format($n, 2, '.', '');
    }

    private static function signalSwedishLabel(string $signal): string
    {
        return match (strtoupper(trim($signal))) {
            'POSITIVE' => 'Positiv',
            'NEGATIVE' => 'Negativ',
            default    => 'Neutral',
        };
    }
}
