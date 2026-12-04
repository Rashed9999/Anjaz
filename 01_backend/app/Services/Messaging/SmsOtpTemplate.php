<?php

namespace App\Services\Messaging;

final class SmsOtpTemplate
{
    public const VERSION = 'otp-ar-v1';

    public function render(string $otp): string
    {
        if (! preg_match('/^[0-9]{6}$/D', $otp)) {
            throw new \InvalidArgumentException('INVALID_OTP_FORMAT');
        }
        return 'رمز التحقق من أميال باي: '.$otp;
    }
}
