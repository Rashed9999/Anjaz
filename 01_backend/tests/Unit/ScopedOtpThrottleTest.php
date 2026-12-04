<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * AMIAL-THROTTLE-SCOPE-001 — مفتاح `throttle:N,M` الرقمي في لارافل هو معرّف المستخدم
 * وحده، فكانت كل طلبات المستخدم المحدودة تتشارك عدّاداً واحداً، وفشل «إرسال رمز
 * التحقق» (٥/د) من أول نقرة بعد فتح الشاشة. المحدِّدات المسمّاة تفصل العدّاد لكل مسار.
 */
class ScopedOtpThrottleTest extends TestCase
{
    public function test_each_sensitive_route_has_its_own_bucket_and_cap(): void
    {
        $caps = [
            'customer-otp-request' => 5,
            'customer-otp-verify' => 10,
            'customer-pin-verify' => 10,
            'customer-pin-change' => 6,
        ];

        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '10.0.0.9']);
        $keys = [];

        foreach ($caps as $name => $cap) {
            $limiter = RateLimiter::limiter($name);
            $this->assertNotNull($limiter, "المحدِّد {$name} غير مسجَّل");

            $limit = $limiter($request);
            $this->assertSame($cap, $limit->maxAttempts, $name);
            $keys[] = $limit->key;
        }

        $this->assertCount(count($caps), array_unique($keys), 'يجب أن يكون لكل مسار عدّاد مستقلّ');
    }
}
