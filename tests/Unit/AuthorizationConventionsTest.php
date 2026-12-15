<?php

namespace Tests\Unit;

use App\Auth\PermissionCatalogue;
use App\Inventory\Enums\Feature;
use App\Purchasing\Enums\PurchasingFeature;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Guards the rule "policies check keys, never role names or ids".
 */
class AuthorizationConventionsTest extends TestCase
{
    public function test_app_code_never_compares_against_role_keys(): void
    {
        $roleKeys = array_merge(array_keys(PermissionCatalogue::roles()), ['member']);
        $allowed = ['Auth/PermissionCatalogue.php', 'Models/Role.php'];
        $offenders = [];

        foreach ($this->authorizationSources() as $path => $relative) {
            if (in_array($relative, $allowed, true)) {
                continue;
            }

            $code = (string) file_get_contents($path);

            foreach ($roleKeys as $key) {
                if (preg_match('/[\'"]'.preg_quote($key, '/').'[\'"]/', $code) === 1) {
                    $offenders[] = "{$relative} mentions role key '{$key}'";
                }
            }

            if (preg_match('/->role\s*(===|==|!==|!=)|role_id\s*(===|==|!==|!=)\s*\d|hasRole\(|isAdmin\(|UserRole::/', $code) === 1) {
                $offenders[] = "{$relative} compares a role";
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_every_gate_check_in_app_code_uses_a_catalogue_key(): void
    {
        $known = array_keys(PermissionCatalogue::permissions());
        $unknown = [];
        $checks = 0;

        foreach ($this->authorizationSources() as $path => $relative) {
            $code = (string) file_get_contents($path);
            preg_match_all('/(?:Gate::(?:allows|authorize|denies|forUser\([^)]*\)->allows)|hasPermission|can:)\(?[\'"]?([a-z_]+(?:\.[a-z_]+)+)/', $code, $matches);

            preg_match_all('/(?:Gate::any|->canAny)\(\[([^\]]*)\]/', $code, $any);
            preg_match_all("/'([a-z_]+(?:\.[a-z_]+)+)'/", implode(' ', $any[1]), $anyKeys);
            $matches[1] = [...$matches[1], ...$anyKeys[1]];

            $checks += count($matches[1]);

            foreach ($matches[1] as $key) {
                if (! in_array($key, $known, true)) {
                    $unknown[] = "{$relative}: {$key}";
                }
            }
        }

        $this->assertGreaterThan(5, $checks, 'The scan found no permission checks; the pattern is stale.');
        $this->assertSame([], $unknown);
    }

    public function test_sidebar_items_use_catalogue_keys_and_known_features(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/navigation.ts');
        $permissions = [1 => $this->navigationPermissions($source)];
        preg_match_all("/feature: '([^']+)'/", $source, $features);

        $this->assertNotEmpty($permissions[1]);
        $this->assertSame([], array_diff($permissions[1], array_keys(PermissionCatalogue::permissions())));
        $this->assertSame([], array_diff($features[1], array_map(fn ($case) => $case->value, Feature::cases())));
    }

    public function test_payroll_navigation_and_permissions_belong_to_human_resources(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/navigation.ts');

        $this->assertMatchesRegularExpression("/key: 'hr-payroll-activity',[^}]+group: 'Human Resources'/s", $source);
        $this->assertMatchesRegularExpression("/key: 'hr-payroll-groups',[^}]+group: 'Human Resources'/s", $source);
        $this->assertMatchesRegularExpression("/key: 'hr-employment-classifications',[^}]+group: 'Human Resources'/s", $source);
        $this->assertMatchesRegularExpression("/key: 'hr-payroll-runs',[^}]+group: 'Human Resources'/s", $source);
        $this->assertMatchesRegularExpression("/key: 'hr-payroll-components',[^}]+group: 'Human Resources'/s", $source);
        $this->assertStringNotContainsString('hr-setup', $source);
        $this->assertArrayNotHasKey('payroll', PermissionCatalogue::groups());
        foreach (PermissionCatalogue::permissions() as $key => $permission) {
            if (str_starts_with($key, 'hr.payroll.')) {
                $this->assertSame('hr', $permission['group']);
            }
        }
    }

    public function test_purchasing_sidebar_items_use_catalogue_keys_and_purchasing_features(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/purchasing-navigation.ts');
        $permissions = [1 => $this->navigationPermissions($source)];
        preg_match_all("/purchasingFeature: '([^']+)'/", $source, $features);
        preg_match_all("/(?<![A-Za-z])feature: '([^']+)'/", $source, $inventoryFeatures);

        $this->assertNotEmpty($permissions[1]);
        $this->assertSame([], array_diff($permissions[1], array_keys(PermissionCatalogue::permissions())));
        $this->assertSame([], array_diff($features[1], array_map(fn ($case) => $case->value, PurchasingFeature::cases())));
        $this->assertSame([], array_diff($inventoryFeatures[1], array_map(fn ($case) => $case->value, Feature::cases())));
    }

    /** @return list<string> every key in `permission: 'x'` or `permission: ['x', 'y']` */
    private function navigationPermissions(string $source): array
    {
        preg_match_all("/permission: (\[[^\]]*\]|'[^']+')/", $source, $found);
        preg_match_all("/'([^']+)'/", implode(' ', $found[1]), $keys);

        return $keys[1];
    }

    /** @return iterable<string, string> */
    private function authorizationSources(): iterable
    {
        $root = dirname(__DIR__, 2);
        yield from $this->files($root.'/app', 'php');
        foreach ($this->files($root.'/routes', 'php') as $path => $relative) {
            if ($relative !== 'console.php') {
                yield $path => 'routes/'.$relative;
            }
        }
    }

    /** @return iterable<string, string> absolute path => path relative to the root */
    private function files(string $root, string $extension): iterable
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                yield $file->getPathname() => str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
}
