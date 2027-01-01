<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

/**
 * Central säkerhetsvakt för Multi-Tenant-isolering, 3-nivåers RBAC och CSRF-skydd.
 * Hämtar alltid active_family_id från serververifierad PHP-session — aldrig från klientparametrar.
 */
final class TenantGuard
{
    /**
     * Kräver en giltig, aktiv session och returnerar serververifierad TenantContext.
     */
    public static function requireAuth(bool $enforceCsrf = true): TenantContext
    {
        $ctx = Auth::currentContext();
        if ($ctx === null) {
            Response::error('Inloggning krävs. Din session har löpt ut eller saknas.', 401, 'UNAUTHENTICATED');
        }

        if ($enforceCsrf) {
            self::verifyCsrfIfMutating($ctx);
        }

        return $ctx;
    }

    /**
     * Kräver SYSTEM_ADMIN-behörighet (för /api/sysadmin/*).
     */
    public static function requireSystemAdmin(bool $enforceCsrf = true): TenantContext
    {
        $ctx = self::requireAuth($enforceCsrf);
        if (!$ctx->isSystemAdmin) {
            Response::error('Åtkomst nekad. Kräver SYSTEM_ADMIN-behörighet.', 403, 'FORBIDDEN_SYSADMIN_ONLY');
        }

        return $ctx;
    }

    /**
     * Kräver aktiv familjekontext (FAMILY_ADMIN eller FAMILY_MEMBER) låst till sessionens family_id.
     */
    public static function requireFamilyContext(bool $enforceCsrf = true): TenantContext
    {
        $ctx = self::requireAuth($enforceCsrf);
        if ($ctx->activeFamilyId === null || $ctx->familyRole === null) {
            Response::error('Ingen aktiv familj är kopplad till din session.', 403, 'NO_ACTIVE_FAMILY');
        }

        return $ctx;
    }

    /**
     * Kräver FAMILY_ADMIN-behörighet inom den egna sessionens family_id.
     */
    public static function requireFamilyAdmin(bool $enforceCsrf = true): TenantContext
    {
        $ctx = self::requireFamilyContext($enforceCsrf);
        if (!$ctx->isFamilyAdmin()) {
            Response::error('Åtkomst nekad. Kräver behörigheten Familjeadministratör.', 403, 'FORBIDDEN_FAMILY_ADMIN_ONLY');
        }

        return $ctx;
    }

    /**
     * Verifierar X-CSRF-Token på alla muterande HTTP-anrop (POST, PUT, PATCH, DELETE).
     */
    public static function verifyCsrfIfMutating(TenantContext $ctx): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        $headerToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($headerToken === '' || !hash_equals($ctx->csrfToken, $headerToken)) {
            Response::error('Ogiltig eller saknad CSRF-token. Ladda om sidan och försök igen.', 403, 'INVALID_CSRF_TOKEN');
        }
    }

    /**
     * Släpper PHP:s exklusiva fil-/sessionslås på rena läsande GET-endpoints
     * så parallella anrop från SPA:n aldrig köar efter varandra.
     */
    public static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * Defense-in-depth: verifierar att en hämtad databasrad verkligen tillhör sessionens family_id.
     *
     * @param array<string, mixed> $row
     */
    public static function assertRowBelongsToTenant(TenantContext $ctx, array $row, string $column = 'family_id'): void
    {
        $expectedFamilyId = $ctx->requireFamilyId();
        $rowFamilyId = isset($row[$column]) ? (int) $row[$column] : 0;

        if ($rowFamilyId !== $expectedFamilyId) {
            Response::error('Åtkomst nekad till resurs utanför din familj.', 403, 'TENANT_ISOLATION_VIOLATION');
        }
    }
}
