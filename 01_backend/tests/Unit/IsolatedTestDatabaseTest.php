<?php

namespace Tests\Unit;

use App\Support\IsolatedTestDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IsolatedTestDatabaseTest extends TestCase
{
    private function database(array $overrides = []): array
    {
        return array_replace([
            'driver' => 'mysql',
            'database' => 'amial_conc',
            'host' => '127.0.0.1',
            'url' => null,
        ], $overrides);
    }

    public function test_explicit_local_test_database_is_allowed(): void
    {
        IsolatedTestDatabase::assertAllowed('testing', 'testing', 'mysql', $this->database(), '1');
        $this->addToAssertionCount(1);
    }

    /** @dataProvider rejectedTargets */
    public function test_unsafe_targets_are_rejected(
        string $environment, string $configured, string $connection, array $overrides, mixed $consent
    ): void {
        $this->expectException(RuntimeException::class);
        IsolatedTestDatabase::assertAllowed($environment, $configured, $connection, $this->database($overrides), $consent);
    }

    public static function rejectedTargets(): array
    {
        return [
            'production despite opt-in' => ['production', 'production', 'mysql', [], '1'],
            'staging' => ['staging', 'staging', 'mysql', [], '1'],
            'cached environment mismatch' => ['testing', 'production', 'mysql', [], '1'],
            'no opt-in' => ['testing', 'testing', 'mysql', [], false],
            'wrong database' => ['testing', 'testing', 'mysql', ['database' => 'amial'], '1'],
            'remote host' => ['testing', 'testing', 'mysql', ['host' => 'remote.example.test'], '1'],
            'URL override' => ['testing', 'testing', 'mysql', ['url' => 'mysql://example.test/other'], '1'],
            'write override' => ['testing', 'testing', 'mysql', ['write' => ['host' => 'remote.example.test']], '1'],
            'read override' => ['testing', 'testing', 'mysql', ['read' => ['host' => 'remote.example.test']], '1'],
            'unsupported connection' => ['testing', 'testing', 'sqlite', [], '1'],
        ];
    }

    public function test_known_reset_probes_check_before_reset(): void
    {
        $root = dirname(__DIR__, 2).'/scripts/';
        foreach (['bench', 'chaos', 'conc', 'idem', 'journey', 'mixed', 'pentest', 'pos', 'rbac', 'refund', 'soak', 'wa_stress'] as $name) {
            $source = file_get_contents($root.$name.'.php');
            $guard = strpos($source, 'IsolatedTestDatabase::assertCurrent()');
            $reset = strpos($source, "Artisan::call('migrate:fresh'");
            $this->assertNotFalse($guard, $name);
            $this->assertNotFalse($reset, $name);
            $this->assertLessThan($reset, $guard, $name);
        }
        foreach (['run_admin_flow', 'run_maintenance', 'run_support_console', 'run_ui_audit'] as $name) {
            $source = file_get_contents($root.'ui/'.$name.'.sh');
            $guard = strpos($source, 'php scripts/assert-isolated-test-database.php || exit 1');
            $reset = strpos($source, 'php artisan migrate:fresh');
            $this->assertNotFalse($guard, $name);
            $this->assertNotFalse($reset, $name);
            $this->assertLessThan($reset, $guard, $name);
        }
    }
}
