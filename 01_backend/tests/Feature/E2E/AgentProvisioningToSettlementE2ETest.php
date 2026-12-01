<?php

namespace Tests\Feature\E2E;

use App\Models\Agent\AgentBranch;
use App\Models\Agent\AgentDailySettlement;
use App\Models\Agent\AgentStaff;
use App\Models\Agent\AgentShift;
use App\Models\AgentProfile;
use App\Models\EMoney;
use App\Models\FeeScheme;
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerEntryLine;
use App\Models\Ledger\LedgerJournalEntry;
use App\Models\Receipt;
use App\Models\User;
use App\Services\PlatformRoleService;
use App\Services\Muwathaq\MuwathaqWelcomeEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * AMIAL-AGENT-PRODUCTION-E2E-001.
 * Signed approval boundary -> OTP -> real agent web login -> two branches ->
 * treasury and branch funding -> staff -> drawer -> customer cash in/out ->
 * day close -> independent platform approval. Provider only is simulated.
 * Does not exercise the upstream Muwathaq reviewer UI or live cash.
 */
class AgentProvisioningToSettlementE2ETest extends TestCase
{
    use RefreshDatabase;

    private function balance(int $id): string
    {
        return bcadd((string) EMoney::where('user_id', $id)->value('current_balance'), '0', 4);
    }

    private function assertWalletMatchesLedger(int $id): void
    {
        $account = LedgerAccount::where('account_code', "USER_WALLET_{$id}")->first();
        $this->assertNotNull($account, "Missing wallet ledger account: {$id}");
        $lines = LedgerEntryLine::where('account_id', $account->id);
        $actual = bcsub((string) (clone $lines)->where('direction', 'credit')->sum('amount'),
            (string) (clone $lines)->where('direction', 'debit')->sum('amount'), 4);
        $this->assertSame($this->balance($id), $actual, "Wallet/ledger divergence: {$id}");
    }

