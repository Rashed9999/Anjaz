<?php

namespace Tests\Feature;

use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * AMIAL-AUDIT-CRITICAL-001 — **لا فقدانَ صامت لحدثٍ أمنيّ حرج.**
 *
 * كان `record()` يبتلع كل فشل ويكتفي بـLog. القياس هنا يستعمل فشلاً
 * حقيقياً من القاعدة (تجاوز طول العمود ٦٤) لا محاكاة.
 */
class AuditCriticalFailureTest extends TestCase
{
    use RefreshDatabase;

    private function brokenPayload(): array
    {
        return [
            'actor_type' => 'system',
            'subject_type' => 'user',
            'subject_id' => '1',
            'action' => str_repeat('X', 120), // العمود ٦٤
            'decision_code' => 'TEST',
            'severity' => 'info',
        ];
    }

    public function test_a_critical_event_fails_closed_when_it_cannot_be_persisted(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_PERSISTENCE_FAILED');

        app(AuditService::class)->recordCritical($this->brokenPayload());
    }

    public function test_an_operational_event_degrades_without_breaking_the_flow(): void
    {
        $this->assertNull(app(AuditService::class)->record($this->brokenPayload()));
    }
}
