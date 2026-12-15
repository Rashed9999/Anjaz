<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\EMoney;
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerJournalEntry;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\LedgerService;
use App\Services\PlatformProfitDistributionService;
use App\Services\PlatformRoleService;
use App\Services\TwoFactorAuthService;
use App\Services\OwnerGovernanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private function soloOwner(string $mode = 'solo'): User
    {
        $owner = User::factory()->create([
            'type' => ADMIN_TYPE,
            'role' => 'super_admin',
            'is_active' => 1,
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-owner-secret',
        ]);
        config(['amial.control_owner_id' => $owner->id]);

        DB::table('operational_settings')->updateOrInsert(
            ['key' => OwnerGovernanceService::KEY],
            [
                'group_key' => 'governance',
                'value_type' => 'json',
                'is_secret' => false,
                'value_json' => json_encode($mode, JSON_THROW_ON_ERROR),
                'version' => 1,
                'reason' => 'Test owner governance mode',
                'updated_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        return $owner->fresh();
    }

    /** @test */
    public function configured_owner_without_employee_role_can_approve_and_record_own_profit_in_solo_mode(): void
    {
        $owner = $this->soloOwner();
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $owner->id)->count());

        $this->mock(TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === '123456')
                ->andReturn(true);
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === 'ABCD-1234')
                ->andReturn(true);
        });

        $service = $this->service();
        $approval = app(ApprovalService::class);
        $allocation = $service->requestAllocation(
            $owner, '50', 'Owner requests a verified platform profit withdrawal', 'OWNER-PROFIT-SOLO-001'
        );

        $approval->approve(
            $owner, $allocation->id, 'Owner verifies available profit allocation and beneficiary',
            ownerCode: '123456'
        );

        $this->assertSame('approved', $allocation->fresh()->status);
        $this->assertSame('50.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));
        $this->assertSame(1, LedgerJournalEntry::where('source_type', PlatformProfitDistributionService::ALLOCATE)->count());

        // This step records a transfer already executed outside the platform;
        // it does not call a bank or create an external transfer.
        $payment = $service->requestPaymentRecord(
            $owner,
            $allocation->id,
            'TREASURY_CASH_RESERVE',
            'BANK-OWNER-SOLO-001',
            'Owner verified completed external payment to configured beneficiary'
        );
        $approval->approve(
            $owner, $payment->id, 'Owner verifies external payment evidence and exact amount',
            ownerCode: 'ABCD-1234'
        );

        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame('0.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));
        $this->assertSame('940.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame(1, LedgerJournalEntry::where('source_type', PlatformProfitDistributionService::PAID)->count());
        $this->assertDatabaseHas('audit_decisions', [
            'actor_user_id' => $owner->id,
            'action' => 'APPROVAL_GRANTED',
            'decision_code' => 'PROFIT_DISTRIBUTION_PAID',
        ]);
    }

    /** @test */
    public function owner_profit_withdrawal_button_and_decision_endpoint_work_from_the_profit_center(): void
    {
        $owner = $this->soloOwner();
        $this->mock(TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === '123456')
                ->andReturn(true);
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === 'ABCD-1234')
                ->andReturn(true);
        });

        $this->actingAs($owner, 'user')
            ->get('/admin/amial/fees/profit')
            ->assertOk()
            ->assertSee('سحب أرباح المنصة');

        $this->actingAs($owner, 'user')
            ->get('/admin/amial/fees/profits')
            ->assertOk()
            ->assertSee('بدء سحب الأرباح');

        $this->post(route('admin.amial.fees.profits.request'), [
            'amount' => '25',
            'reference' => 'OWNER-WEB-WITHDRAW-001',
            'reason' => 'Owner requests a platform profit withdrawal after reviewing the ledger',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHas('profit_approval');

        $request = ApprovalRequest::where('action_type', PlatformProfitDistributionService::ALLOCATE)->firstOrFail();

        $this->actingAs($owner, 'user')
            ->get('/admin/amial/fees/profits')
            ->assertOk()
            ->assertSee('placeholder="رمز 2FA أو رمز الاسترداد"', false)
            ->assertSee('اعتماد السحب');

        $this->post(route('admin.amial.fees.profits.decide', $request->id), [
            'decision' => 'approve',
            'note' => 'Owner approves the exact allocation after reviewing the financial assessment',
            'owner_code' => '123456',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHas('profit_decision');

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame('25.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));

        $this->post(route('admin.amial.fees.profits.pay'), [
            'allocation_id' => $request->id,
            'cash_account' => 'TREASURY_CASH_RESERVE',
            'proof' => 'BANK-OWNER-WEB-001',
            'reason' => 'Owner confirms the external bank transfer was completed',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHas('profit_approval');

        $payment = ApprovalRequest::where('action_type', PlatformProfitDistributionService::PAID)->firstOrFail();

        $this->actingAs($owner, 'user')
            ->get('/admin/amial/fees/profits')
            ->assertOk()
            ->assertSee('اعتماد السحب');

        $this->post(route('admin.amial.fees.profits.decide', $payment->id), [
            'decision' => 'approve',
            'note' => 'Owner verifies the external bank reference and confirms the amount',
            'owner_code' => 'ABCD-1234',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHas('profit_decision');

        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame('0.0000', $this->balance('PLATFORM_PROFIT_PAYABLE'));
        $this->assertSame('965.0000', $this->balance('TREASURY_CASH_RESERVE'));
        $this->assertSame(1, LedgerJournalEntry::where('source_type', PlatformProfitDistributionService::PAID)->count());
    }

    /** @test */
    public function invalid_owner_step_up_cannot_approve_a_profit_withdrawal(): void
    {
        $owner = $this->soloOwner();
        $request = $this->service()->requestAllocation(
            $owner, '10', 'Owner requests a protected profit withdrawal', 'OWNER-PROFIT-BAD-2FA-001'
        );

        $this->mock(TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(false);
        });

        try {
            app(ApprovalService::class)->approve(
                $owner, $request->id, 'Owner attempts approval with an invalid step-up code',
                ownerCode: '000000'
            );
            $this->fail('Invalid owner 2FA must not approve a profit withdrawal.');
        } catch (DomainException $error) {
            $this->assertSame('OWNER_CODE_INVALID', $error->getMessage());
        }

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(0, LedgerJournalEntry::where('source_type', PlatformProfitDistributionService::ALLOCATE)->count());
    }

    /** @test */
    public function guarded_profit_self_approval_remains_blocked_in_team_mode(): void
    {
        $owner = $this->soloOwner('team');
        $request = $this->service()->requestAllocation(
            $owner, '10', 'Owner requests profit allocation in team mode', 'OWNER-PROFIT-TEAM-001'
        );

        try {
            app(ApprovalService::class)->approve(
                $owner, $request->id, 'Owner attempts self approval while team mode is active',
                ownerCode: '123456'
            );
            $this->fail('Team mode must require an independent checker.');
        } catch (DomainException $error) {
            $this->assertSame('INDEPENDENT_APPROVAL_REQUIRED', $error->getMessage());
        }

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(0, LedgerJournalEntry::where('source_type', PlatformProfitDistributionService::ALLOCATE)->count());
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
