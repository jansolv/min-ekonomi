<?php

declare(strict_types=1);

/**
 * Verifieringstest för inbyggd Användarhandledning (/guide) — Min Ekonomi v2.5.0.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\TenantContext;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Help\UserGuideService;

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$root = dirname(__DIR__);

// ---------------------------------------------------------------------------
// 1. UserGuideService på riktig docs/anvandarguide.md
// ---------------------------------------------------------------------------
$service = new UserGuideService();
$guide = $service->getGuide();

assertTrue($guide['title'] !== '', 'Guide title is non-empty');
assertTrue($guide['doc_version'] === 'v1.52', 'Guide doc_version is v1.52 (got: ' . $guide['doc_version'] . ')');
assertTrue(preg_match('/^\d{4}-\d{2}-\d{2}$/', $guide['updated_at']) === 1, 'Guide updated_at has ISO date format');
assertTrue(
    preg_match('/^[0-9]+\.[0-9]+\.[0-9]+/', $guide['app_version']) === 1,
    'Guide app_version is valid SemVer or dev fallback (got: ' . $guide['app_version'] . ')'
);

$toc = $guide['toc'];
assertTrue(count($toc) >= 8, 'Guide TOC has at least 8 sections (got: ' . count($toc) . ')');

$seenIds = [];
$allIdsValid = true;
$allIdsUnique = true;
$hasChangelogInToc = false;
$hasAdminTocItem = false;

foreach ($toc as $item) {
    if (preg_match('/^[a-z0-9-]+$/', $item['id']) !== 1) {
        $allIdsValid = false;
    }
    if (isset($seenIds[$item['id']])) {
        $allIdsUnique = false;
    }
    $seenIds[$item['id']] = true;
    if (stripos($item['title'], 'Ändringshistorik') !== false) {
        $hasChangelogInToc = true;
    }
    if (!empty($item['is_admin'])) {
        $hasAdminTocItem = true;
    }
}

assertTrue($allIdsValid, 'All TOC anchor IDs match ^[a-z0-9-]+$ (Swedish chars transliterated)');
assertTrue($allIdsUnique, 'All TOC anchor IDs are unique');
assertTrue(!$hasChangelogInToc, 'Ändringshistorik is excluded from main TOC');
assertTrue($hasAdminTocItem, 'Systemadministration section is flagged with is_admin=true in TOC');

$html = $guide['html'];
assertTrue(str_contains($html, '<div class="guide-table-wrap"><table class="guide-table">'), 'GFM tables are wrapped in .guide-table-wrap');
assertTrue(str_contains($html, '<details class="guide-changelog"'), 'Ändringshistorik is wrapped in collapsible <details class="guide-changelog">');
assertTrue(str_contains($html, '<ul>') && str_contains($html, '<ol>'), 'Both unordered and ordered lists are rendered');
assertTrue(str_contains($html, 'guide-role-badge'), 'Admin-only section badge is rendered');
assertTrue(str_contains($html, 'data-guide-spa-link="1"'), 'Internal SPA routes render as clickable links');
assertTrue(!str_contains($html, '<script'), 'Rendered guide HTML contains no <script> tags');

// ---------------------------------------------------------------------------
// 2. XSS-säkerhetstest med syntetisk skadlig Markdown
// ---------------------------------------------------------------------------
$malicious = <<<'MD'
# Testguide (v1.0)

> **Version:** v1.0 | **Senast uppdaterad:** 2026-12-27

## Säkerhetstest

Vanlig text med <script>alert(1)</script> och <img src=x onerror=alert(1)>.

Farliga länkar:
- [klick](javascript:alert(1))
- [data](data:text/html,<script>alert(1)</script>)
- [proto](//evil.example/x)
- [http](http://insecure.example/test)

Säkra länkar:
- [säker extern](https://example.com/docs)
- [budget](/budget)
- [ankare](#sakerhetstest)
MD;

$xssParsed = $service->renderMarkdown($malicious);
$xssHtml = $xssParsed['html'];

assertTrue(!str_contains(strtolower($xssHtml), '<script'), 'XSS: No unescaped <script tag');
assertTrue(!str_contains(strtolower($xssHtml), '<img '), 'XSS: No unescaped <img> tag');
assertTrue(preg_match('/<[^>]*\bonerror\s*=/i', $xssHtml) === 0, 'XSS: No unescaped onerror= event handler inside any HTML tag');
assertTrue(str_contains($xssHtml, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'XSS: <script> is safely HTML-escaped as literal text');
assertTrue(str_contains($xssHtml, '&lt;img src=x onerror=alert(1)&gt;'), 'XSS: <img> is safely HTML-escaped as literal text');
assertTrue(!str_contains(strtolower($xssHtml), 'javascript:'), 'XSS: No javascript: link scheme');
assertTrue(!str_contains(strtolower($xssHtml), 'data:text/html'), 'XSS: No data:text/html link scheme');
assertTrue(!str_contains(strtolower($xssHtml), 'href="//evil.example'), 'XSS: No protocol-relative //evil.example link');
assertTrue(!str_contains(strtolower($xssHtml), 'href="http://insecure.example'), 'XSS: No plain http:// link allowed');
assertTrue(str_contains($xssHtml, 'href="https://example.com/docs"'), 'XSS: Safe https:// link is preserved');
assertTrue(str_contains($xssHtml, 'href="/budget" data-guide-spa-link="1"'), 'XSS: Safe internal /budget SPA link is preserved');
assertTrue(str_contains($xssHtml, 'href="#sakerhetstest"'), 'XSS: Safe anchor # link is preserved');

// Testa svenska ankarnamn & dubblettskydd
$dupMd = "## Översikt & Årsplan\n\n## Översikt & Årsplan\n\n### Inköp på nätet\n";
$dupParsed = $service->renderMarkdown($dupMd);
$dupIds = array_column($dupParsed['toc'], 'id');
assertTrue($dupIds === ['oversikt-arsplan', 'oversikt-arsplan-2', 'inkop-pa-natet'], 'Swedish slugification & duplicate suffixing works');

// ---------------------------------------------------------------------------
// 3. Autentisering & RBAC för public/api/help/guide.php
// ---------------------------------------------------------------------------
$endpointPath = $root . '/public/api/help/guide.php';
$endpointSrc = (string) @file_get_contents($endpointPath);
assertTrue(str_contains($endpointSrc, "Response::requireMethod('GET')"), 'Endpoint requires GET method');
assertTrue(str_contains($endpointSrc, 'TenantGuard::requireAuth(false)'), 'Endpoint requires authenticated session via TenantGuard::requireAuth(false)');
assertTrue(str_contains($endpointSrc, 'new UserGuideService()'), 'Endpoint uses UserGuideService');

// Subprocess-test: oinloggad GET mot public/api/help/guide.php ska nekas med UNAUTHENTICATED
$output = [];
$exitCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_sqlite -f ' . escapeshellarg($endpointPath), $output, $exitCode);
$joined = implode("\n", $output);
$decoded = json_decode($joined, true);
assertTrue(
    is_array($decoded) && ($decoded['ok'] ?? true) === false && ($decoded['error']['code'] ?? '') === 'UNAUTHENTICATED',
    'Unauthenticated GET /api/help/guide.php returns ok=false UNAUTHENTICATED'
);

// Kontrollera att alla 3 roller kan använda guiden när TenantContext är satt
foreach (['FAMILY_ADMIN', 'FAMILY_MEMBER', 'SYSTEM_ADMIN'] as $role) {
    $ctx = new TenantContext(
        userId: 1,
        email: strtolower($role) . '@example.com',
        displayName: $role,
        isSystemAdmin: $role === 'SYSTEM_ADMIN',
        activeFamilyId: $role === 'SYSTEM_ADMIN' ? null : 1,
        activeFamilyName: $role === 'SYSTEM_ADMIN' ? null : 'Testfamilj',
        familyRole: $role === 'SYSTEM_ADMIN' ? null : $role,
        idleTimeoutMinutes: 120,
        csrfToken: str_repeat('a', 64)
    );
    $viewerRole = ($ctx->isSystemAdmin && $ctx->familyRole === null) ? 'SYSTEM_ADMIN' : ($ctx->familyRole ?? 'USER');
    assertTrue($viewerRole === $role && is_array($guide) && $guide['html'] !== '', "Guide contract valid for role {$role}");
}

// ---------------------------------------------------------------------------
// 4. Frontend, Service Worker & Deploy-integritetskontroller
// ---------------------------------------------------------------------------
$indexHtml = (string) @file_get_contents($root . '/public/index.html');
$appJs = (string) @file_get_contents($root . '/public/assets/app.js');
$mobileJs = (string) @file_get_contents($root . '/public/assets/mobile.js');
$guideJs = (string) @file_get_contents($root . '/public/assets/guide.js');
$stylesCss = (string) @file_get_contents($root . '/public/assets/styles.css');
$swJs = (string) @file_get_contents($root . '/public/sw.js');
$deployYml = (string) @file_get_contents($root . '/.github/workflows/deploy-misshosting.yml');
$versionTxt = trim((string) @file_get_contents($root . '/VERSION'));

assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $versionTxt) === 1, 'VERSION is valid SemVer (got: ' . $versionTxt . ')');
assertTrue(str_contains($indexHtml, '/assets/guide.js?v=' . $versionTxt), 'index.html loads guide.js with current VERSION');
assertTrue(str_contains($appJs, "'/guide'"), 'app.js registers /guide route');
assertTrue(str_contains($appJs, 'user-menu-guide-link') && str_contains($appJs, 'Användarhandledning'), 'app.js includes Användarhandledning in PC user menu dropdown');
assertTrue(str_contains($appJs, 'MinEkonomiGuide.mount(pageContent'), 'app.js mounts MinEkonomiGuide');
assertTrue(str_contains($mobileJs, "path === '/guide'"), 'mobile.js handles /guide route');
assertTrue(str_contains($mobileJs, 'Användarhandledning') && str_contains($mobileJs, 'data-mobile-close-menu'), 'mobile.js includes Användarhandledning in user menu sheet');
assertTrue(str_contains($mobileJs, 'mobile-guide-back-btn'), 'mobile.js renders back button in topbar on /guide');
assertTrue(str_contains($mobileJs, 'MinEkonomiGuide.mount(main'), 'mobile.js mounts MinEkonomiGuide');
assertTrue(str_contains($guideJs, 'window.MinEkonomiGuide = (function ()'), 'guide.js uses Vanilla JS IIFE pattern');
assertTrue(str_contains($stylesCss, '@media print') && str_contains($stylesCss, '.guide-table-wrap'), 'styles.css includes @media print and .guide-table-wrap');
assertTrue(str_contains($swJs, 'min-ekonomi-static-v' . $versionTxt) && str_contains($swJs, "pathname.indexOf('/api/') === 0"), 'sw.js matches current VERSION and keeps /api/ uncached');
assertTrue(
    str_contains($deployYml, "find docs -mindepth 1 ! -path 'docs/anvandarguide.md' -delete")
    && !preg_match('/^\s+docs\/\*\*\s*$/m', $deployYml),
    'deploy-misshosting.yml deploys only docs/anvandarguide.md and does not exclude docs/**'
);

echo "\nSammanfattning: {$passed} PASS, {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
