<?php

namespace App\Services\Otp;

use App\Models\User;
use App\Services\Messaging\ProviderRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * AMIAL-EMAIL-OTP-001 + AMIAL-EMAIL-IDENTITY-001
 *
 * One secure implementation for registration, password reset, PIN recovery and
 * verified email replacement. OTP values are never stored in plaintext and are
 * never returned to operators.
 */
class EmailOtpService
{
    public const PURPOSE_REGISTRATION = 'registration';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';
    public const PURPOSE_PIN_RECOVERY = 'pin_recovery';
    public const PURPOSE_EMAIL_CHANGE = 'email_change';
    /** رمز تفعيل قصير الصلاحية لحساب اعتمده موثق؛ يمكن طلب رمز جديد. */
    public const PURPOSE_ACCOUNT_ACTIVATION = 'account_activation';

    public const PURPOSES = [
        self::PURPOSE_REGISTRATION,
        self::PURPOSE_PASSWORD_RESET,
        self::PURPOSE_PIN_RECOVERY,
        self::PURPOSE_EMAIL_CHANGE,
        self::PURPOSE_ACCOUNT_ACTIVATION,
    ];

    /**
     * قنواتُ إيصال الرمز لغرضٍ ما بالترتيب، من الإعداد `amial_otp.<الغرض>_channel` (قيمةٌ أو قائمةٌ بفواصل).
     * القيم: `sms` · `whatsapp` · `email`. الافتراضي لتفعيل الحساب `sms,email`: الهاتف أولاً ثم البريد احتياطاً.
     * الأولوية قابلة للضبط عبر `ACCOUNT_ACTIVATION_CHANNEL=sms,email`، ولا تُرسل SMS حتى يوجد مزود مفعّل.
     * غرضا «تسجيل بريد» و«تغيير بريد» يثبتان ملكية **البريد نفسه** فيبقيان على البريد دائماً، إلى حين بناء مسار هاتف منفصل.
     *
     * @return list<string> فارغة = الغرض معطَّل
     */
    public function channelsFor(string $purpose): array
    {
        // Recovery of a lost phone must never send its proof to that phone.
        if (in_array($purpose, [self::PURPOSE_REGISTRATION, self::PURPOSE_EMAIL_CHANGE, self::PURPOSE_PASSWORD_RESET, self::PURPOSE_PIN_RECOVERY], true)) {
            $configured = (string) config('amial_otp.'.$purpose.'_channel', 'email');

            return in_array('email', array_map('trim', explode(',', $configured)), true) ? ['email'] : [];
        }
        $raw = (string) config('amial_otp.'.$purpose.'_channel', 'email');
        $out = [];
        foreach (array_map('trim', explode(',', strtolower($raw))) as $c) {
            if (in_array($c, ['sms', 'whatsapp', 'email'], true) && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /** صلاحيةُ الرمز بالدقائق حسب الغرض. */
    public function ttlMinutesFor(string $purpose): int
    {
        // **صلاحيةُ الرمزِ لا صلاحيةُ الدعوة.**
        //
        // الرمزُ المكوّن من ستة أرقام يبقى ٣٠٠ ثانية لكل غرض — بما فيه
        // التفعيل. أمّا «دعوة التفعيل» (الحساب المعتمد الذي لم يُفعَّل)
        // فلها نافذتها المستقلّة ٧٢ ساعة في `users.activation_invitation_expires_at`،
        // ويُطلب رمزٌ جديد داخل النافذة بلا إعادة تسجيلٍ ولا إعادة اعتماد.
        // خلطُ الاثنين سابقاً جعل رمزاً واحداً يحمل صلاحية ٧٢ ساعة، وهو
        // ما نُصححه هنا: الرمز قصير، والدعوة طويلة.
        return intdiv(OtpIssuanceBudget::TTL_SECONDS, 60);
    }

    /** «5 دقائق» · «3 أيام» · «6 ساعات» — للبريد. */
    public static function ttlLabel(int $minutes): string
    {
        if ($minutes >= 1440 && $minutes % 1440 === 0) {
            $d = intdiv($minutes, 1440);

            return $d === 1 ? 'يوم واحد' : ($d === 2 ? 'يومين' : $d.' أيام');
        }
        if ($minutes >= 120) {
            return intdiv($minutes, 60).' ساعات';
        }

        return $minutes.' دقائق';
    }

    public function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * @return array{challenge_id:string,masked_email:string,expires_in_seconds:int,resend_after_seconds:int,delivery_status:string}
     */
    public function issue(
        string $email,
        string $purpose,
        ?int $userId = null,
        string $requestedByType = 'user',
        ?int $requestedById = null,
        array $meta = [],
        bool $afterCommit = false,
        ?string $phone = null,
        bool $emailOnlyForActivation = false,
    ): array {
        $email = $this->normalizeEmail($email);
        $this->assertPurpose($purpose);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('INVALID_EMAIL');
        }

        $release = null;

        try {
            [$challengeId, $otp, $ttl, $resend] = DB::transaction(function () use (
                $email, $purpose, $userId, $requestedByType, $requestedById, $meta, &$release
            ): array {
                $now = now();
                $release = app(OtpIssuanceBudget::class)->check($email, $purpose, $userId);

            // A new code invalidates all older active codes for the same purpose.
            $superseded = DB::table('otp_challenges')
                ->where('identifier', $email)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => $now,
                    'delivery_status' => DB::raw("CASE WHEN delivery_status = 'failed' THEN delivery_status ELSE 'superseded' END"),
                    'updated_at' => $now,
                ]);

            if ($superseded > 0) {
                app(\App\Services\AuditService::class)->record([
                    'actor_type' => 'system',
                    'subject_type' => 'otp_identifier',
                    'subject_id' => hash('sha256', $email),
                    'action' => 'OTP_SUPERSEDED',
                    'decision_code' => strtoupper($purpose),
                    'severity' => 'info',
                    'context' => ['superseded' => $superseded, 'purpose' => $purpose],
                ]);
            }

            $otp = (string) random_int(100000, 999999);
            $challengeId = (string) Str::ulid();
            $ttl = $this->ttlMinutesFor($purpose);
            $resend = OtpIssuanceBudget::RESEND_SECONDS;
            $maxAttempts = OtpIssuanceBudget::MAX_ATTEMPTS;

            DB::table('otp_challenges')->insert([
                'challenge_id' => $challengeId,
                'user_id' => $userId,
                'identifier' => $email,
                'channel' => 'email',
                'purpose' => $purpose,
                'token_hash' => Hash::make($otp),
                'expires_at' => $now->copy()->addMinutes($ttl),
                'resend_available_at' => $now->copy()->addSeconds($resend),
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'delivery_status' => 'pending',
                'requested_by_type' => $requestedByType,
                'requested_by_id' => $requestedById,
                'meta' => empty($meta) ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            app(\App\Services\AuditService::class)->recordCritical([
                'actor_type' => $requestedByType === 'system' ? 'system' : 'user',
                'actor_user_id' => $requestedById,
                'subject_type' => $userId === null ? 'otp_identifier' : 'user',
                'subject_id' => $userId === null ? hash('sha256', $email) : (string) $userId,
                'action' => 'OTP_ISSUED',
                'decision_code' => strtoupper($purpose),
                'severity' => 'info',
                'context' => ['challenge_id' => $challengeId, 'purpose' => $purpose, 'ttl_minutes' => $ttl],
            ]);

            return [$challengeId, $otp, $ttl, $resend];
            });
        } finally {
            // يُحرَّر بعد الالتزام أو التراجع — لا قبله ولا أبداً.
            if ($release !== null) {
                $release();
            }
        }

        $deferred = $afterCommit && DB::transactionLevel() > 0;
        if ($deferred) {
            // Support approval must commit before an external email can escape.
            // Rollback discards this callback. Delivery failures remain visible
            // on the challenge; they must not undo an already committed approval.
            DB::afterCommit(function () use ($email, $otp, $purpose, $challengeId, $phone, $emailOnlyForActivation): void {
                try {
                    $this->deliver($email, $otp, $purpose, $challengeId, $phone, $emailOnlyForActivation);
                } catch (RuntimeException) {
                    // deliver() persisted a sanitized failure on this challenge.
                }
            });
        } else {
            $this->deliver($email, $otp, $purpose, $challengeId, $phone, $emailOnlyForActivation);
        }

        return [
            'challenge_id' => $challengeId,
            'masked_email' => $this->maskEmail($email),
            'expires_in_seconds' => $ttl * 60,
            'resend_after_seconds' => $resend,
            'delivery_status' => $deferred ? 'pending' : ((string) DB::table('otp_challenges')
                ->where('challenge_id', $challengeId)->value('delivery_status') === 'unknown' ? 'unconfirmed' : 'sent'),
        ];
    }

    /**
     * يوصل الرمز عبر قنوات الغرض بالترتيب (`channelsFor`) حتى تنجح إحداها: الهاتف (SMS/واتساب عبر `ProviderRegistry`) ثم البريد احتياطاً.
     * قناةٌ بلا مزوّدٍ مفعَّل أو بلا رقمٍ تُتخطّى لا تُفشل الإرسال. تُسجَّل القناة التي نجحت في `otp_challenges.channel`.
     */
    private function deliver(string $email, string $otp, string $purpose, string $challengeId, ?string $phone = null, bool $emailOnlyForActivation = false): void
    {
        $lastError = null;
        $lastThrowable = null;
        // A user explicitly choosing email recovery/activation must not receive
        // another SMS that could be delivered late to a lost/old phone.
        $channels = $emailOnlyForActivation && $purpose === self::PURPOSE_ACCOUNT_ACTIVATION
            ? ['email']
            : ($this->channelsFor($purpose) ?: ['email']);
        foreach ($channels as $channel) {
            try {
                if ($channel === 'email') {
                    $providerId = $this->sendViaResend($email, $otp, $purpose, $challengeId);
                } else {
                    if (trim((string) $phone) === '') {
                        $lastError = 'NO_PHONE';
                        continue;
                    }
                    // A gateway may return "unknown" even after queueing an SMS.
                    // Record the attempt BEFORE sending. If the same code later
                    // goes to email, it cannot establish email ownership by itself.
                    if ($purpose === self::PURPOSE_ACCOUNT_ACTIVATION
                        && app(ProviderRegistry::class)->hasEnabled($channel)) {
                        $row = DB::table('otp_challenges')->where('challenge_id', $challengeId)->first(['meta']);
                        $meta = json_decode((string) ($row->meta ?? '{}'), true) ?: [];
                        $meta['activation_phone_attempted'] = true;
                        DB::table('otp_challenges')->where('challenge_id', $challengeId)
                            ->update(['meta' => json_encode($meta, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    }
                    $result = app(ProviderRegistry::class)->sendOtp($channel, trim((string) $phone), $otp);
                    if ($result === 'unknown') {
                        DB::table('otp_challenges')->where('challenge_id', $challengeId)
                            ->where('delivery_status', 'pending')->whereNull('consumed_at')
                            ->update(['channel' => $channel, 'delivery_status' => 'unknown',
                                'last_error' => 'SMS_STATUS_UNCONFIRMED', 'updated_at' => now()]);
                        // The challenge may arrive later; no automatic duplicate
                        // through another provider/channel.
                        return;
                    }
                    if ($result !== 'success') {
                        $lastError = strtoupper($channel).'_'.strtoupper($result);
                        continue;
                    }
                    $providerId = null;
                }
            } catch (\Throwable $e) {
                $lastThrowable = $e;
                // Provider/transport errors can echo request data. Store only a
                // bounded diagnostic code, never an email body, key or OTP.
                $lastError = preg_match('/^RESEND_[A-Z0-9_]+$/', $e->getMessage()) ? $e->getMessage() : 'RESEND_TRANSPORT_ERROR';
                continue;
            }
            DB::table('otp_challenges')->where('challenge_id', $challengeId)->update([
                'channel' => $channel,
                'delivery_status' => DB::raw("CASE WHEN delivery_status = 'pending' THEN 'sent' ELSE delivery_status END"),
                'provider_message_id' => $providerId,
                'last_error' => null,
                'updated_at' => now(),
            ]);

            app(\App\Services\AuditService::class)->record([
                'actor_type' => 'system',
                'subject_type' => 'otp_identifier',
                'subject_id' => hash('sha256', $email),
                'action' => 'OTP_DISPATCHED',
                'decision_code' => strtoupper($channel),
                'severity' => 'info',
                'context' => ['challenge_id' => $challengeId, 'purpose' => $purpose, 'channel' => $channel],
            ]);

            return;
        }
        DB::table('otp_challenges')->where('challenge_id', $challengeId)->update([
            'delivery_status' => DB::raw("CASE WHEN delivery_status = 'pending' THEN 'failed' ELSE delivery_status END"),
            'last_error' => $lastError ?? 'NO_CHANNEL_AVAILABLE',
            'updated_at' => now(),
        ]);
        throw new RuntimeException('OTP_DELIVERY_FAILED', previous: $lastThrowable);
    }

    /**
     * Verifies the OTP once and returns a second, one-time verification token.
     * The verification token is what authorizes the sensitive action; the OTP
     * itself cannot be replayed for password/PIN/email changes.
     */
    public function verify(string $challengeId, string $email, string $purpose, string $otp): string
    {
        $email = $this->normalizeEmail($email);
        $this->assertPurpose($purpose);

        $result = DB::transaction(fn () => $this->verifyWithinTransaction($challengeId, $email, $purpose, $otp));
        if ($result instanceof RuntimeException) {
            throw $result;
        }
        return $result;
    }

    /** Verify and apply an authenticated action in one commit, preserving bad attempts. */
    public function verifyAndConsume(
        string $challengeId,
        string $email,
        string $purpose,
        string $otp,
        \Closure $action,
    ): mixed {
        $email = $this->normalizeEmail($email);
        $this->assertPurpose($purpose);
        $result = DB::transaction(function () use ($challengeId, $email, $purpose, $otp, $action) {
            $token = $this->verifyWithinTransaction($challengeId, $email, $purpose, $otp);
            if ($token instanceof RuntimeException) {
                return $token; // Commit counters before reporting rejection.
            }
            return $action($this->consumeVerification($challengeId, $email, $purpose, $token));
        });
        if ($result instanceof RuntimeException) {
            throw $result;
        }
        return $result;
    }

    /** Caller owns the transaction; rejection is data so counter writes commit. */
    private function verifyWithinTransaction(string $challengeId, string $email, string $purpose, string $otp): string|RuntimeException
    {
        $row = DB::table('otp_challenges')
            ->where('challenge_id', $challengeId)
            ->where('identifier', $email)
            ->where('purpose', $purpose)
            ->lockForUpdate()
            ->first();

        if (!$row) {
            return new RuntimeException('OTP_NOT_FOUND');
        }
        if ((int) $row->attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts)) {
            return new RuntimeException('OTP_LOCKED');
        }
        if ($row->consumed_at) {
            return new RuntimeException('OTP_ALREADY_USED');
        }
        if ($row->verified_at) {
            return new RuntimeException('OTP_ALREADY_USED');
        }
        // الرمز قصير دائماً؛ النافذة الطويلة للدعوة لا للرمز.
        if (Carbon::parse($row->expires_at)->lessThanOrEqualTo(now())
            || Carbon::parse($row->created_at)->addSeconds(OtpIssuanceBudget::TTL_SECONDS)->lessThanOrEqualTo(now())) {
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'consumed_at' => now(),
                'delivery_status' => 'expired',
                'updated_at' => now(),
            ]);
            return new RuntimeException('OTP_EXPIRED');
        }

        if (!Hash::check($otp, $row->token_hash)) {
            $attempts = (int) $row->attempts + 1;
            $locked = $attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts);
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'attempts' => $attempts,
                'consumed_at' => $locked ? now() : null,
                'delivery_status' => $locked ? 'locked' : $row->delivery_status,
                'updated_at' => now(),
            ]);
            if ($locked) {
                app(\App\Services\AuditService::class)->recordCritical([
                    'actor_type' => 'anonymous',
                    'subject_type' => 'otp_identifier',
                    'subject_id' => hash('sha256', $email),
                    'action' => 'OTP_ATTEMPTS_EXHAUSTED',
                    'decision_code' => strtoupper($purpose),
                    'severity' => 'warning',
                    'context' => ['challenge_id' => $challengeId, 'attempts' => $attempts],
                ]);
            }

            return new RuntimeException($locked ? 'OTP_LOCKED' : 'OTP_INVALID');
        }

