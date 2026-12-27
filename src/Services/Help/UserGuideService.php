<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Help;

use MinEkonomi\Core\AppVersion;
use RuntimeException;

/**
 * Läser docs/anvandarguide.md och konverterar deterministiskt och XSS-säkert
 * till semantisk HTML med automatisk innehållsförteckning och hopfällbar ändringshistorik.
 *
 * Ren PHP 8.2+ utan externa beroenden.
 */
final class UserGuideService
{
    private const ALLOWED_SPA_ROUTES = [
        '/transactions',
        '/budget',
        '/investments',
        '/pension',
        '/news',
        '/import',
        '/chat',
        '/admin',
        '/sysadmin',
    ];

    private string $guidePath;

    public function __construct(?string $guidePath = null)
    {
        $this->guidePath = $guidePath ?? (dirname(__DIR__, 3) . '/docs/anvandarguide.md');
    }

    /**
     * Läser och renderar användarguiden från disk.
     *
     * @return array{
     *   title: string,
     *   doc_version: string,
     *   app_version: string,
     *   updated_at: string,
     *   toc: list<array{id: string, level: int, title: string, is_admin: bool}>,
     *   html: string
     * }
     */
    public function getGuide(): array
    {
        if (!is_file($this->guidePath)) {
            throw new RuntimeException('Användarhandledningen saknas på servern.');
        }

        // Använd file_get_contents direkt utan is_readable()-spärr (kompatibilitet med Windows-sandbox).
        $raw = @file_get_contents($this->guidePath);
        if ($raw === false) {
            throw new RuntimeException('Kunde inte läsa användarhandledningen.');
        }

        $parsed = $this->renderMarkdown($raw);

        return [
            'title'       => $parsed['title'],
            'doc_version' => $parsed['doc_version'],
            'app_version' => AppVersion::current(),
            'updated_at'  => $parsed['updated_at'],
            'toc'         => $parsed['toc'],
            'html'        => $parsed['html'],
        ];
    }

    /**
     * Konverterar Markdown deterministiskt och XSS-säkert till HTML.
     *
     * @return array{
     *   title: string,
     *   doc_version: string,
     *   updated_at: string,
     *   toc: list<array{id: string, level: int, title: string, is_admin: bool}>,
     *   html: string
     * }
     */
    public function renderMarkdown(string $markdown): array
    {
        // Ta bort eventuell UTF-8 BOM och normalisera radbrytningar.
        if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $normalized);
        $totalLines = count($lines);

        $title = 'Användarguide: Min Ekonomi';
        $docVersion = '';
        $updatedAt = '';
        $startIndex = 0;

        // Hoppa över inledande tomma rader.
        while ($startIndex < $totalLines && trim($lines[$startIndex]) === '') {
            $startIndex++;
        }

        // Extrahera huvudrubrik (# ...) och metadata-block (> **Version:** ...) om båda finns överst.
        $hasTopH1 = false;
        $hasTopMeta = false;
        $h1Index = -1;
        $metaIndex = -1;
        $h1Version = '';

        if ($startIndex < $totalLines && preg_match('/^#\s+(.+)$/', trim($lines[$startIndex]), $m) === 1) {
            $hasTopH1 = true;
            $h1Index = $startIndex;
            $rawTitle = trim($m[1]);
            if (preg_match('/^(.*?)\s*\((v[0-9]+(?:\.[0-9]+)*)\)\s*$/', $rawTitle, $tm) === 1) {
                $title = trim($tm[1]);
                $h1Version = $tm[2];
            } else {
                $title = $rawTitle;
            }

            $probe = $startIndex + 1;
            while ($probe < $totalLines && trim($lines[$probe]) === '') {
                $probe++;
            }

            if ($probe < $totalLines && preg_match('/^>\s*\*\*Version:\*\*\s*(v?[0-9]+(?:\.[0-9]+)*)/i', trim($lines[$probe]), $vm) === 1) {
                $hasTopMeta = true;
                $metaIndex = $probe;
                $ver = trim($vm[1]);
                $docVersion = str_starts_with(strtolower($ver), 'v') ? $ver : ('v' . $ver);
                if (preg_match('/\*\*Senast uppdaterad:\*\*\s*([0-9]{4}-[0-9]{2}-[0-9]{2})/i', $lines[$probe], $dm) === 1) {
                    $updatedAt = $dm[1];
                }
            }
        }

