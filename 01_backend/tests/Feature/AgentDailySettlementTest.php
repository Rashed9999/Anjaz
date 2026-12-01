<?php

namespace Tests\Feature;

use App\Models\Agent\AgentBranch;
use App\Models\Agent\AgentDailySettlement;
use App\Models\Agent\AgentStaff;
use App\Models\EMoney;
use App\Models\User;
use App\Services\AgentCounterService;
use App\Services\AgentDailySettlementService;
use App\Services\AgentNetworkService;
use App\Services\AgentShiftService;
use App\Services\AgentStaffService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AMIAL-DAILY-SETTLEMENT-001 — إقفال يوم الوكيل، وتحوّل الورق إلى رصيد.
 *
 * ══════════════════════════════════════════════════════════════════════
 * **ما يُثبته هذا الملفّ: أنّ المال ينتقل فعلاً عند القبول.**
 *
 * تسويةٌ تُعلَّم «مقبولة» ولا يتحرّك بها ريالٌ أسوأ من غيابها: الوكيل يرى
 * يومه مُقفلاً والمنصّة تظنّ أنّها استلمت. وقد وقع هذا في هذا المشروع
 * حرفيّاً حين كان `payout` يمرّ بلا معالجة — فيُقاس هنا الرصيد قبل وبعد.
 */
class AgentDailySettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $company;
    private AgentStaff $hq;
    private AgentBranch $branch;
    private AgentStaff $teller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'super_admin', 'phone' => '967770007700',
        ]);
        EMoney::updateOrCreate(['user_id' => $this->admin->id], ['current_balance' => '9000000']);
        // AMIAL-ADMIN-DOORS-002 — لوحةُ الإقفال اليوميّ وقراراتُها صارت
        // خلف صلاحيّتها: القراءةُ رقابةٌ والقبولُ قرارُ مال.
        app(\App\Services\PlatformRoleService::class)
            ->assign($this->admin, \App\Services\PlatformRoleService::ADMIN);
        $this->admin->refresh();

        $this->company = new User();
        $this->company->email = 'fixture-' . bin2hex(random_bytes(8)) . '@example.test';
        $this->company->forceFill([
            'f_name' => 'البسيري', 'l_name' => 'للصرافة', 'phone' => '967771800001',
            'type' => AGENT_TYPE, 'password' => Hash::make('secret123'),
            'is_kyc_verified' => 1, 'is_active' => 1, 'zone_code' => 'SOUTH',
        ])->save();
        EMoney::create(['user_id' => $this->company->id, 'current_balance' => '0']);

        $this->hq = app(AgentStaffService::class)->ensureHeadOfficeAccount($this->company, 'hq123456');

        $bu = new User();
        $bu->email = 'fixture-' . bin2hex(random_bytes(8)) . '@example.test';
        $bu->forceFill([
            'f_name' => 'فرع المكلا', 'l_name' => 'فرع', 'type' => AGENT_TYPE,
            'phone' => '967771800099', 'password' => Hash::make('secret123'),
            'is_active' => 1, 'is_kyc_verified' => 1, 'zone_code' => 'SOUTH',
        ])->save();
        EMoney::create(['user_id' => $bu->id, 'current_balance' => '5000000']);

        DB::table('agent_profiles')->insert([
            'user_id' => $bu->id, 'parent_agent_id' => $this->company->id, 'agent_level' => 2,
            'business_name' => 'فرع المكلا', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config()->set('amial.branch_working_hours.timezone', 'Asia/Riyadh');
        config()->set('amial.daily_settlement.four_eyes', [
            'threshold' => '500000',
            'currency' => 'YER',
            'first_approver_permission' => 'platform.settlements.decide',
            'second_approver_permission' => 'platform.settlements.decide',
        ]);

        $this->branch = AgentBranch::create([
            'agent_user_id' => $this->company->id, 'branch_user_id' => $bu->id,
            'name' => 'فرع المكلا', 'code' => 'MKL', 'city' => 'حضرموت',
            'phone' => $bu->phone, 'is_active' => true,
            'working_hours' => array_fill_keys(['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'], ['open' => '00:00', 'close' => '23:59']),
        ]);
        $this->branch->till()->create([
            'cash_on_hand' => '3000000', 'max_cash_on_hand' => '9000000', 'min_cash_alert' => '100000',
        ]);
        $this->branch = $this->branch->fresh('till');

        $this->teller = app(AgentStaffService::class)->hire($this->hq, [
            'name' => 'محمد علي', 'role' => AgentStaff::ROLE_TELLER,
            'branch_id' => $this->branch->id, 'password' => 'teller12',
        ]);
    }

    private function customer(?string $phone = null): User
    {
        $c = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'phone' => $phone ?? ('96777280' . random_int(1000, 9999)),
            // مستوى ٣: مبالغُ هذه الاختبارات (حتى ٣٠٠ ألف ورصيدٌ ٥٠٠ ألف) فوق حدود المستوى ٢ (٢٥٠ ألفاً)
            // التي صار الشبّاك يفرضها (AMIAL-COUNTER-TIER-LIMITS-001)، والتسوية لا تتعلق بمستوى العميل.
            'is_active' => 1, 'is_kyc_verified' => 1, 'kyc_tier' => 3,
        ]);
        EMoney::updateOrCreate(['user_id' => $c->id], ['current_balance' => '500000']);

        return $c;
    }

    /** يومُ عملٍ: ورديّةٌ فيها إيداعاتٌ وسحوبات، ثمّ تُغلق. */
    private function workDay(string $deposits = '0', string $withdrawals = '0'): void
    {
        $shift = app(AgentShiftService::class)->open($this->teller, '500000');

        if (bccomp($deposits, '0', 4) > 0) {
            app(AgentCounterService::class)->deposit(
                $this->branch, $this->customer(), $deposits,
                $this->branch->account, 'إيداع', $shift->fresh(),
            );
        }

        if (bccomp($withdrawals, '0', 4) > 0) {
            app(AgentCounterService::class)->withdraw(
                $this->branch, $this->customer(), $withdrawals,
                $this->branch->account, 'سحب', $shift->fresh(),
            );
        }

        $s = $shift->fresh();
        app(AgentShiftService::class)->close($this->teller, $s, $s->expectedCash());
    }

    public function test_counter_deposit_customer_transfer_and_code_withdrawal_reconcile_on_close(): void
    {
        $sender = $this->customer('967772801101');
        $recipient = $this->customer('967772801102');
        $shifts = app(AgentShiftService::class);
        $shift = $shifts->open($this->teller, '500000');
        $this->actingAs($this->teller, 'agent_staff');
        $deposit = $this->postJson(route('agent.counter.deposit'), [
            'customer_id' => $sender->id, 'amount' => '10000',
        ], ['Idempotency-Key' => 'journey-counter-deposit-001'])->assertOk()->json('result');
        $this->assertNotEmpty($deposit['receipt_number']);

        $payments = new class {
            use \App\Traits\TransactionTrait;
        };
        $transfer = $payments->customer_send_money_transaction($sender->id, $recipient->id, '3000', '2');
        $this->assertNotNull($transfer);
        $withdrawal = app(\App\Services\CustomerWithdrawService::class)->request($recipient, '2000');
        $cashOut = $this->postJson(route('agent.counter.withdrawal.execute'), [
            'op_code' => $withdrawal->op_code,
        ], ['Idempotency-Key' => 'journey-counter-withdraw-001'])->assertOk()->json('result');
        $this->assertNotEmpty($cashOut['receipt_number']);

        $this->assertSame(bcsub(bcadd('500000', $deposit['net'], 4), '3002', 4),
            (string) EMoney::where('user_id', $sender->id)->value('current_balance'));
        $this->assertSame(bcsub('503000', (string) $withdrawal->total_debit, 4),
            (string) EMoney::where('user_id', $recipient->id)->value('current_balance'));
        $this->assertSame('508000.0000', (string) $shift->fresh()->expectedCash());
        $shifts->close($this->teller, $shift->fresh(), '508000');

        $settlements = app(AgentDailySettlementService::class);
        $row = $settlements->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());
        $this->assertEquals(1, $row->deposits_count);
        $this->assertEquals(1, $row->withdrawals_count);
        $this->assertEquals('8000.0000', $row->conversion_amount);
        $settlements->accept($row, $this->admin, 'مطابقة النقد المعدود');
        $this->assertSame(AgentDailySettlement::STATUS_ACCEPTED, $row->fresh()->status);
        $this->assertNotNull($row->fresh()->linked_settlement_ulid);
    }


    /**
     * AMIAL-PROD-E2E-001: exercise the live web counter and customer API
     * together. Only provisioning and daily close use services directly.
     * No external network calls, production records or real cash.
     */
    public function test_phase_one_http_money_journey_survives_replays_and_reconciles_each_journal(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config(['amial.operational_governorates' => ['YE-AD']]);

        foreach ([
            ['AGENT_DEPOSIT', 'fixed', '0', '0'],
            ['SEND_MONEY', 'percent', '2', '0'],
            ['CASH_OUT', 'percent', '1', '60'],
        ] as [$code, $type, $rate, $commission]) {
            \App\Models\FeeScheme::create([
                'code' => $code, 'zone_code' => 'SOUTH', 'applies_to' => 'customer',
                'fee_type' => $type, 'percent_rate' => $rate, 'fixed_amount' => '0',
                'agent_commission_percent' => $commission, 'agent_commission_fixed' => '0',
                'bearer' => 'sender', 'version' => 1, 'is_active' => true,
                'effective_from' => now()->subHour(),
            ]);
        }

        $users = [];
        foreach (['+967772801201', '+967772801202'] as $phone) {
            $user = User::factory()->create([
                'phone' => $phone, 'kyc_tier' => 2, 'transaction_pin' => Hash::make('739582'),
                'transaction_pin_set_at' => now(), 'sanction_status' => 'clear', 'sanction_checked' => true,
            ]);
            EMoney::create(['user_id' => $user->id, 'current_balance' => '0',
                'held_balance' => '0', 'pending_balance' => '0', 'charge_earned' => '0', 'zone_code' => 'SOUTH']);
            $users[] = $user;
        }
        [$sender, $recipient] = $users;
        $branchUser = $this->branch->account;
        $balance = static fn (User $user): string => bcadd((string) EMoney::where('user_id', $user->id)->value('current_balance'), '0', 4);
        $held = static fn (User $user): string => bcadd((string) EMoney::where('user_id', $user->id)->value('held_balance'), '0', 4);
        $ledger = static function (User $user): string {
            $id = \App\Models\Ledger\LedgerAccount::where('account_code', 'USER_WALLET_'.$user->id)->value('id');
            if ($id === null) return '0.0000';
            $lines = \App\Models\Ledger\LedgerEntryLine::where('account_id', $id);
            return bcsub((string) (clone $lines)->where('direction', 'credit')->sum('amount'),
                (string) (clone $lines)->where('direction', 'debit')->sum('amount'), 4);
        };
        $assertMatched = function (User ...$owners) use ($balance, $ledger): void {
            foreach ($owners as $owner) {
                $this->assertSame($balance($owner), $ledger($owner), "wallet/ledger mismatch: {$owner->id}");
            }
        };
        $snapshot = static function () use ($sender, $recipient, $branchUser, $balance, $held): array {
            return [
                $balance($sender), $held($sender), $balance($recipient), $held($recipient), $balance($branchUser),
                \App\Models\Ledger\LedgerJournalEntry::count(), \App\Models\Ledger\LedgerEntryLine::count(),
                \App\Models\Transaction::count(), \App\Models\Receipt::count(),
            ];
        };

        $shifts = app(AgentShiftService::class);
        $shift = $shifts->open($this->teller, '500000');
        $this->post(route('agent.login.submit'), [
            'username' => $this->teller->username, 'password' => 'teller12',
        ])->assertRedirect(route('agent.dashboard'));
        $this->getJson(route('agent.counter.state'))->assertOk();

        $depositBody = ['customer_id' => $sender->id, 'amount' => '10000'];
        $depositHeaders = ['Idempotency-Key' => 'prod-e2e-deposit-001'];
        $deposit = $this->postJson(route('agent.counter.deposit'), $depositBody, $depositHeaders)->assertOk();
        $this->assertSame('10000.0000', $balance($sender));
        $this->assertSame('4990000.0000', $balance($branchUser));
        $this->assertNotEmpty($deposit->json('result.receipt_number'));
        $afterDeposit = $snapshot();
        $this->postJson(route('agent.counter.deposit'), $depositBody, $depositHeaders)
            ->assertOk()->assertHeader('X-Idempotent-Replay', '1')
            ->assertJsonPath('result.reference', $deposit->json('result.reference'));
        $this->postJson(route('agent.counter.deposit'), array_replace($depositBody, ['amount' => '11000']), $depositHeaders)
            ->assertStatus(409);
        $this->assertSame($afterDeposit, $snapshot(), 'deposit replay/conflict changed financial records');
        $assertMatched($sender, $recipient, $branchUser);

        \Laravel\Passport\Passport::actingAs($sender->fresh(), [], 'api');
        $quote = $this->postJson('/api/v1/amial/transfer/verify-recipient', [
            'phone' => '772801202', 'amount' => '3000',
        ])->assertOk();
        $this->assertSame($recipient->id, $quote->json('meta.recipient_id'));
        $this->assertSame('60.0000', $quote->json('meta.fee_quote.fee'));
        $body = ['recipient_id' => $recipient->id, 'amount' => '3000',
            'verification_token' => $quote->json('meta.verification_token'), 'pin' => '739582', 'fee' => '0'];
        $headers = ['Idempotency-Key' => 'prod-e2e-transfer-001'];
        $transfer = $this->postJson('/api/v1/amial/transfer/initiate', $body, $headers)->assertOk();
        $ulid = (string) $transfer->json('meta.transfer_ulid');
        $this->assertNotEmpty($ulid);
        $this->assertSame('3060.0000', $transfer->json('meta.total_debited'));
        $this->assertSame('6940.0000', $balance($sender));
        $this->assertSame('0.0000', $balance($recipient));
        $afterHold = $snapshot();
        $this->postJson('/api/v1/amial/transfer/initiate', $body, $headers)
            ->assertOk()->assertHeader('X-Idempotent-Replay', '1')
            ->assertJsonPath('meta.transfer_ulid', $ulid);
        $this->assertSame($afterHold, $snapshot(), 'transfer retry duplicated the hold');
        $this->travel((int) $transfer->json('meta.seconds_remaining') + 2)->seconds();
        $this->getJson("/api/v1/amial/transfer/{$ulid}/status")->assertOk()->assertJsonPath('meta.status', 'completed');
        $this->assertSame('3000.0000', $balance($recipient));
        $afterRelease = $snapshot();
        $this->getJson("/api/v1/amial/transfer/{$ulid}/status")->assertOk()->assertJsonPath('meta.status', 'completed');
        $this->assertSame($afterRelease, $snapshot(), 'transfer release ran twice');
        $assertMatched($sender, $recipient, $branchUser);

        \Laravel\Passport\Passport::actingAs($recipient->fresh(), [], 'api');
        $withdrawBody = ['amount' => '2000', 'pin' => '739582'];
        $withdrawHeaders = ['Idempotency-Key' => 'prod-e2e-withdraw-request-001'];
        $withdraw = $this->postJson('/api/v1/amial/withdraw/request', $withdrawBody, $withdrawHeaders)
            ->assertOk()->assertJsonPath('code', 'WITHDRAW_PENDING');
        $requestId = (int) $withdraw->json('meta.request_id');
        $opCode = (string) $withdraw->json('meta.op_code');
        $this->assertNotEmpty($opCode);
        $request = \App\Models\WithdrawalRequest::findOrFail($requestId);
        $this->assertSame('20.0000', bcadd((string) $request->fee, '0', 4));
        $this->assertSame('12.0000', bcadd((string) $request->agent_commission, '0', 4));
        $this->assertSame('8.0000', bcadd((string) $request->platform_profit, '0', 4));
        $this->assertSame('980.0000', $balance($recipient));
        $this->assertSame('2020.0000', $held($recipient));
        $afterRequest = $snapshot();
        $this->postJson('/api/v1/amial/withdraw/request', $withdrawBody, $withdrawHeaders)
            ->assertOk()->assertHeader('X-Idempotent-Replay', '1')->assertJsonPath('meta.op_code', $opCode);
        $this->assertSame($afterRequest, $snapshot(), 'withdraw request retry duplicated the hold');

        $this->actingAs($this->teller, 'agent_staff');
        $cashOutBody = ['op_code' => $opCode];
        $cashOutHeaders = ['Idempotency-Key' => 'prod-e2e-cashout-001'];
        $cashOut = $this->postJson(route('agent.counter.withdrawal.execute'), $cashOutBody, $cashOutHeaders)->assertOk();
        $this->assertNotEmpty($cashOut->json('result.receipt_number'));
        $this->assertSame('completed', $request->fresh()->status);
        $this->assertSame('980.0000', $balance($recipient));
        $this->assertSame('0.0000', $held($recipient));
        $this->assertSame('4992012.0000', $balance($branchUser));
        $afterCashOut = $snapshot();
        $this->postJson(route('agent.counter.withdrawal.execute'), $cashOutBody, $cashOutHeaders)
            ->assertOk()->assertHeader('X-Idempotent-Replay', '1')
            ->assertJsonPath('result.receipt_number', $cashOut->json('result.receipt_number'));
        $duplicate = $this->postJson(route('agent.counter.withdrawal.execute'), $cashOutBody,
            ['Idempotency-Key' => 'prod-e2e-cashout-different-key']);
        $this->assertGreaterThanOrEqual(400, $duplicate->status());
        $this->assertLessThan(500, $duplicate->status());
        $this->assertSame($afterCashOut, $snapshot(), 'cash-out replay paid twice');
        $assertMatched($sender, $recipient, $branchUser);

        $fresh = $shift->fresh();
        $this->assertSame(1, $fresh->deposits_count);
        $this->assertSame(1, $fresh->withdrawals_count);
        $this->assertSame('508000.0000', $fresh->expectedCash());
        $this->assertSame('508000.0000', $fresh->cash_on_hand);
        $closed = $shifts->close($this->teller, $fresh, '508000');
        $this->assertSame('0.0000', $closed->variance);

        $settlements = app(AgentDailySettlementService::class);
        $row = $settlements->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());
        $this->assertSame('8000.0000', bcadd((string) $row->conversion_amount, '0', 4));
        $before = $balance($this->company);
        $settlements->accept($row, $this->admin, 'اختبار نقد معدود');
        $this->assertSame(AgentDailySettlement::STATUS_ACCEPTED, $row->fresh()->status);
        $this->assertSame('8000.0000', bcsub($balance($this->company), $before, 4));
        $after = $snapshot();
        $companyAfter = $balance($this->company);
        try {
            $settlements->accept($row->fresh(), $this->admin, 'إعادة الطلب');
            $this->fail('Duplicate settlement approval succeeded');
        } catch (\DomainException $error) {
            $this->assertStringContainsString('ليست بانتظار القرار', $error->getMessage());
        }
        $this->assertSame($companyAfter, $balance($this->company));
        $this->assertSame($after, $snapshot());
        $assertMatched($sender, $recipient, $branchUser, $this->company);

        // Every entry (including reversals) must independently balance. A global
        // debit/credit sum can hide two oppositely wrong entries.
        $entries = \App\Models\Ledger\LedgerJournalEntry::with('lines')->get();
        $this->assertGreaterThan(4, $entries->count(), 'financial journey produced no meaningful ledger');
        foreach ($entries as $entry) {
            $this->assertGreaterThanOrEqual(2, $entry->lines->count(), "empty journal {$entry->id}");
            $debit = '0.0000'; $credit = '0.0000';
            foreach ($entry->lines as $line) {
                $this->assertContains($line->direction, ['debit', 'credit']);
                $this->assertGreaterThan(0, bccomp((string) $line->amount, '0', 4));
                if ($line->direction === 'debit') $debit = bcadd($debit, (string) $line->amount, 4);
                else $credit = bcadd($credit, (string) $line->amount, 4);
            }
            $this->assertSame($debit, $credit, "unbalanced journal {$entry->id}");
        }
    }

    /**
     * AMIAL-FEE-REVENUE-E2E-001: paid counter deposit must agree across
     * actual receipt, wallet, journal, fee register and owner report.
     * No mock of the fee engine; no real money or external provider.
     */
    public function test_paid_counter_deposit_recognizes_platform_revenue_in_all_financial_views(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \App\Models\FeeScheme::create([
            'code' => 'AGENT_DEPOSIT', 'zone_code' => 'SOUTH', 'applies_to' => 'agent',
            'fee_type' => 'percent', 'percent_rate' => '1', 'fixed_amount' => '0',
            'agent_commission_percent' => '60', 'agent_commission_fixed' => '0',
            'bearer' => 'receiver', 'version' => 1, 'is_active' => true,
            'effective_from' => now()->subHour(),
        ]);
        $customer = $this->customer('967772801401');
        $shift = app(AgentShiftService::class)->open($this->teller, '500000');
        $this->actingAs($this->teller, 'agent_staff');
        $body = ['customer_id' => $customer->id, 'amount' => '10000'];
        $headers = ['Idempotency-Key' => 'prod-fee-deposit-revenue'];
        $response = $this->postJson(route('agent.counter.deposit'), $body, $headers)->assertOk();
        $this->assertSame('100.0000', $response->json('result.fee'));
        $this->assertSame('60.0000', $response->json('result.commission'));
        $this->assertSame('9900.0000', $response->json('result.net'));
        $this->assertSame('509900.0000', (string) EMoney::where('user_id', $customer->id)->value('current_balance'));
        $this->assertSame('4990060.0000', (string) EMoney::where('user_id', $this->branch->branch_user_id)->value('current_balance'));
        $this->assertSame('510000.0000', $shift->fresh()->expectedCash());
        $this->postJson(route('agent.counter.deposit'), $body, $headers)->assertOk()
            ->assertHeader('X-Idempotent-Replay', '1');
        $this->assertSame(1, \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'agent_deposit_fee')->count());
        $this->assertPlatformRevenueTruth('100.0000', '60.0000', '40.0000');
    }

    public function test_customer_code_cash_out_recognizes_platform_revenue_and_embedded_commission(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \App\Models\FeeScheme::create([
            'code' => 'CASH_OUT', 'zone_code' => 'SOUTH', 'applies_to' => 'customer',
            'fee_type' => 'percent', 'percent_rate' => '1', 'fixed_amount' => '0',
            'agent_commission_percent' => '60', 'agent_commission_fixed' => '0',
            'bearer' => 'sender', 'version' => 1, 'is_active' => true,
            'effective_from' => now()->subHour(),
        ]);
        $customer = $this->customer('967772801402');
        $shift = app(AgentShiftService::class)->open($this->teller, '500000');
        // Cancellation must not recognize revenue.
        $service = app(\App\Services\CustomerWithdrawService::class);
        $cancelled = $service->request($customer, '2000');
        $service->cancel($customer, $cancelled->id);
        $this->assertSame('500000.0000', (string) EMoney::where('user_id', $customer->id)->value('current_balance'));
        $this->assertSame(0, \App\Models\PlatformFeeEntry::count());
        $req = $service->request($customer, '2000');
        $this->assertSame('20.0000', bcadd((string) $req->fee, '0', 4));
        $this->assertSame('12.0000', bcadd((string) $req->agent_commission, '0', 4));
        $this->assertSame('8.0000', bcadd((string) $req->platform_profit, '0', 4));
        $this->actingAs($this->teller, 'agent_staff');
        $body = ['op_code' => $req->op_code];
        $headers = ['Idempotency-Key' => 'prod-fee-cashout-revenue'];
        $this->postJson(route('agent.counter.withdrawal.execute'), $body, $headers)->assertOk();
        $this->postJson(route('agent.counter.withdrawal.execute'), $body, $headers)->assertOk()
            ->assertHeader('X-Idempotent-Replay', '1');
        $this->assertSame('497980.0000', (string) EMoney::where('user_id', $customer->id)->value('current_balance'));
        $this->assertSame('5002012.0000', (string) EMoney::where('user_id', $this->branch->branch_user_id)->value('current_balance'));
        $this->assertSame('498000.0000', $shift->fresh()->expectedCash());
        $this->assertSame(1, \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'cash_out_executed')->count());
        $this->assertPlatformRevenueTruth('20.0000', '12.0000', '8.0000');
    }

    private function assertPlatformRevenueTruth(string $gross, string $commission, string $revenue): void
    {
        $account = \App\Models\Ledger\LedgerAccount::where('account_code', 'PLATFORM_FEE')->firstOrFail();
        $lines = \App\Models\Ledger\LedgerEntryLine::where('account_id', $account->id);
        $ledger = bcsub((string) (clone $lines)->where('direction', 'credit')->sum('amount'),
            (string) (clone $lines)->where('direction', 'debit')->sum('amount'), 4);
        $report = app(\App\Services\FeeProfitReportService::class)->forPeriod(now()->startOfDay(), now()->endOfDay());
        $entries = bcadd((string) \App\Models\PlatformFeeEntry::sum('amount'), '0', 4);
        $this->assertSame([
            'ledger' => $revenue, 'fee_register' => $revenue,
            'report_gross' => $gross, 'report_net' => $revenue,
            'report_commission' => $commission, 'report_unexplained' => '0.0000',
            'balanced' => true,
        ], [
            'ledger' => $ledger, 'fee_register' => $entries,
            'report_gross' => $report['gross'], 'report_net' => $report['net'],
            'report_commission' => $report['agent_commission'], 'report_unexplained' => $report['unexplained'],
            'balanced' => $report['balanced'],
        ], 'The revenue ledger, collection register and owner report must agree independently');
    }

    private function inWindow(): Carbon
    {
        return now()->startOfDay()->addHours(22)->addMinutes(30);
    }

    // ══════════════════════════════════════════════════════════════════
    // النافذة
    // ══════════════════════════════════════════════════════════════════

    /** @test */
    public function the_window_is_closed_before_ten_at_night(): void
    {
        $w = app(AgentDailySettlementService::class)->windowState(
            now()->toDateString(), now()->startOfDay()->addHours(15));

        $this->assertFalse($w['open']);
        $this->assertSame('not_yet', $w['state']);
        $this->assertStringContainsString('لم تُفتح', $w['message']);
    }

    /** @test */
    public function the_window_is_open_between_ten_and_midnight(): void
    {
        $w = app(AgentDailySettlementService::class)->windowState(
            now()->toDateString(), $this->inWindow());

        $this->assertTrue($w['open']);
        $this->assertSame('on_time', $w['state']);
    }

    /**
     * @test
     *
     * **ومن تأخّر لا يُفتح له الباب تلقائياً.** مالٌ بلا غطاءٍ مقابلٍ ليلةً
     * كاملة يُسجَّل ويُراجَع، ولا يُغتفر بصمت.
     */
    public function after_midnight_the_day_is_locked_and_says_who_can_open_it(): void
    {
        $date = now()->subDay()->toDateString();

        $w = app(AgentDailySettlementService::class)->windowState($date, now());
        $this->assertFalse($w['open']);
        $this->assertSame('closed', $w['state']);
        $this->assertStringContainsString('فكّاً من إدارة أميال', $w['message']);

        $this->workDay('100000');

        $this->expectExceptionMessageMatches('/فكّاً من إدارة أميال/');
        app(AgentDailySettlementService::class)->submit($this->company, $this->hq, $date, now());
    }

    /** @test */
    public function amial_can_unlock_a_late_day_and_the_lateness_is_never_erased(): void
    {
        $date = now()->subDay()->toDateString();
        $this->workDay('100000');

        app(AgentDailySettlementService::class)
            ->unlock($this->company, $date, $this->admin, 'انقطاع الإنترنت في المكلا ليلة أمس');

        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, $date, now());

        // رُفعت — لكنّها ليست «في وقتها».
        $this->assertSame(AgentDailySettlement::STATUS_SUBMITTED, $row->status);
        $this->assertSame('unlocked', $row->window_state);
        $this->assertNotSame('on_time', $row->window_state);
        $this->assertStringContainsString('الإنترنت', $row->unlock_reason);
    }

    /** @test */
    public function a_teller_cannot_file_the_company_day(): void
    {
        $this->workDay('100000');

        $this->expectExceptionMessage('الإدارة العامّة');
        app(AgentDailySettlementService::class)
            ->submit($this->company, $this->teller, now()->toDateString(), $this->inWindow());
    }

    public function test_a_teller_cannot_open_a_new_shift_after_daily_close(): void
    {
        app(AgentDailySettlementService::class)->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());
        $this->expectExceptionMessage('أُقفلت تسوية اليوم');
        app(AgentShiftService::class)->open($this->teller, '0');
    }

    /** @test */
    public function a_day_cannot_be_filed_twice(): void
    {
        $this->workDay('100000');
        $date = now()->toDateString();

        app(AgentDailySettlementService::class)->submit($this->company, $this->hq, $date, $this->inWindow());

        $this->expectExceptionMessage('مرفوعةٌ بالفعل');
        app(AgentDailySettlementService::class)->submit($this->company, $this->hq, $date, $this->inWindow());
    }

    // ══════════════════════════════════════════════════════════════════
    // التحوّل: الريال الحقيقيّ ⇄ الإلكترونيّ
    // ══════════════════════════════════════════════════════════════════

    /**
     * @test
     *
     * إيداعاتٌ أكثر ⇒ في يد الوكيل ورقٌ زائدٌ ورصيدٌ ناقص. فيسلّم الورق
     * ويستلم رصيداً — **والرصيد يزيد فعلاً عند القبول.**
     */
    public function a_day_of_deposits_turns_the_agents_paper_cash_into_float(): void
    {
        $this->workDay('300000', '100000');   // صافي +٢٠٠٠٠٠ ورقاً

        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $this->assertSame('topup', $row->conversion);
        $this->assertSame('200000.0000', bcadd((string) $row->conversion_amount, '0', 4));

        $before = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        app(AgentDailySettlementService::class)->accept($row, $this->admin, 'استُلم النقد في خزينة الشحر');

        $after = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        // **المال تحرّك.** ولولا هذا القياس لكانت الحالة «مقبولة» بلا نقل.
        $this->assertSame('200000.0000', bcsub($after, $before, 4));
        $this->assertSame(AgentDailySettlement::STATUS_ACCEPTED, $row->fresh()->status);
        $this->assertNotNull($row->fresh()->linked_settlement_ulid);
    }

    /**
     * @test
     *
     * سحوباتٌ أكثر ⇒ امتلأ رصيدُه وفرغ درجُه. فيعيد الرصيد ويستلم ورقاً —
     * **والرصيد ينقص فعلاً.**
     */
    public function a_day_of_withdrawals_turns_float_back_into_paper_cash(): void
    {
        // رصيدٌ ابتدائيّ للشركة ليُصرَف منه.
        app(AgentNetworkService::class)->adminCreditAgent($this->company, '400000', $this->admin);

        $this->workDay('50000', '250000');    // صافي −٢٠٠٠٠٠ ورقاً

        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $this->assertSame('payout', $row->conversion);
        $this->assertSame('200000.0000', bcadd((string) $row->conversion_amount, '0', 4));

        $before = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');
        app(AgentDailySettlementService::class)->accept($row, $this->admin, 'سُلّم النقد للوكيل');
        $after = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        $this->assertSame('-200000.0000', bcsub($after, $before, 4));
    }

    /** @test */
    public function a_balanced_day_moves_nothing_and_says_so(): void
    {
        $this->workDay('150000', '150000');

        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $this->assertSame('none', $row->conversion);

        $before = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');
        app(AgentDailySettlementService::class)->accept($row, $this->admin);
        $after = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        $this->assertSame('0.0000', bcsub($after, $before, 4));
    }

    /**
     * @test
     *
     * **الورقُ والرصيد متعاكسان دائماً.** كلّ ريالٍ إلكترونيٍّ خرج من الوكيل
     * يقابله ريالٌ ورقيٌّ دخل درجه. ولو انفكّ هذا الترابط لصار في الشبكة
     * رصيدٌ بلا غطاء.
     */
    public function cash_and_float_always_move_in_opposite_directions(): void
    {
        $this->workDay('300000', '100000');

        $day = app(AgentDailySettlementService::class)
            ->computeDay($this->company, now()->toDateString());

        $this->assertSame('200000.0000', bcadd($day['net_cash'], '0', 4));
        $this->assertSame('-200000.0000', bcadd($day['net_float'], '0', 4));
        $this->assertSame('0.0000', bcadd(bcadd($day['net_cash'], $day['net_float'], 4), '0', 4));
    }

    // ══════════════════════════════════════════════════════════════════
    // التفاصيل التي تُرفع
    // ══════════════════════════════════════════════════════════════════

    /** @test */
    public function the_filing_carries_the_details_not_just_a_number(): void
    {
        $this->workDay('300000', '100000');

        $day = app(AgentDailySettlementService::class)
            ->computeDay($this->company, now()->toDateString());

        $this->assertSame(1, $day['deposits_count']);
        $this->assertSame('300000.0000', bcadd($day['deposits_total'], '0', 4));
        $this->assertSame(1, $day['withdrawals_count']);
        $this->assertSame('100000.0000', bcadd($day['withdrawals_total'], '0', 4));
        $this->assertSame(1, $day['shifts_closed']);
        $this->assertArrayHasKey('flags', $day);
    }

    /** @test */
    public function a_large_variance_is_flagged_for_amial_to_look_at(): void
    {
        $shift = app(AgentShiftService::class)->open($this->teller, '500000');
        app(AgentCounterService::class)->deposit(
            $this->branch, $this->customer(), '100000',
            $this->branch->account, 'إيداع', $shift->fresh());

        $s = $shift->fresh();
        // عجزٌ ٦٠٬٠٠٠ فوق الحدّ ٥٠٬٠٠٠.
        app(AgentShiftService::class)->close(
            $this->teller, $s, bcsub($s->expectedCash(), '60000', 4), 'نقصٌ كبير يُحقَّق فيه');

        $day = app(AgentDailySettlementService::class)
            ->computeDay($this->company, now()->toDateString());

        $this->assertSame(1, $day['shortage_count']);
        $this->assertSame('60000.0000', bcadd($day['shortage_total'], '0', 4));
        $this->assertGreaterThan(0, $day['suspicious_count']);
        $this->assertNotEmpty($day['flags']);
    }

    /**
     * @test
     *
     * **ورديّةٌ لم تُغلق تُرفع صراحةً** — درجٌ بلا شهادة إنسان، وهي حالةٌ
     * تُذكر لا تُترك ضمن «لا فروق».
     */
    public function an_unclosed_shift_is_reported_not_silently_ignored(): void
    {
        app(AgentShiftService::class)->open($this->teller, '100000');

        $day = app(AgentDailySettlementService::class)
            ->computeDay($this->company, now()->toDateString());

        $this->assertSame(1, $day['unclosed_shifts']);
        $this->assertGreaterThan(0, $day['suspicious_count']);
    }

    /** @test */
    public function an_unclosed_shift_blocks_the_normal_daily_close(): void
    {
        app(AgentShiftService::class)->open($this->teller, '100000');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ورديات مفتوحة');
        app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());
    }

    /** فرقٌ كبيرٌ مغلق بلا مراجعة ليس «يوماً سليماً» يمكن تحويله. */
    public function an_unreviewed_shift_variance_blocks_the_normal_daily_close(): void
    {
        $shift = app(AgentShiftService::class)->open($this->teller, '500000');
        app(AgentCounterService::class)->deposit(
            $this->branch, $this->customer(), '100000',
            $this->branch->account, 'إيداع', $shift->fresh(),
        );

        $fresh = $shift->fresh();
        app(AgentShiftService::class)->close(
            $this->teller, $fresh, bcsub($fresh->expectedCash(), '60000', 4), 'فرق كبير قيد المراجعة',
        );

        $day = app(AgentDailySettlementService::class)
            ->computeDay($this->company, now()->toDateString());
        $this->assertGreaterThan(0, $day['pending_review']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('مراجعة فروق الورديات');
        app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());
    }

    // ══════════════════════════════════════════════════════════════════
    // شاشة أميال
    // ══════════════════════════════════════════════════════════════════

    /**
     * @test
     *
     * **من لم يرفع يتصدّر الجدول.** قائمةٌ تعرض المرفوع وحده تُخفي بالضبط
     * ما يُفتح لأجله هذا التبويب.
     */
    public function the_network_board_shows_who_did_not_file(): void
    {
        $board = app(AgentDailySettlementService::class)->networkDay(now()->toDateString());

        $this->assertSame(1, $board['totals']['agents']);
        $this->assertSame(1, $board['totals']['not_submitted']);
        $this->assertSame('not_submitted', $board['rows'][0]['status']);
        $this->assertSame('لم يرفع تسوية اليوم', $board['rows'][0]['status_label']);
    }

    /** @test */
    public function the_board_endpoint_is_reachable_and_lists_the_day(): void
    {
        $this->workDay('300000');
        app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $j = $this->actingAs($this->admin, 'user')
            ->getJson(route('admin.amial.hub.agents.daily', ['date' => now()->toDateString()]))
            ->assertOk()->json();

        $this->assertSame(1, $j['totals']['awaiting']);
        $this->assertSame('topup', $j['rows'][0]['conversion']);
    }

    /** @test */
    public function rejecting_without_a_reason_is_refused(): void
    {
        $this->workDay('100000');
        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $this->expectExceptionMessage('سببُ الرفض إلزاميّ');
        app(AgentDailySettlementService::class)->reject($row, $this->admin, 'لا');
    }

    /** @test */
    public function a_rejected_day_moves_no_money(): void
    {
        $this->workDay('300000');
        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $before = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');
        app(AgentDailySettlementService::class)
            ->reject($row, $this->admin, 'النقد المسلَّم لا يطابق الكشف — أعد الجرد');
        $after = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        $this->assertSame('0.0000', bcsub($after, $before, 4));
        $this->assertSame(AgentDailySettlement::STATUS_REJECTED, $row->fresh()->status);
    }

    /**
     * @test
     *
     * AGT-GAP-004 — نسخةٌ قديمةٌ من الصفّ (قرأها طلبٌ متزامنٌ قبل القبول الأوّل) لا تقبل
     * التسويةَ ثانيةً ولا تحرّك المالَ مرّتين: القفلُ وفحصُ الحالة داخل المعاملة.
     */
    public function a_stale_row_cannot_accept_or_reject_a_settlement_twice(): void
    {
        $this->workDay('300000', '100000');

        $row = app(AgentDailySettlementService::class)
            ->submit($this->company, $this->hq, now()->toDateString(), $this->inWindow());

        $stale = clone $row;
        $before = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        app(AgentDailySettlementService::class)->accept($row, $this->admin, 'استُلم النقد');
        $afterFirst = (string) EMoney::where('user_id', $this->company->id)->value('current_balance');

        try {
            app(AgentDailySettlementService::class)->accept($stale, $this->admin, 'نقرةٌ ثانية');
            $this->fail('القبول الثاني مرّ');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('ليست بانتظار القرار', $e->getMessage());
        }

        try {
            app(AgentDailySettlementService::class)->reject(clone $stale, $this->admin, 'رفضٌ متأخّرٌ بعد القبول');
            $this->fail('الرفض بعد القبول مرّ');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('ليست بانتظار القرار', $e->getMessage());
        }

        $this->assertSame('200000.0000', bcsub($afterFirst, $before, 4));
        $this->assertSame($afterFirst, (string) EMoney::where('user_id', $this->company->id)->value('current_balance'));
        $this->assertSame(AgentDailySettlement::STATUS_ACCEPTED, $row->fresh()->status);
    }
}
