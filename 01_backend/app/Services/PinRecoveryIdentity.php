<?php

namespace App\Services;

use App\Models\User;

final class PinRecoveryIdentity
{
    public static function matches(User $user, string $presented): bool
    {
        $digits = EncryptionService::foldDigits(trim($presented));
        $registered = EncryptionService::foldDigits(trim((string) $user->identification_number));

        return (bool) $user->is_kyc_verified
            && preg_match('/^[0-9]{5,32}\z/', $digits) === 1
            && hash_equals($registered, $digits);
    }
}