        $verificationToken = bin2hex(random_bytes(32));
        $verificationTtl = max(2, (int) config('amial_otp.verification_ttl_minutes', 10));

        DB::table('otp_challenges')->where('id', $row->id)->update([
            'verified_at' => now(),
            'verification_token_hash' => Hash::make($verificationToken),
            'verification_expires_at' => now()->addMinutes($verificationTtl),
            'updated_at' => now(),
        ]);

        return $verificationToken;
    }

    /**
     * Consumes a previously verified challenge and returns its database row.
     */
    public function consumeVerification(
        string $challengeId,
        string $email,
        string $purpose,
        string $verificationToken,
    ): object {
        $email = $this->normalizeEmail($email);
        $this->assertPurpose($purpose);

        return DB::transaction(function () use ($challengeId, $email, $purpose, $verificationToken) {
            $row = DB::table('otp_challenges')
                ->where('challenge_id', $challengeId)
                ->where('identifier', $email)
                ->where('purpose', $purpose)
                ->lockForUpdate()
                ->first();

            if (!$row || !$row->verified_at || !$row->verification_token_hash) {
                throw new RuntimeException('OTP_NOT_VERIFIED');
            }
            if ($row->consumed_at) {
                throw new RuntimeException('OTP_ALREADY_USED');
            }
            if (!$row->verification_expires_at || Carbon::parse($row->verification_expires_at)->lessThanOrEqualTo(now())) {
                throw new RuntimeException('VERIFICATION_EXPIRED');
            }
            if (!Hash::check($verificationToken, $row->verification_token_hash)) {
                throw new RuntimeException('VERIFICATION_INVALID');
            }

            DB::table('otp_challenges')->where('id', $row->id)->update([
                'consumed_at' => now(),
                'updated_at' => now(),
            ]);

            // حدثٌ حرج: فشلُ تسجيله يُرجع الاستهلاك كلَّه، فلا رمز يُستهلك بلا أثر.
            app(\App\Services\AuditService::class)->recordCritical([
                'actor_type' => 'user',
                'subject_type' => 'otp_identifier',
                'subject_id' => hash('sha256', $email),
                'action' => 'OTP_CONSUMED',
                'decision_code' => strtoupper($purpose),
                'severity' => 'info',
                'context' => ['challenge_id' => $challengeId, 'purpose' => $purpose],
            ]);

            return $row;
        });
    }

    public function status(string $challengeId): ?array
    {
        $row = DB::table('otp_challenges')->where('challenge_id', $challengeId)->first();
        if (!$row) {
            return null;
        }

        return [
            'challenge_id' => $row->challenge_id,
            'purpose' => $row->purpose,
            'masked_email' => $this->maskEmail($row->identifier),
            'delivery_status' => $row->delivery_status,
            'attempts' => (int) $row->attempts,
            'max_attempts' => (int) $row->max_attempts,
            'expires_at' => (string) $row->expires_at,
            'verified_at' => $row->verified_at ? (string) $row->verified_at : null,
            'consumed_at' => $row->consumed_at ? (string) $row->consumed_at : null,
            'provider_message_id' => $row->provider_message_id,
            'created_at' => (string) $row->created_at,
        ];
    }

    /** Update delivery status from a verified Resend webhook. */
    public function applyResendEvent(array $payload): void
    {
        $type = (string) ($payload['type'] ?? '');
        $data = (array) ($payload['data'] ?? []);
        $providerId = (string) ($data['email_id'] ?? '');
        if ($providerId === '') {
            return;
        }

        $status = match ($type) {
            'email.sent' => 'sent',
            'email.delivered' => 'delivered',
            'email.delivery_delayed' => 'delayed',
            'email.bounced' => 'bounced',
            'email.complained' => 'complained',
            default => null,
        };

        if ($status !== null) {
            // Late/replayed delivery notifications cannot revive locked,
            // expired or superseded challenges, or regress a terminal receipt.
            $previous = match ($status) {
                'sent' => ['pending'],
                'delayed' => ['pending', 'sent'],
                'delivered', 'bounced' => ['pending', 'sent', 'delayed'],
                'complained' => ['pending', 'sent', 'delayed', 'delivered'],
            };
            DB::table('otp_challenges')->where('provider_message_id', $providerId)
                ->whereIn('delivery_status', $previous)->update([
                'delivery_status' => $status,
                'updated_at' => now(),
            ]);
        }
    }

    public function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        if ($domain === '') {
            return '***';
        }
        $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));
        return $prefix . '***@' . $domain;
    }

    private function sendViaResend(string $email, string $otp, string $purpose, string $challengeId): string
    {
        $apiKey = (string) config('amial_otp.resend.api_key', '');
        if ($apiKey === '') {
            throw new RuntimeException('RESEND_API_KEY_MISSING');
        }

        $fromAddress = (string) config('amial_otp.resend.from_address', 'verify@amialpay.com');
        $fromName = (string) config('amial_otp.resend.from_name', 'Amial Pay');
        $apiUrl = (string) config('amial_otp.resend.api_url', 'https://api.resend.com/emails');
        $minutes = $this->ttlMinutesFor($purpose);
        $copy = $this->emailCopy($purpose);
        $websiteUrl = rtrim((string) config('amial_otp.resend.website_url', 'https://amialpay.com'), '/');
        $logoUrl = (string) config(
            'amial_otp.resend.brand_logo_url',
            $websiteUrl . '/branding/logo.png'
        );
        $reference = 'AM-' . strtoupper(substr($challengeId, -8));
        $invitationHours = max(1, (int) config('amial_otp.activation_invitation_hours', 72));

        $viewData = [
            'subject' => $copy['subject'],
            'preheader' => $copy['preheader'],
            'purposeLabel' => $copy['label'],
            'purposeDescription' => $copy['description'],
            'otp' => $otp,
            'minutes' => $minutes,
            'ttlLabel' => self::ttlLabel($minutes),
            // الدعوةُ غيرُ الرمز: تُذكر نافذتها وحدها، والرمز يبقى ٥ دقائق.
            'invitationLabel' => $purpose === self::PURPOSE_ACCOUNT_ACTIVATION
                ? self::ttlLabel((int) round($invitationHours * 60))
                : null,
            'reference' => $reference,
            'logoUrl' => $logoUrl,
            'websiteUrl' => $websiteUrl,
        ];

        // HTML is intentionally rendered from a dedicated email-safe Blade
        // template instead of concatenating markup in the OTP security service.
        // The plain-text twin is sent as well for accessibility and deliverability.
        $html = view('emails.amial-otp', $viewData)->render();
        $text = view('emails.amial-otp-text', $viewData)->render();

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->withHeaders(['Idempotency-Key' => 'email-otp/' . $challengeId])
            ->timeout(12)
            ->retry(2, 250, throw: false)
            ->post($apiUrl, [
                'from' => $fromName . ' <' . $fromAddress . '>',
                'to' => [$email],
                'subject' => $copy['subject'],
                'text' => $text,
                'html' => $html,
                'headers' => [
                    'X-Amial-Challenge' => $challengeId,
                    'X-Amial-Category' => 'security-otp',
                ],
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('RESEND_HTTP_' . $response->status());
        }

        $id = (string) ($response->json('id') ?? '');
        if ($id === '') {
            throw new RuntimeException('RESEND_MESSAGE_ID_MISSING');
        }

        return $id;
    }

    /**
     * Human copy stays purpose-specific so a user always understands why the
     * OTP arrived. The OTP itself is never placed in the subject or preheader.
     *
     * @return array{subject:string,preheader:string,label:string,description:string}
     */
    private function emailCopy(string $purpose): array
    {
        return match ($purpose) {
            self::PURPOSE_REGISTRATION => [
                'subject' => 'رمز التحقق لإنشاء حسابك في أميال باي',
                'preheader' => 'أكمل التحقق من بريدك الإلكتروني لإنشاء حساب أميال باي بأمان.',
                'label' => 'إنشاء حساب أميال',
                'description' => 'استخدم الرمز التالي لإكمال التحقق من بريدك الإلكتروني وإنشاء حسابك بأمان.',
            ],
            self::PURPOSE_PASSWORD_RESET => [
                'subject' => 'رمز استعادة كلمة المرور — أميال باي',
                'preheader' => 'رمز أمني قصير الصلاحية لاستعادة كلمة مرور حسابك.',
                'label' => 'استعادة كلمة المرور',
                'description' => 'طلبت استعادة كلمة مرور حسابك. أدخل الرمز التالي في تطبيق أميال باي لإكمال العملية.',
            ],
            self::PURPOSE_PIN_RECOVERY => [
                'subject' => 'رمز استعادة PIN — أميال باي',
                'preheader' => 'تحقق من ملكية بريدك قبل اختيار رمز PIN جديد.',
                'label' => 'استعادة رمز PIN',
                'description' => 'استخدم هذا الرمز لإثبات ملكية بريدك، وبعد نجاح التحقق ستختار رمز PIN جديداً بنفسك.',
            ],
            self::PURPOSE_EMAIL_CHANGE => [
                'subject' => 'تأكيد البريد الإلكتروني الجديد — أميال باي',
                'preheader' => 'أكد البريد الجديد قبل ربطه بحساب أميال باي.',
                'label' => 'تغيير البريد الإلكتروني',
                'description' => 'أدخل الرمز التالي لتأكيد ملكيتك لهذا البريد قبل ربطه بحساب أميال باي.',
            ],
            self::PURPOSE_ACCOUNT_ACTIVATION => [
                'subject' => 'تم اعتماد حسابك — رمز تفعيل أميال باي',
                'preheader' => 'افتح التطبيق واختر «تفعيل الحساب» وأدخل هذا الرمز مع بريدك.',
                'label' => 'تفعيل حسابك',
                'description' => 'تم اعتماد حسابك في أميال باي. افتح التطبيق واختر «تفعيل الحساب»، ثم أدخل بريدك الإلكتروني وهذا الرمز، واختر كلمة مرور ورمز PIN لتبدأ.',
            ],
            default => [
                'subject' => 'رمز التحقق الأمني — أميال باي',
                'preheader' => 'رمز تحقق أمني قصير الصلاحية من أميال باي.',
                'label' => 'التحقق من الحساب',
                'description' => 'استخدم الرمز التالي لإكمال عملية التحقق الأمني.',
            ],
        };
    }

    private function assertPurpose(string $purpose): void
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new RuntimeException('INVALID_OTP_PURPOSE');
        }
    }
}
