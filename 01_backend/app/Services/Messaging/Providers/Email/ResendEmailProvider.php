<?php

namespace App\Services\Messaging\Providers\Email;

use App\Services\Messaging\AbstractProvider;
use App\Services\Messaging\Contracts\SupportsFreeText;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AMIAL-MSG-EMAIL-001 — **البريد يدخل السجلّ، لا يبقى مساراً موازياً.**
 *
 * كان الإرسال بالبريد يعيش داخل `EmailOtpService` مباشرةً، فيُضاف مزوّدُ
 * بريدٍ جديد بلسانٍ رابع. الآن هو مزوّدٌ في `Providers/Email` يُكتشف بالمسح
 * كغيره، ويستفيد من الترتيب والفشل المتسلسل نفسه.
 */
final class ResendEmailProvider extends AbstractProvider implements SupportsFreeText
{
    public function key(): string { return 'resend'; }

    public function channel(): string { return 'email'; }

    public function priority(): int { return 5; }

    public function isEnabled(): bool
    {
        return trim((string) config('amial_otp.resend.api_key', '')) !== '';
    }

    public function sendOtp(string $to, string $otp): bool
    {
        return $this->deliver($to, 'رمز التحقق — أميال باي', 'رمز التحقق: ' . $otp);
    }

    public function sendText(string $to, string $message): bool
    {
        return $this->deliver($to, 'إشعار — أميال باي', $message);
    }

    private function deliver(string $to, string $subject, string $message): bool
    {
        $key = trim((string) config('amial_otp.resend.api_key', ''));
        if ($key === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            $response = Http::withToken($key)->acceptJson()->timeout(12)
                ->post((string) config('amial_otp.resend.api_url', 'https://api.resend.com/emails'), [
                    'from' => (string) config('amial_otp.resend.from_name', 'Amial Pay')
                        . ' <' . (string) config('amial_otp.resend.from_address', 'verify@amialpay.com') . '>',
                    'to' => [$to],
                    'subject' => $subject,
                    'text' => $message,
                ]);

            if (! $response->successful()) {
                Log::warning('messaging.email.resend_http', ['status' => $response->status()]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            // لا تُسجَّل تفاصيل قد تحمل الرمز أو المفتاح.
            Log::warning('messaging.email.transport_error', ['type' => class_basename($e)]);

            return false;
        }
    }
}
