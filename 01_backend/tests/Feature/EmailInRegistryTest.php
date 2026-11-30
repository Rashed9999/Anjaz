<?php

namespace Tests\Feature;

use App\Services\Messaging\ProviderRegistry;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** AMIAL-MSG-EMAIL-001 — البريد يُرسَل عبر السجلّ لا بمسارٍ مستقل. */
class EmailInRegistryTest extends TestCase
{
    public function test_email_is_a_registered_channel_and_dispatches_through_it(): void
    {
        config(['amial_otp.resend.api_key' => 'test-key']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'msg'], 200)]);

        $registry = app(ProviderRegistry::class);

        $this->assertTrue($registry->hasEnabled('email'), 'قناة البريد غير مسجّلة في السجلّ');
        $this->assertSame('success', $registry->sendOtp('email', 'customer@example.test', '123456'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.resend.com'));
    }

    public function test_email_channel_reports_absence_when_no_key_is_configured(): void
    {
        config(['amial_otp.resend.api_key' => '']);

        $this->assertFalse(app(ProviderRegistry::class)->hasEnabled('email'));
    }
}
