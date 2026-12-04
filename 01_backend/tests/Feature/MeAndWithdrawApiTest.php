<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\Notification;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use App\Models\AmialNotification;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * AMIAL-MERGED — اختبارات تكامل API:
 *   - شاشة "رقم حسابي" (Me).
 *   - السحب من العميل (مع إشعار تلقائي).
 */
class MeAndWithdrawApiTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = User::factory()->create([
            'type' => 2,
            'phone' => '+967700111222',
            'account_number' => '12345678',
            'zone_code' => 'SOUTH',
        ]);
        EMoney::create([
            'user_id' => $this->customer->id,
            'current_balance' => '100000.0000',
            'held_balance' => '0.0000',
            'pending_balance' => '0.0000',
            'charge_earned' => '0.0000',
            'zone_code' => 'SOUTH',
        ]);
    }

    /** @test */
    public function me_endpoint_returns_user_info_and_balance(): void
    {
        Passport::actingAs($this->customer);

        $r = $this->getJson('/api/v1/amial/me');

        $r->assertOk()
          ->assertJsonPath('success', true)
          ->assertJsonPath('meta.account_number', '12345678')
          ->assertJsonPath('meta.phone', '+967700111222')
          ->assertJsonPath('meta.zone_code', 'SOUTH')
          ->assertJsonPath('meta.roles.is_customer', true);
    }

    /** التطبيق يقرأ حالة إعادة التحقق بدلاً من إبقاء العميل بلا تفسير. */
    public function me_endpoint_exposes_a_required_kyc_update_to_the_customer(): void
    {
        $this->customer->forceFill(['kyc_update_required' => 1])->save();
        Passport::actingAs($this->customer);

        $this->getJson('/api/v1/amial/me')
            ->assertOk()
            ->assertJsonPath('meta.verification.update_required', true)
            ->assertJsonPath('meta.verification.status', 'pending');
    }

    /** @test */
    public function account_number_endpoint_returns_only_account_number(): void
    {
        Passport::actingAs($this->customer);

        $r = $this->getJson('/api/v1/amial/me/account-number');
        $r->assertOk()->assertJsonPath('meta.account_number', '12345678');
    }

    /** @test */
    public function withdraw_request_creates_pending_and_dispatches_notification(): void
    {
        Passport::actingAs($this->customer);

        $r = $this->postJson('/api/v1/amial/withdraw/request', ['amount' => '5000'], ['Idempotency-Key' => (string) Str::ulid()]);

        $r->assertOk()->assertJsonPath('success', true);
        $opCode = $r->json('meta.op_code');
        $this->assertNotEmpty($opCode);

        // الطلب موجود
        $this->assertDatabaseHas('withdrawal_requests', [
            'customer_user_id' => $this->customer->id,
            'op_code' => $opCode,
            'status' => 'pending',
        ]);

        // الإشعار أُنشئ تلقائياً
        $n = AmialNotification::where('user_id', $this->customer->id)
            ->where('type', 'withdraw_pending')
            ->first();
        $this->assertNotNull($n, 'إشعار طلب السحب يجب أن يُنشأ');
        $this->assertSame($opCode, $n->data['op_code']);
    }

    /** @test */
    public function withdraw_mine_lists_pending_requests(): void
    {
        Passport::actingAs($this->customer);

        $this->postJson('/api/v1/amial/withdraw/request', ['amount' => '3000'], ['Idempotency-Key' => (string) Str::ulid()]);

        $r = $this->getJson('/api/v1/amial/withdraw/mine');
        $r->assertOk();
        $this->assertCount(1, $r->json('meta.requests'));
    }

    public function test_another_customer_cannot_cancel_a_withdrawal(): void
    {
        Passport::actingAs($this->customer);
        $id = $this->postJson('/api/v1/amial/withdraw/request', ['amount' => '2000'],
            ['Idempotency-Key' => (string) Str::ulid()])->assertOk()->json('meta.request_id');
        Passport::actingAs(User::factory()->create(['type' => 2, 'zone_code' => 'SOUTH']));
        $this->postJson("/api/v1/amial/withdraw/{$id}/cancel")->assertNotFound();
        $this->assertDatabaseHas('withdrawal_requests', ['id' => $id, 'status' => 'pending']);
    }

    public function test_retry_cannot_reserve_twice_and_a_new_intent_cannot_spend_the_hold(): void
    {
        Passport::actingAs($this->customer);
        $url = '/api/v1/amial/withdraw/request';
        EMoney::where('user_id', $this->customer->id)->update(['current_balance' => '3000.0000']);
        $data = ['amount' => '2000'];
        $this->postJson($url, $data)->assertStatus(400);
        $key = ['Idempotency-Key' => (string) Str::ulid()];
        $first = $this->postJson($url, $data, $key)->assertOk()->json('meta.request_id');
        $this->postJson($url, $data, $key)->assertOk()->assertJsonPath('meta.request_id', $first);
        $this->postJson($url, $data, ['Idempotency-Key' => (string) Str::ulid()])->assertStatus(402);
        $this->assertDatabaseCount('withdrawal_requests', 1);
    }

    /** @test */
    public function withdraw_cancel_releases_hold(): void
    {
        Passport::actingAs($this->customer);

        $r1 = $this->postJson('/api/v1/amial/withdraw/request', ['amount' => '2000'], ['Idempotency-Key' => (string) Str::ulid()]);
        $reqId = $r1->json('meta.request_id');

        $r2 = $this->postJson("/api/v1/amial/withdraw/{$reqId}/cancel");
        $r2->assertOk()->assertJsonPath('meta.status', 'cancelled');

        // الحجز فُكّ
        $this->customer->refresh();
        $balance = EMoney::where('user_id', $this->customer->id)->first();
        $this->assertSame('0.0000', (string)$balance->held_balance);
    }
}