        if ($docVersion === '' && $h1Version !== '') {
            $docVersion = $h1Version;
        }

        $bodyStart = ($hasTopH1 && $hasTopMeta) ? ($metaIndex + 1) : 0;
        $mainLines = [];
        $changelogLines = [];
        $inChangelog = false;
        $changelogTitle = 'Ändringshistorik';
        $changelogFence = false;

        for ($i = $bodyStart; $i < $totalLines; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if (preg_match('/^```/', $trimmed) === 1) {
                $changelogFence = !$changelogFence;
            }

            if (!$changelogFence && preg_match('/^##\s+(.+)$/', $trimmed, $hm) === 1) {
                $plainH2 = $this->stripMarkdown(trim($hm[1]));
                if (mb_strtolower($plainH2, 'UTF-8') === 'ändringshistorik' || mb_strtolower($plainH2, 'UTF-8') === 'andringshistorik') {
                    $inChangelog = true;
                    $changelogTitle = $plainH2;
                    continue;
                } elseif ($inChangelog) {
                    $inChangelog = false;
                }
            }

            if ($inChangelog) {
                $changelogLines[] = $line;
            } else {
                $mainLines[] = $line;
            }
        }

        $usedIds = [];
        $toc = [];

        $mainHtml = $this->renderBlocks($mainLines, $usedIds, $toc, true);

        if ($changelogLines !== []) {
            $changelogToc = [];
            $changelogId = $this->slugifyHeading($changelogTitle, $usedIds);
            $changelogBody = $this->renderBlocks($changelogLines, $usedIds, $changelogToc, false);
            $safeChangelogTitle = $this->escapeHtml($changelogTitle);

            $mainHtml .= "\n" . '<details class="guide-changelog" id="' . $changelogId . '">'
                . '<summary class="guide-changelog-summary">' . $safeChangelogTitle . '</summary>'
                . '<div class="guide-changelog-body">' . $changelogBody . '</div>'
                . '</details>';
        }

