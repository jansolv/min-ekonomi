<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use RuntimeException;

/**
 * Oföränderligt sessions- och tenant-kontextobjekt.
 * Skapas enbart av Auth/TenantGuard från serververifierad PHP-session — aldrig från klientparametrar.
 */
final readonly class TenantContext
{
    public const ROLE_SYSTEM_ADMIN = 'SYSTEM_ADMIN';
    public const ROLE_FAMILY_ADMIN = 'FAMILY_ADMIN';
    public const ROLE_FAMILY_MEMBER = 'FAMILY_MEMBER';

    public function __construct(
        public int $userId,
        public string $email,
        public string $displayName,
        public bool $isSystemAdmin,
        public ?int $activeFamilyId,
        public ?string $activeFamilyName,
        public ?string $familyRole,
        public int $idleTimeoutMinutes,
        public string $csrfToken
    ) {
    }

    public function requireFamilyId(): int
    {
        if ($this->activeFamilyId === null || $this->activeFamilyId <= 0) {
            throw new RuntimeException('Ingen aktiv familj (tenant) finns i sessionen.');
        }

        return $this->activeFamilyId;
    }

    public function isFamilyAdmin(): bool
    {
        return $this->activeFamilyId !== null && $this->familyRole === self::ROLE_FAMILY_ADMIN;
    }

    public function isFamilyMember(): bool
    {
        return $this->activeFamilyId !== null && $this->familyRole === self::ROLE_FAMILY_MEMBER;
    }

    public function actorRole(): string
    {
        if ($this->familyRole !== null) {
            return $this->familyRole;
        }
        return $this->isSystemAdmin ? self::ROLE_SYSTEM_ADMIN : 'USER';
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'user_id'              => $this->userId,
            'email'                => $this->email,
            'display_name'         => $this->displayName,
            'is_system_admin'      => $this->isSystemAdmin,
            'active_family_id'     => $this->activeFamilyId,
            'active_family_name'   => $this->activeFamilyName,
            'family_role'          => $this->familyRole,
            'idle_timeout_minutes' => $this->idleTimeoutMinutes,
        ];
    }
}
