<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * AMIAL-FINANCIAL-LOAD-GATE-001 — keep the parallel money probe in CI and
 * fail closed unless it is bound to the disposable local MySQL service.
 */
class FinancialLoadGateGuardTest extends TestCase
{
    /** @test */
    public function the_parallel_financial_probe_runs_only_against_isolated_ci_mysql(): void
    {
        $workflowPath = base_path('../.github/workflows/ci.yml');
        $this->assertFileExists($workflowPath, 'CI workflow is missing');

        $workflow = (string) file_get_contents($workflowPath);
        $marker = '- name: ضغط مالي متزامن على التحويلات والإيداع والسحب (8 عمّال)';
        $this->assertStringContainsString($marker, $workflow,
            'The bounded parallel financial probe is no longer part of CI');

        $start = strpos($workflow, $marker);
        $this->assertNotFalse($start);
        $tail = substr($workflow, $start);
        $nextStep = strpos($tail, "\n      - name:", strlen($marker));
        $step = $nextStep === false ? $tail : substr($tail, 0, $nextStep);

        foreach ([
            'APP_ENV: testing',
            'DB_CONNECTION: mysql',
            'DB_HOST: 127.0.0.1',
            'DB_PORT: 3306',
            'DB_DATABASE: amial_pay_testing',
            'DB_USERNAME: root',
            'DB_PASSWORD: root',
            'timeout 300 php scripts/load-test.php --workers=8 --ops=1',
        ] as $required) {
            $this->assertStringContainsString($required, $step,
                "The financial concurrency gate is missing its isolated test setting: {$required}");
        }

        $scriptPath = base_path('scripts/load-test.php');
        $this->assertFileExists($scriptPath);
        $script = (string) file_get_contents($scriptPath);
        $this->assertStringContainsString("app()->environment('production')", $script,
            'The load-test script must retain its production-environment refusal');
    }
}
