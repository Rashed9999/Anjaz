<?php

namespace App\Services;

use App\Models\User;
use App\Services\Otp\EmailOtpService;
use Illuminate\Support\Facades\DB;

final class PinRecoveryIdentity
{
    public static function matches(User $user, string $presented): bool
    {
        $digits = EncryptionService::foldDigits(trim($presented));
        $registered = EncryptionService::foldDigits(trim((string) $user->identification_number));

        return (int) $user->is_kyc_verified === 1
            && ! $user->is_temp_blocked
            && preg_match('/^[0-9]{5,32}\z/', $digits) === 1
            && hash_equals($registered, $digits);
    }

    /** Called inside the account protection transaction, under the user lock. */
    public static function cancelOutstanding(User $user): void
    {
        DB::table('otp_challenges')->where('user_id', $user->id)
            ->where('purpose', EmailOtpService::PURPOSE_PIN_RECOVERY)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now(), 'updated_at' => now()]);
    }
}