    public function test_agent_from_signed_account_creation_to_independent_daily_settlement(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'muwathaq.decision_secret' => 'agent-e2e-isolated-secret',
            'amial_otp.account_activation_channel' => 'email',
            'amial_otp.resend.api_key' => 'isolated-test-resend',
            'amial.operational_governorates' => ['YE-AD'],
            'amial.branch_working_hours.timezone' => 'Asia/Riyadh',
            'amial.daily_settlement.window_start_hour' => 22,
            'amial.daily_settlement.window_end_hour' => 24,
            'amial.daily_settlement.four_eyes' => [
                'threshold' => '500000', 'currency' => 'YER',
                'first_approver_permission' => 'platform.settlements.decide',
                'second_approver_permission' => 'platform.settlements.decide',
            ],
        ]);
        $otp = null;
        Http::fake(['api.resend.com/*' => function ($request) use (&$otp) {
            preg_match('/(?<!\d)\d{6}(?!\d)/u', (string) ($request['text'] ?? ''), $m);
            $otp = $m[0] ?? null;
            return Http::response(['id' => 'agent-e2e-mail'], 200);
        }]);
        foreach ([['AGENT_DEPOSIT', 'fixed', '0', '0'], ['CASH_OUT', 'percent', '1', '60']] as [$code, $type, $rate, $commission]) {
            FeeScheme::create([
                'code' => $code, 'zone_code' => 'SOUTH', 'applies_to' => 'customer',
                'fee_type' => $type, 'percent_rate' => $rate, 'fixed_amount' => '0',
                'agent_commission_percent' => $commission, 'agent_commission_fixed' => '0',
                'bearer' => 'sender', 'version' => 1, 'is_active' => true,
                'effective_from' => now()->subHour(),
            ]);
        }

        $phone = '967772811301';
        $email = 'agent-provision-e2e@example.test';
        $ulid = (string) Str::ulid();
        $event = [
            'event_version' => 1, 'event_type' => 'account.approved',
            'application_ulid' => $ulid, 'decision_reference' => 'AGENT-E2E-001',
            'subject_kind' => 'agent', 'verification_path' => 'agent_operation',
            'applicant' => ['f_name' => 'وكيل', 'l_name' => 'اختبار', 'phone' => $phone,
                'dial_country_code' => '+967', 'email' => $email],
            'subject' => ['store_name' => 'شركة الاختبار', 'operating_address' => 'عدن'],
            'decision_context' => ['policy_version' => 'agent-operation-v1',
                'reviewer_reference' => 'reviewer-e2e', 'verified_owner_identity' => true,
                'admin_provisioned' => true, 'verified_residence_governorate' => 'YE-AD'],
        ];
        $signed = function (array $payload, bool $valid = true) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $timestamp = (string) time();
            return $this->call('POST', '/api/v1/internal/muwathaq/provisioning', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_MUWATHAQ_TIMESTAMP' => $timestamp,
                'HTTP_X_MUWATHAQ_SIGNATURE' => $valid
                    ? hash_hmac('sha256', $timestamp.'.'.$body, 'agent-e2e-isolated-secret')
                    : str_repeat('0', 64),
            ], $body);
        };
        $signed($event, false)->assertUnauthorized();
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $created = $signed($event)->assertStatus(201)->assertJsonPath('code', 'MUWATHAQ_ACCOUNT_PROVISIONED');
        $company = User::findOrFail((int) $created->json('data.user_id'));
        $this->assertSame(AGENT_TYPE, (int) $company->type);
        $this->assertSame('active', AgentProfile::where('user_id', $company->id)->value('status'));
        $this->assertSame('0.0000', $this->balance($company->id));
        $signed($event)->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.user_id', $company->id);
        $this->assertSame(1, EMoney::where('user_id', $company->id)->count());

        // Run the actual welcome service with only its external provider faked.
        app(MuwathaqWelcomeEmailService::class)->send($company, 'agent', $ulid);
        $this->assertNotNull($otp, 'No activation OTP was issued');
        $activation = ['email' => $email, 'otp' => $otp, 'password' => 'Agent#Test2026',
            'password_confirmation' => 'Agent#Test2026', 'pin' => '739582', 'pin_confirmation' => '739582'];
        $this->postJson('/api/v1/auth/activate', array_replace($activation, ['otp' => $otp === '000000' ? '111111' : '000000']))
            ->assertStatus(422);
        $this->postJson('/api/v1/auth/activate', $activation)->assertOk()->assertJsonPath('code', 'ACCOUNT_ACTIVATED');
        $this->assertTrue(Hash::check('Agent#Test2026', $company->fresh()->password));
        $this->postJson('/api/v1/auth/activate', $activation)->assertStatus(422);

        $admin = User::factory()->admin()->create();
        EMoney::create(['user_id' => $admin->id, 'current_balance' => '0']);
        app(PlatformRoleService::class)->assign($admin, PlatformRoleService::ADMIN);
        $this->actingAs($admin->fresh(), 'user')
            ->postJson(route('admin.amial.hub.agents.credit', ['id' => $company->id]), [
                'amount' => '100000', 'reference' => 'AGENT-E2E-TREASURY',
            ])->assertOk();
        $this->assertSame('100000.0000', $this->balance($company->id));

        $this->post(route('agent.login.submit'), ['username' => $company->phone, 'password' => 'Agent#Test2026'])
            ->assertRedirect(route('agent.dashboard'));
        $this->assertAuthenticated('agent_staff');
        $this->assertGuest('user');
        $this->get(route('agent.dashboard'))->assertOk();

        $branches = [];
        foreach ([['E2A', '967772811302', '50000'], ['E2B', '967772811303', '20000']] as [$code, $branchPhone, $fund]) {
            $body = ['name' => 'فرع '.$code, 'code' => $code, 'phone' => $branchPhone,
                'email' => strtolower($code).'@example.test', 'password' => 'Branch#Test2026', 'city' => 'عدن'];
            $this->postJson(route('agent.branch.create'), $body)->assertOk();
            $branch = AgentBranch::where('agent_user_id', $company->id)->where('code', $code)->firstOrFail();
            $this->assertSame('0.0000', $this->balance($branch->branch_user_id));
            $this->assertSame($company->id, (int) AgentProfile::where('user_id', $branch->branch_user_id)->value('parent_agent_id'));
            $this->postJson(route('agent.branch.hours', ['id' => $branch->id]), [
                'hours' => array_fill_keys(['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'], ['open' => '00:00', 'close' => '23:59']),
            ])->assertOk();
            $fundBody = ['amount' => $fund, 'note' => 'تمويل الفرع للاختبار'];
            $fundHeaders = ['Idempotency-Key' => 'agent-e2e-fund-'.$code];
            $this->postJson(route('agent.branch.fund', ['id' => $branch->id]), $fundBody, $fundHeaders)->assertOk();
            $this->postJson(route('agent.branch.fund', ['id' => $branch->id]), $fundBody, $fundHeaders)
                ->assertOk()->assertHeader('X-Idempotent-Replay', '1');
            $this->assertSame(bcadd($fund, '0', 4), $this->balance($branch->branch_user_id));
            $branches[] = $branch;
        }
        [$branch, $other] = $branches;
        $this->assertSame('30000.0000', $this->balance($company->id));
        $this->postJson(route('agent.branch.cash', ['id' => $branch->id]), [
            'direction' => 'in', 'amount' => '30000', 'note' => 'عهدة نقدية للاختبار',
        ], ['Idempotency-Key' => 'agent-e2e-cash-fund'])->assertOk();

        $staffResponse = $this->postJson(route('agent.staff.store'), [
            'name' => 'صراف الاختبار', 'role' => AgentStaff::ROLE_TELLER,
            'branch_id' => $branch->id, 'password' => 'Teller#Test2026',
        ])->assertOk();
        $username = (string) $staffResponse->json('username');
        $this->assertNotEmpty($username);
        $this->post(route('agent.logout.post'))->assertRedirect(route('agent.login'));
        $this->post(route('agent.login.submit'), ['username' => $username, 'password' => 'Teller#Test2026'])
            ->assertRedirect(route('agent.dashboard'));
        $this->getJson(route('agent.counter.state'))->assertOk()->assertJsonPath('branch.id', $branch->id);
        $this->getJson(route('agent.staff.shifts', ['branch_id' => $other->id]))->assertStatus(403);
        $this->postJson(route('agent.branch.fund', ['id' => $other->id]), [
            'amount' => '1000', 'note' => 'محاولة خارج الصلاحيات',
        ], ['Idempotency-Key' => 'agent-e2e-denied-fund'])->assertStatus(403);

        $this->postJson(route('agent.counter.shift.open'), ['opening_float' => '20000'],
            ['Idempotency-Key' => 'agent-e2e-shift-open'])->assertOk();
        $staff = AgentStaff::where('username', $username)->firstOrFail();
        $shift = $staff->openShift();
        $this->assertNotNull($shift);
        $this->assertSame('20000.0000', (string) $shift->cash_on_hand);

        $customer = User::factory()->create(['phone' => '967772811304', 'transaction_pin' => Hash::make('582937'),
            'sanction_status' => 'clear', 'sanction_checked' => true]);
        EMoney::create(['user_id' => $customer->id, 'current_balance' => '0', 'zone_code' => 'SOUTH']);
        $dep = ['customer_id' => $customer->id, 'amount' => '10000'];
        $depKey = ['Idempotency-Key' => 'agent-e2e-deposit'];
        $d = $this->postJson(route('agent.counter.deposit'), $dep, $depKey)->assertOk();
        $this->assertNotEmpty($d->json('result.receipt_number'));
        $this->postJson(route('agent.counter.deposit'), $dep, $depKey)->assertOk()
            ->assertHeader('X-Idempotent-Replay', '1')->assertJsonPath('result.reference', $d->json('result.reference'));
        $this->assertSame('10000.0000', $this->balance($customer->id));
        $this->assertSame('40000.0000', $this->balance($branch->branch_user_id));

        Passport::actingAs($customer->fresh(), [], 'api');
        $withdraw = $this->postJson('/api/v1/amial/withdraw/request', ['amount' => '2000', 'pin' => '582937'],
            ['Idempotency-Key' => 'agent-e2e-withdraw-request'])->assertOk()->assertJsonPath('code', 'WITHDRAW_PENDING');
        $op = (string) $withdraw->json('meta.op_code');
        $this->assertNotEmpty($op);
        $this->actingAs($staff, 'agent_staff');
        $w = $this->postJson(route('agent.counter.withdrawal.execute'), ['op_code' => $op],
            ['Idempotency-Key' => 'agent-e2e-cashout'])->assertOk();
        $this->assertNotEmpty($w->json('result.receipt_number'));
        $this->postJson(route('agent.counter.withdrawal.execute'), ['op_code' => $op],
            ['Idempotency-Key' => 'agent-e2e-cashout'])->assertOk()->assertHeader('X-Idempotent-Replay', '1');
        $this->assertSame('7980.0000', $this->balance($customer->id));
        $this->assertSame('0.0000', bcadd((string) EMoney::where('user_id', $customer->id)->value('held_balance'), '0', 4));
        $this->assertSame('42012.0000', $this->balance($branch->branch_user_id));
        $this->assertSame('20000.0000', $this->balance($other->branch_user_id));
        $this->assertSame(2, Receipt::where('user_id', $customer->id)->whereIn('receipt_type', ['cash_in', 'cash_out'])->count());
        $this->assertSame('28000.0000', $shift->fresh()->expectedCash());

        $this->postJson(route('agent.counter.shift.close'), ['counted_cash' => '28000'],
            ['Idempotency-Key' => 'agent-e2e-close'])->assertOk();
        $this->assertSame(AgentShift::STATUS_CLOSED, $shift->fresh()->status);
        $this->assertSame('0.0000', (string) $shift->fresh()->variance);
        $this->post(route('agent.logout.post'))->assertRedirect(route('agent.login'));
        $this->post(route('agent.login.submit'), ['username' => $company->phone, 'password' => 'Agent#Test2026'])
            ->assertRedirect(route('agent.dashboard'));
        $this->travelTo(now()->startOfDay()->addHours(22)->addMinutes(30));
        $submit = $this->postJson(route('agent.daily.settlement.submit'), ['date' => now()->toDateString()],
            ['Idempotency-Key' => 'agent-e2e-daily-submit'])->assertOk();
        $row = AgentDailySettlement::where('settlement_ulid', $submit->json('meta.ulid'))->firstOrFail();
        $this->assertSame('8000.0000', bcadd((string) $row->conversion_amount, '0', 4));
        $this->assertSame('30000.0000', $this->balance($company->id));
        $this->actingAs($admin->fresh(), 'user')->postJson(route('admin.amial.hub.agents.daily.accept', ['ulid' => $row->settlement_ulid]),
            ['note' => 'استلام النقد المعدود في الاختبار'])->assertOk();
        $this->assertSame(AgentDailySettlement::STATUS_ACCEPTED, $row->fresh()->status);
        $this->assertSame('38000.0000', $this->balance($company->id));
        foreach ([$company->id, $branch->branch_user_id, $other->branch_user_id, $customer->id] as $id) {
            $this->assertWalletMatchesLedger((int) $id);
        }
        $entries = LedgerJournalEntry::with('lines')->get();
        $this->assertGreaterThan(5, $entries->count());
        foreach ($entries as $entry) {
            $this->assertGreaterThanOrEqual(2, $entry->lines->count());
            $debit = '0.0000'; $credit = '0.0000';
            foreach ($entry->lines as $line) {
                $this->assertContains($line->direction, ['debit', 'credit']);
                if ($line->direction === 'debit') $debit = bcadd($debit, (string) $line->amount, 4);
                else $credit = bcadd($credit, (string) $line->amount, 4);
            }
            $this->assertSame($debit, $credit, "Unbalanced journal {$entry->id}");
        }
    }
}
