<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\User;
use App\Services\AccountClosureService;
use App\Services\ApprovalService;
use App\Services\Vault\DigitalVaultService;
use App\Services\Vault\MoneyFlowExplorerService;
use App\Services\Vault\VaultIntegrityService;
use App\Services\Vault\VaultLegalHoldService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-VAULT-FLOW-001 + AMIAL-VAULT-HOLD-001 + AMIAL-VAULT-INTEGRITY-001
 */
class VaultMoneyFlowHoldsAndIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_money_flow_explorer_separates_proven_accounting_from_analytical_heuristics(): void
    {
        $sender = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $receiver = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $thirdParty = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);

        $txId = (string) Str::ulid();
        $laterTxId = (string) Str::ulid();

        DB::table('transactions')->insert([
            [
                'user_id' => $sender->id,
                'from_user_id' => $sender->id,
                'to_user_id' => $receiver->id,
                'transaction_type' => SEND_MONEY,
                'debit' => '100500.0000',
                'credit' => '0.0000',
                'balance' => '0.0000',
                'transaction_id' => $txId,
                'created_at' => '2026-11-10 10:00:00',
                'updated_at' => '2026-11-10 10:00:00',
            ],
            [
                'user_id' => $receiver->id,
                'from_user_id' => $receiver->id,
                'to_user_id' => $thirdParty->id,
                'transaction_type' => SEND_MONEY,
                'debit' => '40000.0000',
                'credit' => '0.0000',
                'balance' => '60000.0000',
                'transaction_id' => $laterTxId,
                'created_at' => '2026-11-10 12:30:00',
                'updated_at' => '2026-11-10 12:30:00',
            ],
        ]);

        $sAcc = (int) DB::table('ledger_accounts')->insertGetId([
            'account_code' => 'TEST_VAULT_SENDER_' . $sender->id,
            'account_type' => 'liability',
            'name_ar' => 'محفظة مرسل',
            'owner_user_id' => $sender->id,
            'owner_type' => 'user',
            'normal_balance' => 'credit',
            'currency' => 'YER',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $rAcc = (int) DB::table('ledger_accounts')->insertGetId([
            'account_code' => 'TEST_VAULT_RECV_' . $receiver->id,
            'account_type' => 'liability',
            'name_ar' => 'محفظة مستلم',
            'owner_user_id' => $receiver->id,
            'owner_type' => 'user',
            'normal_balance' => 'credit',
            'currency' => 'YER',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fAcc = (int) DB::table('ledger_accounts')->insertGetId([
            'account_code' => 'TEST_VAULT_FEE_' . $sender->id,
            'account_type' => 'revenue',
            'name_ar' => 'إيراد رسوم',
            'normal_balance' => 'credit',
            'currency' => 'YER',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $entryId = (int) DB::table('ledger_journal_entries')->insertGetId([
            'entry_ulid' => (string) Str::ulid(),
            'source_type' => 'send_money',
            'source_id' => $txId,
            'description_ar' => 'تحويل أموال مع رسم منصة',
            'total_amount' => '100500.0000',
            'status' => 'posted',
            'posted_at' => '2026-11-10 10:00:00',
            'created_at' => '2026-11-10 10:00:00',
        ]);

        DB::table('ledger_entry_lines')->insert([
            [
                'journal_entry_id' => $entryId,
                'account_id' => $sAcc,
                'direction' => 'debit',
                'amount' => '100500.0000',
                'balance_before' => '200000.0000',
                'balance_after' => '99500.0000',
                'created_at' => '2026-11-10 10:00:00',
            ],
            [
                'journal_entry_id' => $entryId,
                'account_id' => $rAcc,
                'direction' => 'credit',
                'amount' => '100000.0000',
                'balance_before' => '0.0000',
                'balance_after' => '100000.0000',
                'created_at' => '2026-11-10 10:00:00',
            ],
            [
                'journal_entry_id' => $entryId,
                'account_id' => $fAcc,
                'direction' => 'credit',
                'amount' => '500.0000',
                'balance_before' => '0.0000',
                'balance_after' => '500.0000',
                'created_at' => '2026-11-10 10:00:00',
            ],
        ]);

        $flow = app(MoneyFlowExplorerService::class)->trace($txId);

        $this->assertSame('proven_accounting', $flow['proven_accounting']['certainty']);
        $this->assertCount(1, $flow['proven_accounting']['journal_entries']);
        $this->assertTrue($flow['proven_accounting']['journal_entries'][0]['balanced']);
        $this->assertSame('100500.0000', $flow['proven_accounting']['journal_entries'][0]['total_debit']);

        $this->assertSame('analytical_heuristic', $flow['analytical_heuristics']['certainty']);
        $this->assertCount(1, $flow['analytical_heuristics']['candidate_outflows']);
        $this->assertSame($laterTxId, $flow['analytical_heuristics']['candidate_outflows'][0]['transaction_id']);
    }

    public function test_legal_hold_enforces_four_eyes_blocks_closure_and_releases_cleanly(): void
    {
        $maker = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);
        $checker = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);

        EMoney::where('user_id', $customer->id)->update([
            'current_balance' => '0.0000',
            'held_balance' => '0.0000',
            'pending_balance' => '0.0000',
        ]);
        DB::table('ledger_accounts')->where('owner_user_id', $customer->id)->update(['current_balance' => '0.0000']);

        $holds = app(VaultLegalHoldService::class);
        $approvals = app(ApprovalService::class);

        $hold = $holds->requestPlaceHold($maker, 'user', $customer->id, 'أمر تحفّظ رقابي للمراجعة القضائية', 'CASE-2026-99');
        $this->assertSame('pending_approval', $hold->status);

        // محاولة الموافقة الذاتية مرفوضة
        try {
            $approvals->approve($maker, (int) $hold->place_approval_request_id, 'محاولة موافقة ذاتية');
            $this->fail('كان يجب منع الموافقة الذاتية على التجميد القانوني');
        } catch (DomainException $e) {
            $this->assertStringContainsString('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
        }

        // موافقة مشرف ثانٍ تفعّل التجميد وتمنع إغلاق الحساب
        $approvals->approve($checker, (int) $hold->place_approval_request_id, 'معتمد من مسؤول الامتثال الثاني');
        $this->assertSame('active', $hold->fresh()->status);

        $preflight = app(AccountClosureService::class)->preflight($customer->fresh());
        $this->assertFalse($preflight['allowed']);
        $this->assertContains('LEGAL_OR_SECURITY_HOLD', array_column($preflight['blockers'], 'code'));

        // رفع التجميد بموافقة ثنائية أيضاً
        $relReq = $holds->requestReleaseHold($maker, $hold->fresh(), 'انتهاء التحقيق القضائي بسلامة الحساب');
        $approvals->approve($checker, (int) $relReq->id, 'اعتماد رفع التجميد');
        $this->assertSame('released', $hold->fresh()->status);
    }

    public function test_vault_integrity_service_passes_when_clean_and_detects_diverged_blob(): void
    {
        Storage::fake('private');
        $vault = app(DigitalVaultService::class);
        $integrity = app(VaultIntegrityService::class);

        $doc = $vault->depositContent(
            category: 'agent_contract',
            titleAr: 'عقد وكالة معتمد',
            subjectType: 'agent',
            subjectId: 55,
            sourceType: 'agent_contract',
            sourceId: 55,
            rawBytes: 'SIGNED-CONTRACT-PDF-BYTES',
        );

        $cleanRun = $integrity->run('vault_hashes');
        $this->assertSame('passed', $cleanRun->status);
        $this->assertSame(0, $cleanRun->mismatch_count);
        $this->assertNotEmpty($cleanRun->manifest_sha256);

        // إفساد الملف على القرص
        Storage::disk('private')->put($doc->storage_path, 'CORRUPTED-BYTES');

        $badRun = $integrity->run('vault_hashes');
        $this->assertSame('diverged', $badRun->status);
        $this->assertGreaterThan(0, $badRun->mismatch_count);
    }
}
