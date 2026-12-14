<?php

namespace Tests\Feature;

use App\Models\KycDocument;
use App\Models\User;
use App\Services\AuditService;
use App\Services\KycDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · E — **قرارُ الهوية لا يقع بلا أثر.**
 *
 * كان اعتماد مستند الهوية ورفضه يُسجَّلان بـ`AuditService::record()`، وفشلُه
 * مسموح (يُعاد `null` ويُكتب في السجل). أي أنّ قرارًا يفتح حدودًا مالية
 * كان يمكن أن يقع بلا سطر تدقيقٍ واحد. صار المسارُ حرجًا وكتلةً واحدة:
 * إن لم يُكتب الأثر تراجَع القرار.
 */
class KycAuditCriticalityTest extends TestCase
{
    use RefreshDatabase;

    private function document(User $customer): KycDocument
    {
        return KycDocument::create([
            'user_id' => $customer->id,
            'doc_type' => 'national_id_front',
            'encrypted_path' => 'vault/kyc/'.Str::uuid().'.enc',
            'original_mime' => 'image/jpeg',
            'size_bytes' => 1024,
            'content_sha256' => str_repeat('c', 64),
            'status' => KycDocument::STATUS_PENDING,
            'ocr_status' => 'not_run',
        ]);
    }

    public function test_approval_rolls_back_when_the_critical_audit_cannot_be_written(): void
    {
        $customer = User::factory()->create(['type' => 2, 'zone_code' => 'SOUTH']);
        $reviewer = User::factory()->create(['type' => 0, 'is_active' => 1]);
        $doc = $this->document($customer);

        $this->mock(AuditService::class, function ($mock) {
            $mock->shouldReceive('recordCritical')->andThrow(new \RuntimeException('AUDIT_PERSISTENCE_FAILED'));
        });

        try {
            app(KycDocumentService::class)->approve($doc, $reviewer);
            $this->fail('اعتُمد مستندٌ بلا أثر تدقيق');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('AUDIT_PERSISTENCE_FAILED', $e->getMessage());
        }

        $this->assertSame(KycDocument::STATUS_PENDING, $doc->fresh()->status,
            'الحالة تغيّرت رغم فشل التدقيق الحرج');
    }

    public function test_rejection_rolls_back_when_the_critical_audit_cannot_be_written(): void
    {
        $customer = User::factory()->create(['type' => 2, 'zone_code' => 'SOUTH']);
        $reviewer = User::factory()->create(['type' => 0, 'is_active' => 1]);
        $doc = $this->document($customer);

        $this->mock(AuditService::class, function ($mock) {
            $mock->shouldReceive('recordCritical')->andThrow(new \RuntimeException('AUDIT_PERSISTENCE_FAILED'));
        });

        try {
            app(KycDocumentService::class)->reject($doc, $reviewer, 'صورة غير واضحة');
            $this->fail('رُفض مستندٌ بلا أثر تدقيق');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('AUDIT_PERSISTENCE_FAILED', $e->getMessage());
        }

        $this->assertSame(KycDocument::STATUS_PENDING, $doc->fresh()->status);
    }
}
