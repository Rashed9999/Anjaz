<?php

namespace App\Observers;

use App\Models\User;
use App\Services\EmailIdentityService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * AMIAL-EMAIL-IDENTITY-001
 *
 * Global guard: every User save path (customer, merchant, agent, admin, staff)
 * passes here, so legacy profile controllers cannot silently replace the email
 * recovery credential. Every real phone-backed account must have exactly one
 * unique email; changing an existing address requires the OTP-authorized flow.
 *
 * Signed Muwathaq customer provisioning may create an inactive, pending account
 * with no email under a short-lived, object-scoped identity authorization.
 * Merchant POS/staff subaccounts are another explicit exception at creation:
 * their `9009...` value is an internal synthetic identifier, not a customer's
 * phone number and is never exposed as a recovery identity. They can later bind
 * a real verified email only through the authenticated OTP email-change flow.
 */
class UserEmailIdentityObserver
{
    public function __construct(private readonly EmailIdentityService $identities) {}

    public function creating(User $user): void
    {
        $email = $this->currentRawEmail($user);
        $attributes = $user->getAttributes();
        $phone = trim((string) ($attributes['phone'] ?? ''));

        if ($email === '') {
            $pendingMuwathaqCustomer = $this->identities->isMutationAuthorized($user)
                && (int) ($attributes['type'] ?? -1) === CUSTOMER_TYPE
                && preg_match('/^9677[0-9]{8}$/D', \App\Support\Phone::canonical($phone)) === 1
                && array_key_exists('is_active', $attributes) && ! (bool) $attributes['is_active']
                && (bool) ($attributes['requires_pin_setup'] ?? false)
                && ! (bool) ($attributes['is_email_verified'] ?? false)
                && empty($attributes['email_verified_at']);
            if ($phone !== '' && ! $this->isSyntheticMerchantStaff($user, $phone) && ! $pendingMuwathaqCustomer) {
                throw ValidationException::withMessages([
                    'email' => ['البريد الإلكتروني مطلوب لكل حساب مرتبط برقم هاتف حقيقي.'],
                ]);
            }

            if (Schema::hasColumn('users', 'email_canonical')) {
                $user->email_canonical = null;
            }
            return;
        }

        $this->assertValid($email);
        $this->identities->assertAvailable($email);

        if (Schema::hasColumn('users', 'email_canonical')) {
            $user->email_canonical = $this->identities->normalize($email);
        }
    }

    public function updating(User $user): void
    {
        $current = $this->currentRawEmail($user);
        $original = $this->identities->normalize((string) ($user->getRawOriginal('email') ?? ''));
        $normalized = $this->identities->normalize($current);
        $meaningfulChange = $normalized !== $original;

        if (! $this->identities->isMutationAuthorized($user)
            && (($user->isDirty('is_email_verified') && (bool) $user->is_email_verified)
                || ($user->isDirty('email_verified_at') && $user->email_verified_at !== null)
                || $user->isDirty('email_canonical'))) {
            throw ValidationException::withMessages([
                'email' => ['توثيق هوية البريد يتطلب إكمال رمز التحقق.'],
            ]);
        }

        if ($meaningfulChange && ! $this->identities->isMutationAuthorized($user)) {
            throw ValidationException::withMessages([
                'email' => [
                    'لا يمكن تغيير البريد الإلكتروني مباشرة. اطلب رمز تحقق للبريد الجديد ثم أكّد التغيير.',
                ],
            ]);
        }

        if ($current === '') {
            if ($meaningfulChange && Schema::hasColumn('users', 'email_canonical')) {
                $user->email_canonical = null;
            }
            return;
        }

        // Invalid legacy text must not lock unrelated profile/security saves.
        // It remains untrusted until repaired through the OTP identity flow.
        if (! $meaningfulChange && ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            $user->email_canonical = null;
            $user->is_email_verified = 0;
            $user->email_verified_at = null;
            return;
        }
        $this->assertValid($current);

        if ($meaningfulChange) {
            $this->identities->assertAvailable($current, (int) $user->id);
            if (Schema::hasColumn('users', 'email_canonical')) {
                $user->email_canonical = $normalized;
            }
            return;
        }

        // Gradually backfill a legacy unique account on any unrelated update.
        // If a historical duplicate exists, leave canonical NULL and revoke the
        // recovery trust flag rather than blocking all other account edits.
        if (Schema::hasColumn('users', 'email_canonical')
            && empty($user->getRawOriginal('email_canonical'))
        ) {
            if ($this->identities->isAvailable($current, (int) $user->id)) {
                $user->email_canonical = $normalized;
            } elseif (Schema::hasColumn('users', 'is_email_verified')) {
                $user->is_email_verified = 0;
            }
        }
    }

    private function currentRawEmail(User $user): string
    {
        $attributes = $user->getAttributes();
        return trim((string) ($attributes['email'] ?? ''));
    }

    private function isSyntheticMerchantStaff(User $user, string $phone): bool
    {
        $attributes = $user->getAttributes();
        $role = (string) ($attributes['role'] ?? '');
        $type = (int) ($attributes['type'] ?? -1);

        return str_starts_with($phone, '9009')
            && ($role === 'pos' || $type === 4);
    }

    private function assertValid(string $email): void
    {
        $normalized = $this->identities->normalize($email);
        if (mb_strlen($normalized) > 255 || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => ['صيغة البريد الإلكتروني غير صحيحة.'],
            ]);
        }
    }
}
