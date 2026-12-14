<?php

namespace Tests\Feature;

use App\Models\Ledger\LedgerJournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WrongTransferClaim;
use App\Services\Ledger\TransactionRefundInvariant;
use App\Services\WrongTransferRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · P0-B — **سقفٌ واحدٌ للاسترداد على العمليّة.**
 *
 * الثغرةُ التي يحرسها هذا الاختبار: مسارُ النزاع يقيد بمفتاح العمليّة،
 * ومسارُ التحويل الخاطئ يقيد بمفتاح الدعوى. فحارسُ كلّ مسارٍ كان يرى
 * مفتاحَه وحده، فيمكن أن يُردّ المبلغُ مرّتين — مرّةً بإعادة الرصيد ومرّةً
 * بحجزٍ وصرفٍ من المستلِم نفسه.
 */
class TransactionRefundInvariantTest extends TestCase
{
    use RefreshDatabase;

    private TransactionRefundInvariant $invariant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invariant = app(TransactionRefundInvariant::class);
    }

    private function transaction(User $sender, User $receiver, string $amount = '1000.0000'): Transaction
    {
        return Transaction::create([
            'transaction_id' => (string) Str::ulid(),
            'ref_trans_id' => null,
            'user_id' => $sender->id,
            'from_user_id' => $sender->id,
            'to_user_id' => $receiver->id,
            'transaction_type' => SEND_MONEY,
            'debit' => $amount,
            'credit' => '0',
            'amount' => $amount,
            'balance' => '5000.0000',
            'decision_code' => 'SENT',
            'zone_code' => 'SOUTH',
        ]);
    }

    private function entry(string $sourceType, string $sourceId, string $amount, string $currency = 'YER'): LedgerJournalEntry
    {
        return LedgerJournalEntry::create([
            'entry_ulid' => (string) Str::ulid(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'idempotency_key' => Str::uuid()->toString(),
            'description_ar' => 'قيد اختبار',
            'total_amount' => $amount,
            'currency' => $currency,
            'status' => 'posted',
            'posted_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function test_dispute_and_wrong_transfer_are_counted_together(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();
        $tx = $this->transaction($sender, $receiver, '1000.0000');

        $claim = WrongTransferClaim::create([
            'claim_ulid' => (string) Str::ulid(),
            'transaction_id' => $tx->transaction_id,
            'claimant_user_id' => $sender->id,
            'recipient_user_id' => $receiver->id,
            'amount' => '1000.0000',
            'status' => WrongTransferClaim::HOLDING,
            'held_amount' => '400.0000',
        ]);

        $this->entry('dispute_resolution', $tx->transaction_id, '250.0000');
        $this->entry('wrong_transfer_recovery', $claim->claim_ulid, '400.0000');

        $this->assertSame('650.0000', $this->invariant->recoveredTotal($tx->transaction_id));
    }

    public function test_cap_refuses_a_second_recovery_beyond_the_original_amount(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();
        $tx = $this->transaction($sender, $receiver, '1000.0000');

        $this->entry('dispute_resolution', $tx->transaction_id, '800.0000');

        // 800 مستهلكة، والمطلوب 300 ⇒ يتجاوز 1000.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('سقفُ الاسترداد');
        $this->invariant->assertRoomFor($tx->transaction_id, '300.0000');
    }

    public function test_cap_allows_recovery_within_the_remaining_room(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();
        $tx = $this->transaction($sender, $receiver, '1000.0000');

        $this->entry('dispute_resolution', $tx->transaction_id, '600.0000');

        $this->invariant->assertRoomFor($tx->transaction_id, '400.0000');
        $this->assertTrue(true); // لا استثناء = المجالُ متاح
    }

    public function test_wrong_transfer_cannot_be_opened_after_a_dispute_refund(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();
        $tx = $this->transaction($sender, $receiver, '1000.0000');

        $this->entry('dispute_resolution', $tx->transaction_id, '1000.0000');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('مسار النزاع');

        app(WrongTransferRecoveryService::class)->open($tx->transaction_id);
    }
}
