<?php

namespace App\Support\OwnerControl;

/**
 * AMIAL-OWNER-CONTROL-360 — تصنيف كلّ إجراء إداريّ مغيّر للحالة.
 *
 * المشكلة المقيسة: 256 مسارًا إداريًّا يغيّر الحالة، و`OwnerActionPolicy`
 * كانت تعرف 16 منها فقط (مباشرةً أو عبر خدمة). أمّا الباقي فمحميٌّ
 * بصلاحية `platform:*` — أي أنّه **محميٌّ، لكن غيرُ مصنَّف**: لا يعرف
 * أحدٌ أيّه إجراءٌ مباشر يملكه المالك وحده، وأيُّه ماليٌّ يحتاج حراسةً،
 * وأيُّه ثابتٌ لا يُخترق.
 *
 * وهذا السجلّ يملأ الفراغ بقاعدةٍ واحدة: **كلّ مسار إداريّ مغيّر للحالة
 * له تصنيفٌ صريح، ومن لا قاعدةَ له يُعدّ «غير مصنَّف» ويسقط الحارس.**
 * فلا يُضاف زرٌّ أو نقطةُ نهايةٍ بعد اليوم بلا سطرٍ هنا.
 *
 * ولا يُنشئ هذا السجلّ مصدرًا موازيًا للصلاحيات: لا يمنح ولا يمنع وصولًا
 * وقت التشغيل (الصلاحياتُ تبقى في `platform:*`)، بل يصنّف **درجة الحوكمة**
 * التي يجب أن يخضع لها الإجراء حين يُوصل بـ`OwnerDirectiveService`.
 */
final class PlatformActionRegistry
{
    public const DIRECT = 'direct';
    public const GUARDED = 'guarded';
    public const HARD_INVARIANT = 'hard_invariant';

    /**
     * مجالاتُ المال: أيّ إجراءٍ فيها يُصنَّف `guarded` كحدٍّ أدنى،
     * لأنّه يحرّك مالًا أو يغيّر سياسةً ماليّة. ولا يُسمح بأن يكون
     * «مباشرًا» مهما كان اسمه.
     */
    private const MONEY_SEGMENTS = [
        'hub', 'treasury', 'settlements', 'settlement', 'partner-settlements',
        'merchant-payouts', 'payouts', 'payout', 'refunds', 'refund', 'safe-payments',
        'safe_payment', 'fees', 'fee-schemes', 'profit', 'profits', 'ledger',
        'transactions', 'transaction', 'emoney', 'e-money', 'wallets', 'wallet',
        'withdrawals', 'deposits', 'funding', 'liquidity', 'reconciliation',
        'reconcile', 'settle', 'charge-back', 'chargeback', 'fx', 'fx-rates',
        'catalog', 'plans', 'entitlements', 'subscriptions',
    ];

    /**
     * مجالاتُ الهوية والأمن: تُصنَّف `guarded`؛ وما يمسّ قانونيّة الدليل
     * أو تزوير الهوية أو محو الأثر يُصنَّف `hard_invariant` أدناه.
     */
    private const SECURITY_SEGMENTS = [
        'kyc', 'aml', 'vault', 'sentinel', 'security', '2fa', 'otp', 'recovery',
        'devices', 'sessions', 'review-queue', 'control-center', 'governance',
        'operator', 'operators', 'roles', 'permissions', 'audit', 'saher',
        'wrong-transfer', 'approvals', 'partners', 'muwathaq', 'verification',
    ];

    /** لا يُسمح بأيّ إجراءٍ «مباشر» على هذه الأفعال: تمحو أثرًا أو تفتح مالًا بلا حدّ. */
    private const HARD_VERBS = [
        'delete', 'destroy', 'purge', 'truncate', 'wipe', 'export', 'download',
        'restore', 'force', 'override', 'impersonate',
    ];

    /**
     * تصنيف مسارٍ بالاسم الكامل لطريقه (اسم Blade route أو اسم route).
     *
     * @return array{key:string, level:string, domain:string, rule:string}|null
     *         `null` يعني «غير مصنَّف» — وهو خطأٌ لا يُتجاهل.
     */
    public static function classify(string $routeName): ?array
    {
        if ($routeName === '') {
            return null;
        }

        $segments = array_values(array_filter(explode('.', $routeName), static fn ($s) => $s !== ''));
        if ($segments === [] || $segments[0] !== 'admin') {
            return null;
        }

        // النطاق: `admin.amial.charity.…` ⇒ `charity`، و`admin.transaction.…` ⇒ `transaction`.
        $domain = $segments[1] ?? 'root';
        if (in_array($domain, ['amial', 'business-settings', 'support-center', 'merchant-center'], true)) {
            $domain = $segments[2] ?? $domain;
        }

        $verb = end($segments) ?: '';
        $key = implode('.', $segments);

        $isMoney = self::matchesAny($segments, self::MONEY_SEGMENTS);
        $isSecurity = self::matchesAny($segments, self::SECURITY_SEGMENTS);
        $isHardVerb = in_array($verb, self::HARD_VERBS, true);

        // القاعدة الأولى: الثابت لا يُخترق — محوُ الأثر أو تصديرُ دليلٍ حسّاس
        // أو تعديلٌ قسريّ لا يكون «مباشرًا» ولو فعله المالك.
        if ($isHardVerb && ($isMoney || $isSecurity)) {
            return self::row($key, self::HARD_INVARIANT, $domain, 'hard_verb_on_sensitive_domain');
        }

        if ($isMoney) {
            return self::row($key, self::GUARDED, $domain, 'money_domain');
        }

        if ($isSecurity) {
            return self::row($key, self::GUARDED, $domain, 'security_domain');
        }

        return self::row($key, self::DIRECT, $domain, 'administrative_direct');
    }

    /**
     * مطابقةٌ جزئيّة لِما يزيد طوله عن ثلاثة محارف: المسارُ يُسمّي الفعلَ
     * بتركيبه (`require-kyc` · `reset-pin` · `fx-rates`) والمطابقةُ التامّة
     * تُفلته فيُصنَّف «إداريًّا مباشرًا» وهو حسّاس.
     *
     * @param array<int,string> $segments @param array<int,string> $needles
     */
    private static function matchesAny(array $segments, array $needles): bool
    {
        foreach ($segments as $segment) {
            if (in_array($segment, $needles, true)) {
                return true;
            }
            if (strlen($segment) > 3) {
                foreach ($needles as $needle) {
                    if (strlen($needle) >= 3 && str_contains($segment, $needle)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array{key:string, level:string, domain:string, rule:string} */
    private static function row(string $key, string $level, string $domain, string $rule): array
    {
        return ['key' => $key, 'level' => $level, 'domain' => $domain, 'rule' => $rule];
    }

    /** @return array<int,string> */
    public static function levels(): array
    {
        return [self::DIRECT, self::GUARDED, self::HARD_INVARIANT];
    }
}
