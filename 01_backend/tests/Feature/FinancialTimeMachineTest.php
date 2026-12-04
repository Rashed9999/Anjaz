<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vault\ArchiveBalanceSnapshot;
use App\Services\Reporting\CustomerLedgerReportService;
use App\Services\Vault\FinancialTimeMachineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-VAULT-TIME-MACHINE-001 — اختبارات آلة الزمن المالية وتطابقها مع الدفتر.
 */
class FinancialTimeMachineTest extends TestCase
{
    use RefreshDatabase;

    private function createLedgerAccount(int $userId, string $currency, string $codeSuffix): int
    {
        return (int) DB::table('ledger_accounts')->insertGetId([
            'account_code' => "USER_WALLET_{$codeSuffix}_{$userId}",
            'account_type' => 'liability',
            'name_ar' => "محفظة {$currency}",
            'owner_user_id' => $userId,
            'owner_type' => 'user',
            'current_balance' => '0.0000',
            'normal_balance' => 'credit',
            'currency' => $currency,
            'zone_code' => 'SOUTH',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function postLine(
        int $accountId,
        string $direction,
        string $amount,
        string $postedAt,
        string $sourceType = 'send_money',
        bool $isReversal = false,
        string $status = 'posted',
    ): void {
        $entryId = (int) DB::table('ledger_journal_entries')->insertGetId([
            'entry_ulid' => (string) Str::ulid(),
            'source_type' => $sourceType,
            'source_id' => (string) Str::ulid(),
            'description_ar' => 'قيد اختبار آلة الزمن',
            'total_amount' => $amount,
            'is_reversal' => $isReversal,
            'status' => $status,
            'zone_code' => 'SOUTH',
            'posted_at' => $postedAt,
            'created_at' => $postedAt,
        ]);

        DB::table('ledger_entry_lines')->insert([
            'journal_entry_id' => $entryId,
            'account_id' => $accountId,
            'direction' => $direction,
            'amount' => $amount,
            'balance_before' => '0.0000',
            'balance_after' => '0.0000',
            'description_ar' => 'سطر قيد تاريخي',
            'created_at' => $postedAt,
        ]);
    }

    public function test_time_machine_reconstructs_exact_multi_currency_balances_and_reversals_at_any_timestamp(): void
    {
        Storage::fake('private');
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $auditor = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);

        $yerAcc = $this->createLedgerAccount($customer->id, 'YER', 'YER');
        $usdAcc = $this->createLedgerAccount($customer->id, 'USD', 'USD');

        // 1 نوفمبر: إيداع 200,000 ر.ي و 500 دولار
        $this->postLine($yerAcc, 'credit', '200000.0000', '2026-11-01 10:00:00', 'cash_in');
        $this->postLine($usdAcc, 'credit', '500.0000', '2026-11-01 11:00:00', 'cash_in');

        // 3 نوفمبر: خصم 70,000 ر.ي (سيُعكس لاحقاً في 5 نوفمبر!)
        $this->postLine($yerAcc, 'debit', '70000.0000', '2026-11-03 14:00:00', 'send_money', false, 'reversed');

        // 5 نوفمبر: قيد عكسي يُعيد الـ 70,000 ر.ي
        $this->postLine($yerAcc, 'credit', '70000.0000', '2026-11-05 09:30:00', 'send_money_reversal', true, 'posted');

        $tm = app(FinancialTimeMachineService::class);

        // نبني نقطة ارتكاز موقّعة ليوم 2 نوفمبر
        $tm->buildDailySnapshots('2026-11-02');

        // في 4 نوفمبر (قبل العكس!): الرصيد التاريخي الصحيح هو 130,000 ر.ي و 500 دولار
        $nov4 = $tm->balanceAt($customer->id, '2026-11-04', $auditor->id, 'تدقيق شكوى تاريخية');
        $byCcyNov4 = collect($nov4['by_currency'])->keyBy('currency');

        $this->assertSame('130000.0000', $byCcyNov4['YER']['balance_at']);
        $this->assertSame('0.0000', $byCcyNov4['YER']['delta_from_previous_day']);
        $this->assertSame('500.0000', $byCcyNov4['USD']['balance_at']);

        // في 3 نوفمبر: التغير عن اليوم السابق (2 نوفمبر) = -70000.0000
        $nov3 = $tm->balanceAt($customer->id, '2026-11-03');
        $yerNov3 = collect($nov3['by_currency'])->keyBy('currency')['YER'];
        $this->assertSame('130000.0000', $yerNov3['balance_at']);
        $this->assertSame('-70000.0000', $yerNov3['delta_from_previous_day']);

        // في 5 نوفمبر بعد العكس: يعود الرصيد إلى 200,000 ر.ي ويتطابق مع CustomerLedgerReportService
        $nov5 = $tm->balanceAt($customer->id, '2026-11-05');
        $yerNov5 = collect($nov5['by_currency'])->keyBy('currency')['YER'];
        $this->assertSame('200000.0000', $yerNov5['balance_at']);

        $officialSummary = app(CustomerLedgerReportService::class)->summary($customer->id, '2026-11-01', '2026-11-05');
        $officialYer = collect($officialSummary['by_currency'])->keyBy('currency')['YER'];
        $this->assertSame($officialYer['closing_balance'], $yerNov5['balance_at']);

        // لو عُبث بنقطة الارتكاز تتجاهلها آلة الزمن وتعيد الحساب من السطور الأصلية بأمان!
        $snap = ArchiveBalanceSnapshot::where('ledger_account_id', $yerAcc)->firstOrFail();
        $snap->update(['closing_balance' => '9999999.0000']); // البصمة لن تطابق!
        $this->assertFalse($tm->verifySnapshot($snap->fresh()));

        $nov4AfterTamper = $tm->balanceAt($customer->id, '2026-11-04');
        $this->assertSame(
            '130000.0000',
            collect($nov4AfterTamper['by_currency'])->keyBy('currency')['YER']['balance_at'],
            'اللقطة ذات البصمة الفاسدة يجب تجاهلها وإعادة الحساب من الدفتر الأصلي'
        );

        // ختم كشف الحساب التاريخي في الخزنة الرقمية
        $stmt = $tm->historicalStatement($customer->id, '2026-11-01', '2026-11-05', 'YER', true, $auditor->id);
        $this->assertNotEmpty($stmt['vault_ulid']);
        $this->assertSame('200000.0000', $stmt['statements'][0]['closing_balance']);
    }
}
