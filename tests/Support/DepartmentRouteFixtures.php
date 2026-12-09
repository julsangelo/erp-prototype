<?php

namespace Tests\Support;

use App\Models\Department;

/**
 * Route permission matrix rows for Settings > Departments (routes/purchasing.php), with the URL and
 * payload each route needs. Hooked into RoutePermissionMatrixTest right after the purchasing rows.
 */
final class DepartmentRouteFixtures
{
    /** @return array<string, array{string, string}> */
    public static function matrix(): array
    {
        return [
            'settings.departments.index' => ['get', 'settings.departments.manage'],
            'settings.departments.store' => ['post', 'settings.departments.manage'],
            'settings.departments.update' => ['put', 'settings.departments.manage'],
        ];
    }

    public static function handles(string $name): bool
    {
        return array_key_exists($name, self::matrix());
    }

    public static function url(string $name): string
    {
        return $name === 'settings.departments.update'
            ? route($name, Department::factory()->create(['code' => 'MTX-DEPT']))
            : route($name);
    }

    /** @return array<string, mixed> */
    public static function payload(string $name): array
    {
        return match ($name) {
            'settings.departments.store' => ['code' => 'MATRIX', 'name' => 'Matrix department'],
            'settings.departments.update' => ['code' => 'MTX-DEPT', 'name' => 'Matrix department', 'status' => 'active'],
            default => [],
        };
    }
}
