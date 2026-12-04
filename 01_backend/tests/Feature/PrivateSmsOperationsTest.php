<?php

namespace Tests\Feature;

use App\Services\Messaging\Contracts\MessageProvider;
use App\Services\Messaging\ProviderRegistry;
use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use App\Services\Messaging\SmsGatewayMonitor;
use App\Services\Messaging\SmsOtpTemplate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class PrivateSmsOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.smsgate' => [
            'enabled' => true, 'base_url' => 'https://sms.example.test',
            'username' => 'test', 'password' => 'test', 'poll_attempts' => 1,
        ], 'messaging.private_sms.journal_enabled' => false, 'cache.default' => 'array']);
    }

    public function test_ambiguous_private_sms_stops_provider_fallback(): void
    {
        Http::fakeSequence()->push(['id' => 'test-ref', 'state' => 'Pending'], 202)
            ->push(['state' => 'Processed'], 200);
        $fallback = Mockery::mock(MessageProvider::class);
        $fallback->shouldNotReceive('sendOtp');
        $registry = Mockery::mock(ProviderRegistry::class)->makePartial();
        $registry->shouldReceive('enabledFor')->once()->with('sms')
            ->andReturn([app(PrivateSmsGateProvider::class), $fallback]);
        $this->assertSame('unknown', $registry->sendOtp('sms', '777123456', '123456'));
        Http::assertSentCount(2);
    }

    public function test_heartbeat_monitor_does_not_treat_stale_or_unknown_as_healthy(): void
    {
        Cache::forget(SmsGatewayMonitor::CACHE_KEY);
        Http::fakeSequence()
            ->push([['state' => 'Active', 'lastSeen' => now()->subMinutes(20)->toIso8601String()]], 200)
            ->push([['state' => 'Active', 'lastSeen' => now()->subMinute()->toIso8601String(), 'id' => 'secret-device']], 200);
        $monitor = app(SmsGatewayMonitor::class);
        $provider = app(PrivateSmsGateProvider::class);
        $this->assertSame('stale_or_unknown', $monitor->check($provider)['state']);
        $this->assertSame('fresh_reported', $monitor->check($provider)['state']);
        $this->assertStringNotContainsString('secret-device', json_encode($monitor->snapshot()));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_template_rejects_non_code_content(): void
    {
        $template = new SmsOtpTemplate();
        $this->assertSame('رمز التحقق من أميال باي: 123456', $template->render('123456'));
        $this->expectException(\InvalidArgumentException::class);
        $template->render('123456 extra');
    }
}
