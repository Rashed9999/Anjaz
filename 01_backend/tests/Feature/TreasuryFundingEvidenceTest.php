<?php

namespace Tests\Feature;

use App\Models\Treasury\TreasuryFundingEvidence;
use App\Models\User;
use App\Services\Treasury\TreasuryFundingEvidenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **المرجعُ ليس دليلًا.**
 *
 * الحرّاس هنا على ما لا تراه الشاشة: أن الإصدار الفرديّ المحروس لا يقع
 * بمرجعٍ نصّيّ، وأن الدليل يُتحقّق منه شخصٌ آخر، ويُستهلك مرّةً واحدةً
 * داخل معاملة الإصدار، وأن تراجُع المعاملة يُعيده متاحًا.
 */
class TreasuryFundingEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private TreasuryFundingEvidenceService $service;
    private User $recorder;
    private User $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(TreasuryFundingEvidenceService::class);
        $this->recorder = User::factory()->create(['type' => 0, 'is_active' => 1]);
        $this->verifier = User::factory()->create(['type' => 0, 'is_active' => 1]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'funding_source' => 'bank_deposit',
            'reference' => 'BANK-TEST-0001',
            'amount' => '5000.0000',
            'received_at' => now()->toDateString(),
            'document_hash' => str_repeat('a', 64),
            'notes' => 'كشف بنكي',
        ], $overrides);
    }

    public function test_evidence_is_recorded_pending_with_a_unique_reference(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);

        $this->assertSame('pending', $evidence->status);
        $this->assertSame($this->recorder->id, (int) $evidence->recorded_by_admin_id);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('مرّتين');
        $this->service->record($this->payload(), $this->recorder);
    }

    public function test_invalid_document_hash_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sha256');
        $this->service->record($this->payload(['document_hash' => 'not-a-hash']), $this->recorder);
    }

    public function test_recorder_cannot_verify_their_own_evidence(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('مشرفًا آخر');
        $this->service->verify($evidence, $this->recorder, 'أؤكّد مستندي بنفسي');
    }

    public function test_another_admin_verifies_and_issuance_requires_that_verification(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);

        // قبل التحقّق لا يُصدر شيء.
        try {
            $this->service->assertConsumable('bank_deposit', 'BANK-TEST-0001', '1000.0000');
            $this->fail('قُبل إصدارٌ بدليلٍ لم يُتحقَّق منه');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('pending', $e->getMessage());
        }

        $this->service->verify($evidence, $this->verifier, 'طابقت الكشف البنكي وأؤكّد الاستلام');

        $usable = $this->service->assertConsumable('bank_deposit', 'BANK-TEST-0001', '1000.0000');
        $this->assertTrue($usable->isConsumable());
    }

    public function test_amount_cannot_exceed_the_evidence(): void
    {
        $evidence = $this->service->record($this->payload(['amount' => '100.0000']), $this->recorder);
        $this->service->verify($evidence, $this->verifier, 'طابقت الكشف البنكي');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('يتجاوز مبلغ الدليل');
        $this->service->assertConsumable('bank_deposit', 'BANK-TEST-0001', '101.0000');
    }

    public function test_consumption_is_single_use(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);
        $this->service->verify($evidence, $this->verifier, 'طابقت الكشف البنكي');

        // ملاحظة: `RefreshDatabase` يغلّف كلّ اختبارٍ بمعاملة، فلا يمكن هنا
        // محاكاة «خارج معاملة» — والحارسُ الموجود في الخدمة يبقى مقروءًا
        // ومُثبتًا في المراجعة. المُثبت هنا: الاستهلاك مرّةٌ واحدة.
        DB::transaction(fn () => $this->service->consume($evidence, '01ENTRYAAAAAAAAAAAAAAAAAA'));

        $this->assertDatabaseHas('treasury_funding_evidence', [
            'id' => $evidence->id,
            'status' => 'consumed',
            'consumed_entry_ulid' => '01ENTRYAAAAAAAAAAAAAAAAAA',
        ]);

        $this->expectException(\RuntimeException::class);
        DB::transaction(fn () => $this->service->consume($evidence, '01ENTRYBBBBBBBBBBBBBBBBBB'));
    }

    public function test_rollback_returns_the_evidence_to_verified(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);
        $this->service->verify($evidence, $this->verifier, 'طابقت الكشف البنكي');

        try {
            DB::transaction(function () use ($evidence) {
                $this->service->consume($evidence, '01ENTRYCCCCCCCCCCCCCCCCCC');
                throw new \RuntimeException('فشل الإصدار بعد الاستهلاك');
            });
        } catch (\RuntimeException $e) {
            // متوقع: المعاملة تراجعت
        }

        $this->assertSame('verified', $evidence->fresh()->status);
        $this->assertNull($evidence->fresh()->consumed_entry_ulid);
    }

    public function test_rejected_evidence_is_never_consumable(): void
    {
        $evidence = $this->service->record($this->payload(), $this->recorder);
        $this->service->verify($evidence, $this->verifier, 'طابقت الكشف البنكي');
        $this->service->reject($evidence, $this->verifier, 'كشفٌ لا يطابق المبلغ');

        $this->expectException(\RuntimeException::class);
        $this->service->assertConsumable('bank_deposit', 'BANK-TEST-0001', '100.0000');
    }
}
