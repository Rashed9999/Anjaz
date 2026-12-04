<?php

namespace Tests\Feature;

use App\Services\Messaging\ProviderRegistry;
use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrivateSmsGateProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.smsgate' => [
            'enabled' => true,
            'base_url' => 'https://sms.example.test',
            'username' => 'test-user',
            'password' => 'test-secret',
            'sim_number' => 1,
            'ttl_seconds' => 300,
            'poll_attempts' => 1,
        ]]);
    }

    public function test_disabled_by_default_and_no_public_cloud_fallback(): void
    {
        config(['services.smsgate.enabled' => false]);
        $provider = app(PrivateSmsGateProvider::class);
        $this->assertFalse($provider->isEnabled());
        $this->assertFalse($provider->sendOtp('+967783545525', '735912'));
        Http::assertNothingSent();
    }

    public function test_insecure_base_url_is_rejected(): void
    {
        config(['services.smsgate.base_url' => 'http://127.0.0.1:8080']);
        $this->assertFalse(app(PrivateSmsGateProvider::class)->isEnabled());
    }

    public function test_registry_discovers_private_gateway_without_configuring_paid_providers(): void
    {
        $registry = app(ProviderRegistry::class);
        $registry->forget();
        $this->assertTrue(collect($registry->enabledFor('sms'))
            ->contains(fn ($p) => $p instanceof PrivateSmsGateProvider));
    }

    public function test_foreign_numbers_are_not_sent_through_a_local_yemeni_sim(): void
    {
        Http::fake();
        $this->assertFalse(app(PrivateSmsGateProvider::class)->sendOtp('+966501234567', '735912'));
        Http::assertNothingSent();
    }

    public function test_queued_message_is_not_reported_as_sent(): void
    {
        Http::fakeSequence()
            ->push(['id' => 'test-msg-1', 'state' => 'Pending'], 202)
            ->push(['id' => 'test-msg-1', 'state' => 'Pending'], 200);

        $this->assertFalse(app(PrivateSmsGateProvider::class)->sendOtp('783545525', '735912'));
        Http::assertSent(fn ($request) =>
            $request->method() === 'POST'
            && $request->url() === 'https://sms.example.test/api/3rdparty/v1/messages'
            && $request['phoneNumbers'] === ['+967783545525']
            && $request['simNumber'] === 1
            && $request['textMessage']['text'] === 'رمز التحقق من أميال باي: 735912'
        );
    }

    public function test_sent_status_from_phone_allows_success(): void
    {
        Http::fakeSequence()
            ->push(['id' => 'test-msg-2', 'state' => 'Pending'], 202)
            ->push(['id' => 'test-msg-2', 'state' => 'Sent'], 200);

        $this->assertTrue(app(PrivateSmsGateProvider::class)->sendOtp('+967783545525', '735912'));
        Http::assertSent(fn ($request) =>
            $request->method() === 'GET'
            && $request->url() === 'https://sms.example.test/api/3rdparty/v1/messages/test-msg-2'
        );
    }

    public function test_failed_modem_delivery_is_not_success(): void
    {
        Http::fakeSequence()
            ->push(['id' => 'test-msg-3', 'state' => 'Pending'], 202)
            ->push(['id' => 'test-msg-3', 'state' => 'Failed'], 200);

        $this->assertFalse(app(PrivateSmsGateProvider::class)->sendOtp('+967783545525', '735912'));
    }

    public function test_rejection_or_missing_id_is_not_success(): void
    {
        Http::fake(['*' => Http::response(['message' => 'down'], 503)]);
        $this->assertFalse(app(PrivateSmsGateProvider::class)->sendOtp('+967783545525', '735912'));

        Http::fake(['*' => Http::response(['state' => 'Pending'], 202)]);
        $this->assertFalse(app(PrivateSmsGateProvider::class)->sendOtp('+967783545525', '735912'));
    }

    public function test_unconfirmed_send_retains_reference_for_read_only_reconciliation(): void
    {
        Http::fakeSequence()
            ->push(['id' => 'tracked-1', 'state' => 'Pending'], 202)
            ->push(['state' => 'Processed'], 200)
            ->push(['state' => 'Delivered', 'recipients' => [['phoneNumber' => 'private']]], 200);
        $provider = app(PrivateSmsGateProvider::class);
        $this->assertSame(['state' => 'unknown', 'message_id' => 'tracked-1'],
            $provider->sendTrackedOtp('777123456', '735912'));
        $this->assertSame('delivered', $provider->trackedMessageState('tracked-1'));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_transport_error_is_not_definite_rejection(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->assertSame(['state' => 'unknown', 'message_id' => null],
            app(PrivateSmsGateProvider::class)->sendTrackedOtp('777123456', '735912'));
    }

    public function test_device_probe_is_sanitized_and_never_sends(): void
    {
        Http::fake(['*' => Http::response([
            ['state' => 'Active', 'id' => 'private-device', 'lastSeen' => '2026-12-04T00:00:00Z'],
            ['state' => 'Inactive', 'id' => 'private-other'],
        ], 200)]);
        $result = app(PrivateSmsGateProvider::class)->probeDevices();
        $this->assertSame(['state' => 'active_reported', 'http_status' => 200, 'devices' => 2, 'active' => 1], $result);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://sms.example.test/api/3rdparty/v1/devices');
        Http::assertSentCount(1);
    }

    public function test_unsafe_provider_reference_is_not_queried(): void
    {
        Http::fake();
        $this->assertSame('unknown', app(PrivateSmsGateProvider::class)->trackedMessageState('../devices'));
        Http::assertNothingSent();
    }

}