        return [
            'title'       => $title,
            'doc_version' => $docVersion,
            'updated_at'  => $updatedAt,
            'toc'         => $toc,
            'html'        => $mainHtml,
        ];
    }

    /**
     * @param list<string> $lines
     * @param array<string, int> $usedIds
     * @param list<array{id: string, level: int, title: string, is_admin: bool}> $toc
     */
    private function renderBlocks(array $lines, array &$usedIds, array &$toc, bool $collectToc): string
    {
        $out = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;
                continue;
            }

            // Kodblock (```...```)
            if (preg_match('/^```([A-Za-z0-9_-]*)\s*$/', $trimmed, $cm) === 1) {
                $lang = strtolower($cm[1]);
                $codeLines = [];
                $i++;
                while ($i < $count && preg_match('/^```\s*$/', trim($lines[$i])) !== 1) {
                    $codeLines[] = $lines[$i];
                    $i++;
                }
                if ($i < $count) {
                    $i++; // Hoppa över stängande ```
                }
                $langAttr = $lang !== '' ? ' class="language-' . $this->escapeHtml($lang) . '"' : '';
                $escapedCode = $this->escapeHtml(implode("\n", $codeLines));
                $out[] = '<pre class="guide-code-block"><code' . $langAttr . '>' . $escapedCode . '</code></pre>';
                continue;
            }

            // Horisontell linje
            if (preg_match('/^(?:---+|\*\*\*+|___+)\s*$/', $trimmed) === 1) {
                $out[] = '<hr class="guide-hr">';
                $i++;
                continue;
            }

            // Rubriker H1–H4
            if (preg_match('/^(#{1,4})\s+(.+)$/', $trimmed, $hm) === 1) {
                $level = strlen($hm[1]);
                $rawHeading = trim($hm[2]);
                $plainHeading = $this->stripMarkdown($rawHeading);
                $id = $this->slugifyHeading($plainHeading, $usedIds);
                $isAdmin = $this->isAdminOnlyHeading($plainHeading);

                $formattedHeading = $this->formatInline($rawHeading);
                $badgeHtml = $isAdmin
                    ? ' <span class="guide-role-badge">Endast SYSTEM_ADMIN</span>'
                    : '';

                if ($collectToc && ($level === 2 || $level === 3)) {
                    $toc[] = [
                        'id'       => $id,
                        'level'    => $level,
                        'title'    => $plainHeading,
                        'is_admin' => $isAdmin,
                    ];
                }

                $out[] = '<h' . $level . ' id="' . $id . '" class="guide-heading guide-h' . $level . '">'
                    . $formattedHeading
                    . $badgeHtml
                    . '</h' . $level . '>';
                $i++;
                continue;
            }

            // Blockcitat (> ...)
            if (preg_match('/^>\s?(.*)$/', $trimmed, $bm) === 1) {
                $quoteLines = [];
                while ($i < $count && preg_match('/^>\s?(.*)$/', trim($lines[$i]), $qm) === 1) {
                    $quoteLines[] = $qm[1];
                    $i++;
                }
                $innerToc = [];
                $quoteHtml = $this->renderBlocks($quoteLines, $usedIds, $innerToc, false);
                $out[] = '<blockquote class="guide-callout">' . $quoteHtml . '</blockquote>';
                continue;
            }

            // GFM-tabell (rubrikrad + separatorrad | :--- | --- |)
            if (
                $i + 1 < $count
                && str_contains($trimmed, '|')
                && $this->isTableSeparator(trim($lines[$i + 1]))
            ) {
                $headers = $this->parseTableRow($trimmed);
                $alignments = $this->parseTableAlignments(trim($lines[$i + 1]), count($headers));
                $i += 2;

                $bodyRows = [];
                while ($i < $count) {
                    $rowTrimmed = trim($lines[$i]);
                    if ($rowTrimmed === '' || !str_contains($rowTrimmed, '|')) {
                        break;
                    }
                    $bodyRows[] = $this->parseTableRow($rowTrimmed);
                    $i++;
                }

                $thead = '<thead><tr>';
                foreach ($headers as $colIdx => $cell) {
                    $align = $alignments[$colIdx] ?? 'left';
                    $thead .= '<th style="text-align:' . $align . '">' . $this->formatInline($cell) . '</th>';
                }
                $thead .= '</tr></thead>';

                $tbody = '<tbody>';
                foreach ($bodyRows as $row) {
                    $tbody .= '<tr>';
                    foreach ($headers as $colIdx => $_unused) {
                        $align = $alignments[$colIdx] ?? 'left';
                        $cellVal = $row[$colIdx] ?? '';
                        $tbody .= '<td style="text-align:' . $align . '">' . $this->formatInline($cellVal) . '</td>';
                    }
                    $tbody .= '</tr>';
                }
                $tbody .= '</tbody>';

                $out[] = '<div class="guide-table-wrap"><table class="guide-table">' . $thead . $tbody . '</table></div>';
                continue;
            }

            // Punktlistor & numrerade listor (med nästlingsstöd via indenteringsstack)
            if ($this->matchListLine($line) !== null) {
                $listLines = [];
                while ($i < $count) {
                    $cur = $lines[$i];
                    if (trim($cur) === '') {
                        // Behåll tom rad endast om nästa icke-tomma rad är indenterad listrad.
                        $nextIdx = $i + 1;
                        if ($nextIdx < $count && $this->matchListLine($lines[$nextIdx]) !== null) {
                            $i++;
                            continue;
                        }
                        break;
                    }
                    if ($this->matchListLine($cur) !== null) {
                        $listLines[] = $cur;
                        $i++;
                        continue;
                    }
                    break;
                }
                $out[] = $this->renderNestedList($listLines);
                continue;
            }

            // Vanligt textstycke (slå ihop efterföljande vanliga rader)
            $paraLines = [];
            while ($i < $count) {
                $cur = $lines[$i];
                $curTrim = trim($cur);
                if ($curTrim === '') {
                    break;
                }
                if (
                    preg_match('/^(#{1,4})\s+/', $curTrim) === 1
                    || preg_match('/^```/', $curTrim) === 1
                    || preg_match('/^>\s?/', $curTrim) === 1
                    || preg_match('/^(?:---+|\*\*\*+|___+)\s*$/', $curTrim) === 1
                    || $this->matchListLine($cur) !== null
                ) {
                    break;
                }
                if (
                    $i + 1 < $count
                    && str_contains($curTrim, '|')
                    && $this->isTableSeparator(trim($lines[$i + 1]))
                ) {
                    break;
                }
                $paraLines[] = $this->formatInline($curTrim);
                $i++;
            }

            if ($paraLines !== []) {
                $out[] = '<p>' . implode('<br>', $paraLines) . '</p>';
            }
        }

        return implode("\n", $out);
    }

    /**
     * @return array{type: 'ul'|'ol', indent: int, content: string}|null
     */
    private function matchListLine(string $line): ?array
    {
        $expanded = str_replace("\t", '  ', $line);
        if (preg_match('/^(\s*)([-*])\s+(.*)$/', $expanded, $m) === 1) {
            return [
                'type'    => 'ul',
                'indent'  => strlen($m[1]),
                'content' => $m[3],
            ];
        }
        if (preg_match('/^(\s*)\d+[.)]\s+(.*)$/', $expanded, $m) === 1) {
            return [
                'type'    => 'ol',
                'indent'  => strlen($m[1]),
                'content' => $m[2],
            ];
        }
        return null;
    }

    /**
     * @param list<string> $listLines
     */
    private function renderNestedList(array $listLines): string
    {
        $html = '';
        /** @var list<array{type: 'ul'|'ol', indent: int}> $stack */
        $stack = [];

        foreach ($listLines as $line) {
            $item = $this->matchListLine($line);
            if ($item === null) {
                continue;
            }

            $type = $item['type'];
            $indent = $item['indent'];
            $content = $this->formatInline($item['content']);

            if ($stack === []) {
                $stack[] = ['type' => $type, 'indent' => $indent];
                $html .= '<' . $type . '><li>' . $content;
                continue;
            }

            $top = $stack[count($stack) - 1];

            if ($indent > $top['indent']) {
                // Öppna underlista inuti föregående <li>.
                $stack[] = ['type' => $type, 'indent' => $indent];
                $html .= '<' . $type . '><li>' . $content;
                continue;
            }

            // Stäng djupare nivåer.
            while (count($stack) > 1 && $indent < $stack[count($stack) - 1]['indent']) {
                $closed = array_pop($stack);
                $html .= '</li></' . $closed['type'] . '>';
            }

            $top = $stack[count($stack) - 1];
            if ($top['type'] !== $type) {
                // Byte mellan ul/ol på samma nivå.
                $closed = array_pop($stack);
                $html .= '</li></' . $closed['type'] . '>';
                $stack[] = ['type' => $type, 'indent' => $indent];
                $html .= '<' . $type . '><li>' . $content;
            } else {
                $html .= '</li><li>' . $content;
            }
        }

        while ($stack !== []) {
            $closed = array_pop($stack);
            $html .= '</li></' . $closed['type'] . '>';
        }

        return $html;
    }

    private function isTableSeparator(string $line): bool
    {
        if (!str_contains($line, '|') && !str_contains($line, '-')) {
            return false;
        }
        $cells = $this->parseTableRow($line);
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $cell) {
            if (preg_match('/^:?-{2,}:?$/', trim($cell)) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<string>
     */
    private function parseTableRow(string $line): array
    {
        $trimmed = trim($line);
        if (str_starts_with($trimmed, '|')) {
            $trimmed = substr($trimmed, 1);
        }
        if (str_ends_with($trimmed, '|')) {
            $trimmed = substr($trimmed, 0, -1);
        }

        // Splittra på oescapade |-tecken.
        $parts = preg_split('/(?<!\\\\)\|/', $trimmed);
        if ($parts === false) {
            return [];
        }

        $cells = [];
        foreach ($parts as $part) {
            $cells[] = trim(str_replace('\|', '|', $part));
        }
        return $cells;
    }

    /**
     * @return list<string>
     */
    private function parseTableAlignments(string $sepLine, int $expectedCount): array
    {
        $cells = $this->parseTableRow($sepLine);
        $alignments = [];
        for ($i = 0; $i < $expectedCount; $i++) {
            $c = trim($cells[$i] ?? '');
            $left = str_starts_with($c, ':');
            $right = str_ends_with($c, ':');
            if ($left && $right) {
                $alignments[] = 'center';
            } elseif ($right) {
                $alignments[] = 'right';
            } else {
                $alignments[] = 'left';
            }
        }
        return $alignments;
    }

    /**
     * Inline-formatering med strikt HTML-escaping FÖRE Markdown-tolkning.
     */
    public function formatInline(string $raw): string
    {
        $codePlaceholders = [];

        // 1. Extrahera inline-kod (`...`) först så innehållet aldrig tolkas som Markdown.
        $withTokens = preg_replace_callback('/`([^`]+)`/', function (array $m) use (&$codePlaceholders): string {
            $idx = count($codePlaceholders);
            $token = "\x02CODE" . $idx . "\x03";
            $codeRaw = $m[1];
            $escaped = $this->escapeHtml($codeRaw);

            if (in_array($codeRaw, self::ALLOWED_SPA_ROUTES, true)) {
                $codePlaceholders[$token] = '<a href="' . $escaped . '" data-guide-spa-link="1" class="guide-route-chip">' . $escaped . '</a>';
            } else {
                $codePlaceholders[$token] = '<code>' . $escaped . '</code>';
            }
            return $token;
        }, $raw);

        if ($withTokens === null) {
            $withTokens = $raw;
        }

        // 2. HTML-escapa ALL återstående råtext före Markdown-formatering.
        $escaped = $this->escapeHtml($withTokens);

        // 3. Rendera enbart säkra länkar (#..., /... men ej //..., samt https://...).
        $escaped = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function (array $m): string {
            $label = $m[1];
            $urlEscaped = $m[2];
            $urlRaw = html_entity_decode($urlEscaped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $urlTrimmed = trim($urlRaw);

            // Blockera kontrolltecken/mellanslag och farliga scheman.
            if ($urlTrimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $urlTrimmed) === 1) {
                return $label;
            }

            $isAnchor = str_starts_with($urlTrimmed, '#');
            $isRelative = str_starts_with($urlTrimmed, '/') && !str_starts_with($urlTrimmed, '//');
            $isHttps = (bool) preg_match('/^https:\/\//i', $urlTrimmed);

            if (!$isAnchor && !$isRelative && !$isHttps) {
                return $label;
            }

            $safeHref = $this->escapeHtml($urlTrimmed);

            if ($isHttps) {
                return '<a href="' . $safeHref . '" target="_blank" rel="noopener noreferrer" class="guide-ext-link">' . $label . '</a>';
            }
            if ($isRelative) {
                return '<a href="' . $safeHref . '" data-guide-spa-link="1" class="guide-spa-link">' . $label . '</a>';
            }
            return '<a href="' . $safeHref . '" class="guide-anchor-link">' . $label . '</a>';
        }, $escaped) ?? $escaped;

        // 4. Fetstil (**...**) och kursiv stil (*...*).
        $escaped = preg_replace('/\*\*([^*\n]+?)\*\*/u', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!\*)\*([^*\s\n](?:[^*\n]*[^*\s\n])?)\*(?!\*)/u', '<em>$1</em>', $escaped) ?? $escaped;

        // 5. Återställ inline-kod.
        if ($codePlaceholders !== []) {
            $escaped = strtr($escaped, $codePlaceholders);
        }

        return $escaped;
    }

    private function stripMarkdown(string $text): string
    {
        $stripped = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text) ?? $text;
        $stripped = str_replace(['**', '__', '`'], '', $stripped);
        $stripped = preg_replace('/(?<!\w)\*|\*(?!\w)/u', '', $stripped) ?? $stripped;
        return trim($stripped);
    }

    private function isAdminOnlyHeading(string $plainHeading): bool
    {
        $lower = mb_strtolower($plainHeading, 'UTF-8');
        return str_contains($lower, 'systemadministration') || str_contains($lower, 'endast system_admin');
    }

    /**
     * @param array<string, int> $usedIds
     */
    private function slugifyHeading(string $plainTitle, array &$usedIds): string
    {
        $transliterated = strtr($plainTitle, [
            'å' => 'a', 'ä' => 'a', 'Å' => 'a', 'Ä' => 'a',
            'ö' => 'o', 'Ö' => 'o',
            'é' => 'e', 'É' => 'e',
            'ü' => 'u', 'Ü' => 'u',
        ]);
        $lower = strtolower($transliterated);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $lower) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'avsnitt';
        }

        if (!isset($usedIds[$slug])) {
            $usedIds[$slug] = 1;
            return $slug;
        }

        $usedIds[$slug]++;
        $candidate = $slug . '-' . $usedIds[$slug];
        while (isset($usedIds[$candidate])) {
            $usedIds[$slug]++;
            $candidate = $slug . '-' . $usedIds[$slug];
        }
        $usedIds[$candidate] = 1;
        return $candidate;
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
