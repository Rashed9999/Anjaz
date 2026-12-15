<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerJournalEntry;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\LedgerService;
use App\Services\PlatformProfitDistributionService;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use DomainException;

class PlatformProfitDistributionTest extends TestCase
{
    use RefreshDatabase;

    private User $maker;
    private User $checker;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maker = $this->operator(PlatformRoleService::ADMIN);
        $this->checker = $this->operator(PlatformRoleService::ADMIN);
        $this->customer = User::factory()->create(['type' => 2]);
        $adminId = \App\CentralLogics\Helpers::get_admin_id();
        EMoney::updateOrCreate(['user_id' => $adminId], [
            'current_balance' => '0.0000', 'charge_earned' => '100.0000',
            'pending_balance' => '0.0000', 'held_balance' => '0.0000',
            'zone_code' => 'SOUTH', 'version' => 0,
        ]);

        \App\Models\PlatformFeeEntry::create([
            'admin_user_id' => $adminId, 'amount' => '100.0000', 'source_type' => 'send_money',
            'zone_code' => 'SOUTH', 'reconciled' => true, 'reconciled_at' => now(),
        ]);
        $customerWallet = EMoney::updateOrCreate(['user_id' => $this->customer->id], [
            'current_balance' => '0.0000', 'charge_earned' => '0.0000',
            'pending_balance' => '0.0000', 'held_balance' => '0.0000',
            'zone_code' => 'SOUTH', 'version' => 0,
        ]);
        $ledger = app(LedgerService::class);
        $cash = $ledger->getOrCreateSystemAccount('TREASURY_CASH_RESERVE', 'asset', 'Cash', 'debit');
        $wallet = $ledger->getOrCreateUserWallet($this->customer->id);
        $fee = $ledger->getOrCreateSystemAccount('PLATFORM_FEE', 'revenue', 'Fees', 'credit');
        $expense = $ledger->getOrCreateSystemAccount('PROFIT_TEST_EXPENSE', 'expense', 'Expense', 'debit');
        $ledger->post('profit_fixture', 'opening', 'Fixture', [
            ['account' => $cash->account_code, 'direction' => 'debit', 'amount' => '1000'],
            ['account' => $wallet->account_code, 'direction' => 'credit', 'amount' => '900'],
            ['account' => $fee->account_code, 'direction' => 'credit', 'amount' => '100'],
        ]);
        // The explicit opening journal above funds the initially empty wallet.
        $customerWallet->update(['current_balance' => '900.0000']);
        $ledger->post('profit_fixture', 'expense', 'Expense', [
            ['account' => $expense->account_code, 'direction' => 'debit', 'amount' => '10'],
            ['account' => $cash->account_code, 'direction' => 'credit', 'amount' => '10'],
        ]);
        config([
            'amial_profit_distribution.enabled' => true,
            'amial_profit_distribution.minimum_reserve' => '30.0000',
            'amial_profit_distribution.beneficiary_reference' => 'OWNER-VERIFIED-TEST',
        ]);
    }

    private function operator(string $role): User
    {
        $user = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'super_admin', 'is_active' => 1]);
        app(PlatformRoleService::class)->assign($user, $role);
        return $user->refresh();
    }

    private function service(): PlatformProfitDistributionService
    {
        return app(PlatformProfitDistributionService::class);
    }

    private function balance(string $code): string
    {
        return (string) LedgerAccount::where('account_code', $code)->firstOrFail()->current_balance;
    }

    /** @test */
    public function availability_is_capped_by_net_earnings_and_cash_after_all_liabilities_and_buffer(): void
    {
        $position = $this->service()->assessment();
        $this->assertSame([], $position['blockers']);
        $this->assertSame('0.0000', $position['fee_gap']);
        $this->assertSame('90.0000', $position['net_earnings']);
        $this->assertSame('900.0000', $position['liabilities']);
        $this->assertSame('60.0000', $position['available']);
    }

    /** @test */
    public function allocation_and_verified_payment_are_distinct_and_cannot_be_repeated(): void
    {
        $service = $this->service();
        $approval = app(ApprovalService::class);
        $req = $service->requestAllocation($this->maker, '50', 'Approved owner distribution', 'RESOLUTION-1');
        $this->assertSame('990.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame(0, LedgerJournalEntry::where('source_type', $service::ALLOCATE)->count());

        try {
            $approval->approve($this->maker, $req->id);
            $this->fail('Self approval must fail');
        } catch (DomainException $error) {
            $this->assertSame('SELF_APPROVAL_FORBIDDEN', $error->getMessage());
        }

        $approval->approve($this->checker, $req->id);
        $this->assertSame('50.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));
        $this->assertSame('990.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame('10.0000', $service->assessment()['available']);

        $paid = $service->requestPaymentRecord($this->maker, $req->id, 'TREASURY_CASH_RESERVE', 'BANK-PROOF-1', 'Verified external evidence');
        $approval->approve($this->checker, $paid->id);
        $this->assertSame('0.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));
        $this->assertSame('940.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame('900.0000', $this->balance('USER_WALLET_'.$this->customer->id));
        $this->assertSame('10.0000', $service->assessment()['available']);

        $duplicate = $service->requestPaymentRecord($this->maker, $req->id, 'TREASURY_CASH_RESERVE', 'BANK-PROOF-2', 'Repeated evidence');
        try {
            $approval->approve($this->checker, $duplicate->id);
            $this->fail('Allocation paid twice');
        } catch (DomainException $error) {
            $this->assertSame('PROFIT_DUPLICATE_OR_MISSING_ALLOCATION', $error->getMessage());
        }
        $this->assertSame('940.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame(1, LedgerJournalEntry::where('source_type', $service::PAID)->count());
    }

    public function test_repeated_payment_form_creates_one_request_and_rejects_changed_evidence(): void
    {
        $allocation = $this->service()->requestAllocation($this->maker, '10', 'Distribution', 'RESOLUTION-5');
        app(ApprovalService::class)->approve($this->checker, $allocation->id);
        $route = route('admin.amial.fees.profit.payment-record');
        $form = [
            'allocation_id' => $allocation->id,
            'cash_account' => 'TREASURY_CASH_RESERVE',
            'proof' => 'BANK-1',
            'reason' => 'Verified evidence',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ];
        $this->actingAs($this->maker, 'user');
        $this->post($route, $form)->assertRedirect()->assertSessionHas('profit_approval');
        $this->post($route, $form)->assertRedirect()->assertSessionHas('profit_approval');
        $this->post($route, array_replace($form, ['proof' => 'BANK-2']))->assertConflict();
        $this->assertSame(1, \App\Models\ApprovalRequest::where('action_type', PlatformProfitDistributionService::PAID)->count());
    }

    public function test_profit_center_payment_form_creates_one_request_and_rejects_changed_evidence(): void
    {
        $allocation = $this->service()->requestAllocation($this->maker, '10', 'Distribution', 'RESOLUTION-5');
        app(ApprovalService::class)->approve($this->checker, $allocation->id);
        $route = route('admin.amial.fees.profit.payment-record');
        $form = [
            'allocation_id' => $allocation->id,
            'cash_account' => 'TREASURY_CASH_RESERVE',
            'proof' => 'BANK-0001',
            'reason' => 'Verified evidence',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ];
        $this->actingAs($this->maker, 'user');
        $this->post($route, $form)->assertRedirect()->assertSessionHas('profit_approval');
        $this->post($route, $form)->assertRedirect()->assertSessionHas('profit_approval');
        $this->post($route, array_replace($form, ['proof' => 'BANK-0002']))->assertConflict();
        $this->assertSame(1, \App\Models\ApprovalRequest::where('action_type', PlatformProfitDistributionService::PAID)->count());
    }

    /** @test */
    public function competing_requests_are_rechecked_at_approval(): void
    {
        $service = $this->service();
        $first = $service->requestAllocation($this->maker, '40', 'First', 'RESOLUTION-2');
        $second = $service->requestAllocation($this->maker, '40', 'Second', 'RESOLUTION-3');
        app(ApprovalService::class)->approve($this->checker, $first->id);
        $this->expectExceptionMessage('PROFIT_INSUFFICIENT_AVAILABLE');
        app(ApprovalService::class)->approve($this->checker, $second->id);
    }

    /** @test */
    public function unreconciled_fee_difference_blocks_distribution(): void
    {
        EMoney::where('user_id', \App\CentralLogics\Helpers::get_admin_id())->update(['charge_earned' => '101']);
        $position = $this->service()->assessment();
        $this->assertContains('FEE_LEDGER_MISMATCH', $position['blockers']);
        $this->assertSame('0.0000', $position['available']);
        $this->expectExceptionMessage('PROFIT_INSUFFICIENT_AVAILABLE');
        $this->service()->requestAllocation($this->maker, '1', 'Invalid', 'RESOLUTION-4');
    }

    /** @test */
    public function disabled_switch_and_nonfinancial_operator_cannot_submit(): void
    {
        $support = $this->operator(PlatformRoleService::SUPPORT);
        try {
            $this->service()->requestAllocation($support, '1', 'Invalid', 'RESOLUTION-5');
            $this->fail('Unauthorized operator');
        } catch (DomainException $error) {
            $this->assertSame('PROFIT_PERMISSION_DENIED', $error->getMessage());
        }
        config(['amial_profit_distribution.enabled' => false]);
        $this->expectExceptionMessage('PROFIT_DISTRIBUTION_DISABLED');
        $this->service()->requestAllocation($this->maker, '1', 'Disabled', 'RESOLUTION-6');
    }

    /** @test */
    public function operational_wallet_drift_blocks_even_a_balanced_ledger(): void
    {
        EMoney::where('user_id', $this->customer->id)->update(['current_balance' => '901.0000']);
        $position = $this->service()->assessment();
        $this->assertContains('OPERATIONAL_WALLET_MISMATCH', $position['blockers']);
        $this->assertSame('0.0000', $position['available']);
    }

}
