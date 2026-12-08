<?php

namespace Tests\Unit;

use App\Auth\PermissionCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LegacyRoleMappingTest extends TestCase
{
    #[DataProvider('legacyRoles')]
    public function test_legacy_roles_map_to_catalogue_roles(?string $legacyRole, string $expected): void
    {
        $this->assertSame($expected, PermissionCatalogue::roleKeyForLegacyRole($legacyRole));
    }

    /** @return array<string, array{?string, string}> */
    public static function legacyRoles(): array
    {
        return [
            'admin' => ['admin', 'admin'],
            'member' => ['member', 'viewer'],
            'viewer' => ['viewer', 'viewer'],
            'unknown value' => ['owner', 'viewer'],
            'missing value' => [null, 'viewer'],
        ];
    }

    public function test_every_mapped_role_exists_in_the_catalogue(): void
    {
        foreach (['admin', 'member', 'viewer'] as $legacyRole) {
            $this->assertArrayHasKey(PermissionCatalogue::roleKeyForLegacyRole($legacyRole), PermissionCatalogue::roles());
        }
    }

    public function test_the_administrator_role_holds_every_permission(): void
    {
        $this->assertSame(
            array_keys(PermissionCatalogue::permissions()),
            PermissionCatalogue::roles()['admin']['permissions'],
        );
    }

    public function test_every_granted_permission_is_in_the_catalogue(): void
    {
        $keys = array_keys(PermissionCatalogue::permissions());

        foreach (PermissionCatalogue::roles() as $role) {
            $this->assertSame([], array_diff($role['permissions'], $keys));
        }
    }
}
