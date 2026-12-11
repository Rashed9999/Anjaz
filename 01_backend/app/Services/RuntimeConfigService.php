<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * AMIAL-OPERATIONAL-CONFIG-001 — طبقة الإعدادات التشغيلية الحيّة (Runtime Config Plane).
 *
 * تنقل مفاتيح التشغيل والسياسات المالية وبوابات الرسائل وإعدادات تطبيق العميل
 * من متغيرات البيئة الجامدة إلى سجل تشغيلي مدقّق ومؤرخ مع تشفير الأسرار
 * (AES-256-GCM + AAD) وتطبيق حيّ على config() مع بقاء env() مسار احتياط آمناً.
 */
class RuntimeConfigService
{
    public const CACHE_KEY = 'amial:operational_settings:v1';

    private const CIPHER = 'aes-256-gcm';

    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /**
     * يطبّق الإعدادات المحفوظة في قاعدة البيانات فوق config() عند إقلاع التطبيق.
     */
    public function applyToConfig(): void
    {
        try {
            if (! Schema::hasTable('operational_settings')) {
                return;
            }

            $rows = $this->storedRows();
            if ($rows === []) {
                return;
            }

            $catalog = $this->definitions();
            $overrides = [];

            foreach ($rows as $key => $row) {
                if (! isset($catalog[$key])) {
                    continue;
                }
                $def = $catalog[$key];
                $configTargets = (array) ($def['config'] ?? []);
                if ($configTargets === []) {
                    continue;
                }

                $value = $this->hydrateStoredValue($key, $def, $row);
                if ($value === null && ($def['is_secret'] ?? false)) {
                    continue;
                }

                foreach ($configTargets as $configPath) {
                    $overrides[$configPath] = $value;
                }
            }

            if ($overrides !== []) {
                config($overrides);
            }
        } catch (\Throwable $e) {
            Log::warning('RuntimeConfigService fallback to static config', [
                'exception' => get_class($e),
            ]);
        }
    }

    /**
     * قراءة قيمة إعداد تشغيلي (من السجل المخزّن أو من config/default).
     */
    public function get(string $key, mixed $fallback = null): mixed
    {
        $catalog = $this->definitions();
        $def = $catalog[$key] ?? null;
        if ($def === null) {
            return $fallback;
        }

        $rows = $this->safeStoredRows();
        if (isset($rows[$key])) {
            $val = $this->hydrateStoredValue($key, $def, $rows[$key]);
            if ($val !== null || ! ($def['is_secret'] ?? false)) {
                return $val;
            }
        }

        return $this->defaultValue($def, $fallback);
    }

    /**
     * كتالوج الإعدادات للوحة الإدارة — لا يُرجع أي سرٍّ خام إطلاقاً.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function catalogForAdmin(?string $groupFilter = null): array
    {
        $rows = $this->safeStoredRows();
        $grouped = [];

        foreach ($this->definitions() as $key => $def) {
            $group = (string) $def['group'];
            if ($groupFilter !== null && $group !== $groupFilter) {
                continue;
            }

            $stored = $rows[$key] ?? null;
            $isSecret = (bool) ($def['is_secret'] ?? false);

            if ($isSecret) {
                $envValue = $this->defaultValue($def);
                $hasDbSecret = $stored !== null && ! empty($stored['secret_ciphertext']);
                $hasEnvSecret = is_string($envValue) && trim($envValue) !== '';
                $hint = $hasDbSecret
                    ? (string) ($stored['secret_hint'] ?? '••••')
                    : ($hasEnvSecret ? $this->maskSecret((string) $envValue) : null);

                $grouped[$group][] = [
                    'key' => $key,
                    'group' => $group,
                    'label_ar' => $def['label_ar'],
                    'help_ar' => $def['help_ar'] ?? '',
                    'type' => $def['type'],
                    'is_secret' => true,
                    'value' => null,
                    'configured' => $hasDbSecret || $hasEnvSecret,
                    'source' => $hasDbSecret ? 'database' : ($hasEnvSecret ? 'env' : 'unset'),
                    'secret_hint' => $hint,
                    'options' => $def['options'] ?? [],
                    'min' => $def['min'] ?? null,
                    'max' => $def['max'] ?? null,
                    'version' => $stored['version'] ?? 0,
                    'updated_at' => $stored['updated_at'] ?? null,
                    'updated_by' => $stored['updated_by'] ?? null,
                    'reason' => $stored['reason'] ?? null,
                ];
                continue;
            }

            $effective = $stored !== null
                ? $this->hydrateStoredValue($key, $def, $stored)
                : $this->defaultValue($def);

            $grouped[$group][] = [
                'key' => $key,
                'group' => $group,
                'label_ar' => $def['label_ar'],
                'help_ar' => $def['help_ar'] ?? '',
                'type' => $def['type'],
                'is_secret' => false,
                'value' => $this->formatForForm($def, $effective),
                'effective_value' => $effective,
                'configured' => true,
                'source' => $stored !== null ? 'database' : 'config',
                'secret_hint' => null,
                'options' => $def['options'] ?? [],
                'min' => $def['min'] ?? null,
                'max' => $def['max'] ?? null,
                'version' => $stored['version'] ?? 0,
                'updated_at' => $stored['updated_at'] ?? null,
                'updated_by' => $stored['updated_by'] ?? null,
                'reason' => $stored['reason'] ?? null,
            ];
        }

        return $grouped;
    }

    /**
     * تحديث دفعة إعدادات تشغيلية مع التحقق والتأريخ والتدقيق وإبطال الكاش.
     *
     * @param  array<string, mixed>  $inputs
     * @return array{updated: array<int, string>, skipped: array<int, string>}
     */
    public function updateMany(array $inputs, string $reason, ?int $actorId, ?string $ipAddress = null): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages([
                'reason' => ['يجب كتابة سبب تشغيلي واضح (5 أحرف على الأقل) لتوثيق التعديل في سجل التدقيق.'],
            ]);
        }

        $catalog = $this->definitions();
        $normalizedBatch = [];
        $skipped = [];

        foreach ($inputs as $key => $rawValue) {
            if (! isset($catalog[$key])) {
                continue;
            }
            $def = $catalog[$key];
            $isSecret = (bool) ($def['is_secret'] ?? false);

            // الحقول السرية الفارغة في النموذج تعني «الاحتفاظ بالسر الحالي دون تغيير».
            // لمسح السر صراحةً يُمرَّر المفتاح __CLEAR__.
            if ($isSecret && ($rawValue === null || trim((string) $rawValue) === '')) {
                $skipped[] = $key;
                continue;
            }

            $normalizedBatch[$key] = $this->validateAndNormalize($key, $def, $rawValue);
        }

        if ($normalizedBatch === []) {
            return ['updated' => [], 'skipped' => $skipped];
        }

        $updated = [];

        DB::transaction(function () use ($normalizedBatch, $catalog, $reason, $actorId, $ipAddress, &$updated) {
            $now = now();

            foreach ($normalizedBatch as $key => $cleanValue) {
                $def = $catalog[$key];
                $isSecret = (bool) ($def['is_secret'] ?? false);

                $existing = DB::table('operational_settings')
                    ->where('key', $key)
                    ->lockForUpdate()
                    ->first();

                $beforeSummary = $this->summarizeExisting($key, $def, $existing);

                if (! $isSecret && $existing !== null) {
                    $existingVal = json_decode((string) $existing->value_json, true);
                    if ($existingVal === $cleanValue) {
                        continue;
                    }
                }

                $nextVersion = $existing !== null ? ((int) $existing->version + 1) : 1;

                if ($isSecret) {
                    if ($cleanValue === '__CLEAR__') {
                        $ciphertext = null;
                        $hint = null;
                        $afterSummary = '[CLEARED]';
                    } else {
                        $plain = (string) $cleanValue;
                        $ciphertext = $this->encryptSecret($key, $plain);
                        $hint = $this->maskSecret($plain);
                        $afterSummary = 'secret:' . $hint;
                    }

                    $payload = [
                        'group_key' => $def['group'],
                        'value_type' => $def['type'],
                        'is_secret' => true,
                        'value_json' => null,
                        'secret_ciphertext' => $ciphertext,
                        'secret_hint' => $hint,
                        'version' => $nextVersion,
                        'updated_by' => $actorId,
                        'reason' => $reason,
                        'updated_at' => $now,
                    ];
                } else {
                    $afterSummary = $this->summarizeValue($cleanValue);
                    $payload = [
                        'group_key' => $def['group'],
                        'value_type' => $def['type'],
                        'is_secret' => false,
                        'value_json' => json_encode($cleanValue, JSON_UNESCAPED_UNICODE),
                        'secret_ciphertext' => null,
                        'secret_hint' => null,
                        'version' => $nextVersion,
                        'updated_by' => $actorId,
                        'reason' => $reason,
                        'updated_at' => $now,
                    ];
                }

                if ($existing !== null) {
                    DB::table('operational_settings')->where('key', $key)->update($payload);
                } else {
                    DB::table('operational_settings')->insert(['key' => $key, 'created_at' => $now] + $payload);
                }

                DB::table('operational_setting_histories')->insert([
                    'setting_key' => $key,
                    'version' => $nextVersion,
                    'before_summary' => $beforeSummary,
                    'after_summary' => $afterSummary,
                    'changed_by' => $actorId,
                    'reason' => $reason,
                    'ip_address' => $ipAddress,
                    'created_at' => $now,
                ]);

                $this->audit->recordCritical([
                    'actor_type' => 'admin',
                    'actor_user_id' => $actorId,
                    'subject_type' => 'operational_setting',
                    'subject_id' => $key,
                    'action' => 'OPERATIONAL_SETTING_UPDATED',
                    'decision_code' => 'SETTING_APPLIED',
                    'reason' => $reason,
                    'severity' => $isSecret ? 'critical' : 'warning',
                    'context' => [
                        'setting_key' => $key,
                        'group' => $def['group'],
                        'version' => $nextVersion,
                        'before' => $beforeSummary,
                        'after' => $afterSummary,
                        'ip' => $ipAddress,
                    ],
                ]);

                $updated[] = $key;
            }

            DB::afterCommit(function () {
                $this->flushCache();
                $this->applyToConfig();
            });
        });

        // ضمان التحديث الفوري في نفس الطلب حتى مع معاملات الاختبار المتداخلة (RefreshDatabase).
        $this->flushCache();
        $this->applyToConfig();

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * آخر التعديلات المؤرخة للعرض في لوحة الإدارة.
     *
     * @return array<int, object>
     */
    public function recentHistory(int $limit = 25, ?string $prefix = null): array
    {
        if (! Schema::hasTable('operational_setting_histories')) {
            return [];
        }

        $query = DB::table('operational_setting_histories as h')
            ->leftJoin('users as a', 'a.id', '=', 'h.changed_by')
            ->select([
                'h.id',
                'h.setting_key',
                'h.version',
                'h.before_summary',
                'h.after_summary',
                'h.changed_by',
                'h.reason',
                'h.ip_address',
                'h.created_at',
                'a.f_name as admin_f_name',
                'a.l_name as admin_l_name',
                'a.email as admin_email',
            ])
            ->orderByDesc('h.id')
            ->limit($limit);

        if ($prefix !== null && $prefix !== '') {
            $query->where('h.setting_key', 'like', $prefix . '%');
        }

        return $query->get()->all();
    }

    /**
     * إسقاطٌ عامٌ آمن لتطبيق العميل (/api/v1/app-config و /api/v1/config).
     * لا يحتوي على أي سر أو معرف مشرف أو سبب داخلي.
     *
     * @return array<string, mixed>
     */
    public function publicMobileProjection(array $serviceStates = []): array
    {
        return [
            'min_version' => (string) $this->get('app.customer_min_version', '1.0.0'),
            'latest_version' => (string) $this->get('app.customer_latest_version', '1.0.0'),
            'force_update' => (bool) $this->get('app.force_update_enabled', false),
            'update_url' => (string) $this->get('app.update_url', 'https://amialpay.com/download'),
            'customer_registration_open' => (bool) $this->get('app.customer_registration_open', true),
            'public_merchant_freeze' => (bool) $this->get('app.public_merchant_freeze', true),
            'maintenance_banner_ar' => (string) $this->get('app.maintenance_banner_ar', ''),
            'support' => [
                'phone' => (string) $this->get('app.support_phone', ''),
                'whatsapp' => (string) $this->get('app.support_whatsapp', ''),
            ],
            'transfer_cooldown_seconds' => (int) $this->get('app.transfer_cooldown_seconds', 0),
            'cards' => [
                'safe_payment' => (bool) $this->get('app.show_safe_payment_card', true),
                'family_fund' => (bool) $this->get('app.show_family_fund_card', true),
                'donations' => (bool) $this->get('app.show_donations_card', true),
                'bill_pay' => (bool) $this->get('app.show_bill_pay_card', false),
            ],
            'otp' => [
                'registration_channel' => (string) config('amial_otp.registration_channel', 'email'),
                'account_activation_channel' => (string) config('amial_otp.account_activation_channel', 'sms,email'),
                'activation_invitation_hours' => (int) config('amial_otp.activation_invitation_hours', 72),
            ],
            'operational_governorates' => array_values((array) config('amial.operational_governorates', [])),
            'services' => $serviceStates,
        ];
    }

    public function flushCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // ignore cache driver unavailability during bootstrap
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            // ==================== 1. تطبيق العميل والواجهات ====================
            'app.customer_min_version' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'الحد الأدنى لإصدار تطبيق العميل',
                'help_ar' => 'الإصدارات الأقدم من هذا الرقم يُطلب منها التحديث عند تفعيل التحديث الإجباري.',
                'default' => '1.0.0',
                'max_len' => 32,
            ],
            'app.customer_latest_version' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'أحدث إصدار منشور لتطبيق العميل',
                'help_ar' => 'يُعرض كإشعار تحديث اختياري للعملاء على إصدارات أقدم.',
                'default' => '1.0.0',
                'max_len' => 32,
            ],
            'app.force_update_enabled' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'تفعيل التحديث الإجباري للتطبيق',
                'help_ar' => 'عند التفعيل يُمنع استخدام الإصدارات الأقل من الحد الأدنى.',
                'default' => false,
            ],
            'app.update_url' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'رابط تحميل تحديث التطبيق',
                'help_ar' => 'رابط المتجر أو صفحة التحميل الرسمية (HTTPS).',
                'default' => 'https://amialpay.com/download',
                'max_len' => 255,
            ],
            'app.customer_registration_open' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'فتح التسجيل الذاتي للعملاء الجدد',
                'help_ar' => 'إيقافه يجمّد استقبال طلبات التسجيل الجديدة مع بقاء العملاء الحاليين يعملون.',
                'default' => true,
            ],
            'app.public_merchant_freeze' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'تجميد واجهات التجار المؤجلة عن الجمهور',
                'help_ar' => 'يُبقي مسارات التسجيل والواجهات التجارية المؤجلة مخفية في مرحلة إطلاق العملاء والوكلاء وموثّق.',
                'default' => true,
            ],
            'app.show_safe_payment_card' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'إظهار بطاقة «الدفع الآمن» في التطبيق',
                'help_ar' => 'يتحكم بظهور بطاقة الخدمة في واجهة تطبيق العميل.',
                'default' => true,
            ],
            'app.show_family_fund_card' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'إظهار بطاقة «الصندوق العائلي» في التطبيق',
                'help_ar' => 'يتحكم بظهور بطاقة الصندوق العائلي في واجهة العميل.',
                'default' => true,
            ],
            'app.show_donations_card' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'إظهار بطاقة «التبرّعات» في التطبيق',
                'help_ar' => 'يتحكم بظهور بطاقة التبرعات في واجهة العميل.',
                'default' => true,
            ],
            'app.show_bill_pay_card' => [
                'group' => 'app',
                'type' => 'bool',
                'label_ar' => 'إظهار بطاقة «دفع الفواتير» في التطبيق',
                'help_ar' => 'افتراضياً مخفية حتى اكتمال ربط مزوّد الفواتير الفعلي، دون حاجة لتحديث التطبيق.',
                'default' => false,
            ],
            'app.maintenance_banner_ar' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'رسالة تنبيه عامة أعلى التطبيق (اختياري)',
                'help_ar' => 'اتركها فارغة لإخفاء الشريط التنبيهي في تطبيق العميل.',
                'default' => '',
                'nullable' => true,
                'max_len' => 240,
            ],
            'app.support_phone' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'رقم هاتف خدمة العملاء',
                'help_ar' => 'يظهر في شاشة المساعدة ورسائل الدعم.',
                'default' => '',
                'nullable' => true,
                'max_len' => 32,
            ],
            'app.support_whatsapp' => [
                'group' => 'app',
                'type' => 'string',
                'label_ar' => 'رقم واتساب خدمة العملاء',
                'help_ar' => 'رقم التواصل المباشر مع الدعم الفني.',
                'default' => '',
                'nullable' => true,
                'max_len' => 32,
            ],
            'app.transfer_cooldown_seconds' => [
                'group' => 'app',
                'type' => 'int',
                'label_ar' => 'مهلة التهدئة بين التحويلات المتتالية (ثوانٍ)',
                'help_ar' => '0 تعني بدون تأخير إضافي بين التحويلات.',
                'default' => 0,
                'min' => 0,
                'max' => 3600,
            ],

            // ==================== 2. توجيه OTP ودعوات التفعيل ====================
            'otp.registration_channel' => [
                'group' => 'otp',
                'type' => 'enum',
                'label_ar' => 'قناة رمز التحقق عند التسجيل الجديد',
                'help_ar' => 'يحدد القناة الأساسية والاحتياطية لإرسال رمز تسجيل العميل.',
                'config' => ['amial_otp.registration_channel'],
                'options' => [
                    'email' => 'البريد الإلكتروني (email)',
                    'sms' => 'رسالة نصية فقط (sms)',
                    'sms,email' => 'SMS أولاً ثم البريد كاحتياط (sms,email)',
                    'whatsapp,sms,email' => 'واتساب ثم SMS ثم البريد (whatsapp,sms,email)',
                ],
                'default' => 'email',
            ],
            'otp.account_activation_channel' => [
                'group' => 'otp',
                'type' => 'enum',
                'label_ar' => 'قناة تفعيل الحساب بعد اعتماد موثّق',
                'help_ar' => 'القناة المستخدمة لإرسال دعوة ورمز التفعيل بعد موافقة موثّق.',
                'config' => ['amial_otp.account_activation_channel'],
                'options' => [
                    'sms,email' => 'SMS أولاً ثم البريد كاحتياط (sms,email)',
                    'email' => 'البريد الإلكتروني فقط (email)',
                    'sms' => 'رسالة نصية فقط (sms)',
                    'whatsapp,sms,email' => 'واتساب ثم SMS ثم البريد (whatsapp,sms,email)',
                ],
                'default' => 'sms,email',
            ],
            'otp.password_reset_channel' => [
                'group' => 'otp',
                'type' => 'enum',
                'label_ar' => 'قناة استعادة كلمة المرور',
                'help_ar' => 'القناة المعتمدة لرموز استعادة كلمة المرور.',
                'config' => ['amial_otp.password_reset_channel'],
                'options' => [
                    'email' => 'البريد الإلكتروني (email)',
                    'sms,email' => 'SMS أولاً ثم البريد (sms,email)',
                    'sms' => 'رسالة نصية فقط (sms)',
                    'whatsapp,sms,email' => 'واتساب ثم SMS ثم البريد',
                ],
                'default' => 'email',
            ],
            'otp.pin_recovery_channel' => [
                'group' => 'otp',
                'type' => 'enum',
                'label_ar' => 'قناة استعادة رمز العمليات (PIN)',
                'help_ar' => 'القناة المعتمدة لإعادة تعيين رمز PIN المالي.',
                'config' => ['amial_otp.pin_recovery_channel'],
                'options' => [
                    'email' => 'البريد الإلكتروني (email)',
                    'sms,email' => 'SMS أولاً ثم البريد (sms,email)',
                    'sms' => 'رسالة نصية فقط (sms)',
                ],
                'default' => 'email',
            ],
            'otp.activation_invitation_hours' => [
                'group' => 'otp',
                'type' => 'int',
                'label_ar' => 'نافذة صلاحية دعوة تفعيل الحساب (بالساعات)',
                'help_ar' => 'المهلة الممنوحة للعميل لتفعيل حسابه بعد اعتماد موثّق (الافتراضي 72 ساعة).',
                'config' => ['amial_otp.activation_invitation_hours'],
                'default' => 72,
                'min' => 1,
                'max' => 720,
            ],
            'otp.verification_ttl_minutes' => [
                'group' => 'otp',
                'type' => 'int',
                'label_ar' => 'صلاحية جلسة التحقق بعد إدخال الرمز (دقائق)',
                'help_ar' => 'المدة المتاحة لإكمال الإجراء بعد نجاح التحقق من الرمز.',
                'config' => ['amial_otp.verification_ttl_minutes'],
                'default' => 10,
                'min' => 2,
                'max' => 60,
            ],
            'otp.lifetime_seconds' => [
                'group' => 'otp',
                'type' => 'int',
                'label_ar' => 'عمر رمز OTP نفسه (ثوانٍ)',
                'help_ar' => 'بعد انقضائه يُرفض الرمز ويلزم طلب رمز جديد (الافتراضي 600 ثانية = 10 دقائق).',
                'config' => ['amial.otp.lifetime_seconds'],
                'default' => 600,
                'min' => 60,
                'max' => 1800,
            ],
            'otp.pin_recovery_require_password' => [
                'group' => 'otp',
                'type' => 'bool',
                'label_ar' => 'اشتراط كلمة مرور الدخول عند الاستعادة الذاتية لرمز PIN',
                'help_ar' => 'درع الهاتف المسروق (الطبقة 1): يمنع سارق الهاتف المفتوح الذي يملك البريد والشريحة من تغيير رمز PIN دون معرفة كلمة مرور الدخول.',
                'config' => ['amial_otp.pin_recovery_require_password'],
                'default' => true,
            ],
            'otp.pin_recovery_anti_chain_hold_hours' => [
                'group' => 'otp',
                'type' => 'int',
                'label_ar' => 'مدة الحجز المالي الاحترازي عند استعادة PIN بعد استعادة كلمة المرور (ساعات)',
                'help_ar' => 'درع الهاتف المسروق (الطبقة 2): إذا استُعيدت كلمة المرور ثم استُعيد رمز PIN متتابعين، يُجمّد خروج الأموال لهذه المدة لحماية المحفظة (الافتراضي 24 ساعة).',
                'config' => ['amial_otp.pin_recovery_anti_chain_hold_hours'],
                'default' => 24,
                'min' => 0,
                'max' => 168,
            ],
            'otp.pin_recovery_always_hold_hours' => [
                'group' => 'otp',
                'type' => 'int',
                'label_ar' => 'مدة الحجز المالي عند أي استعادة ذاتية لرمز PIN حتى مع معرفة كلمة المرور (0 = فوري)',
                'help_ar' => 'اجعلها 0 ليعمل العميل الذي يعرف كلمة مروره فوراً، أو ارفعها لفرض فترة تهدئة على كل استعادة PIN.',
                'config' => ['amial_otp.pin_recovery_always_hold_hours'],
                'default' => 0,
                'min' => 0,
                'max' => 168,
            ],

            // ==================== 3. بوابات الرسائل الخاصة والبريد ====================
            'messaging.smsgate.enabled' => [
                'group' => 'messaging',
                'type' => 'bool',
                'label_ar' => 'تفعيل بوابة SMSGate الخاصة',
                'help_ar' => 'تشغيل أو إيقاف الإرسال عبر خادم SMSGate الخاص بأميال.',
                'config' => ['services.smsgate.enabled'],
                'default' => false,
            ],
            'messaging.smsgate.base_url' => [
                'group' => 'messaging',
                'type' => 'string',
                'label_ar' => 'عنوان خادم SMSGate (Base URL)',
                'help_ar' => 'مثال: https://smsgate.internal.amialpay.com',
                'config' => ['services.smsgate.base_url'],
                'default' => '',
                'nullable' => true,
                'max_len' => 255,
            ],
            'messaging.smsgate.username' => [
                'group' => 'messaging',
                'type' => 'string',
                'label_ar' => 'اسم مستخدم SMSGate',
                'help_ar' => 'اسم المستخدم لمصادقة خادم الرسائل الخاص.',
                'config' => ['services.smsgate.username'],
                'default' => '',
                'nullable' => true,
                'max_len' => 120,
            ],
            'messaging.smsgate.password' => [
                'group' => 'messaging',
                'type' => 'secret',
                'is_secret' => true,
                'label_ar' => 'كلمة مرور SMSGate (مشفرّة - كتابة فقط)',
                'help_ar' => 'تُحفظ مشفّرة بـ AES-256-GCM ولا تُعرض بعد الحفظ. اتركها فارغة للاحتفاظ بالحالية.',
                'config' => ['services.smsgate.password'],
                'default' => '',
            ],
            'messaging.smsgate.sim_number' => [
                'group' => 'messaging',
                'type' => 'int',
                'label_ar' => 'رقم شريحة SIM في SMSGate',
                'help_ar' => 'الشريحة المعتمدة للإرسال (1 إلى 4).',
                'config' => ['services.smsgate.sim_number'],
                'default' => 1,
                'min' => 1,
                'max' => 4,
            ],
            'messaging.smsgate.ttl_seconds' => [
                'group' => 'messaging',
                'type' => 'int',
                'label_ar' => 'مهلة صلاحية رسالة SMSGate (ثوانٍ)',
                'help_ar' => 'تُسقط البوابة الرسالة إن لم تُسلّم للشبكة خلال هذه المهلة.',
                'config' => ['services.smsgate.ttl_seconds'],
                'default' => 300,
                'min' => 30,
                'max' => 900,
            ],
            'messaging.private_sms.journal_enabled' => [
                'group' => 'messaging',
                'type' => 'bool',
                'label_ar' => 'تفعيل سجل تتبّع الرسائل النصية الخاصة (SMS Journal)',
                'help_ar' => 'تسجيل دورة حياة كل رسالة نصية في سجل المراقبة.',
                'config' => ['messaging.private_sms.journal_enabled'],
                'default' => false,
            ],
            'messaging.private_sms.monitor_enabled' => [
                'group' => 'messaging',
                'type' => 'bool',
                'label_ar' => 'تفعيل مراقب نبض جهاز SMS الخاص',
                'help_ar' => 'يرفع تنبيهاً تشغيلياً عند انقطاع نبض هاتف البوابة.',
                'config' => ['messaging.private_sms.monitor_enabled'],
                'default' => false,
            ],
            'messaging.resend.api_key' => [
                'group' => 'messaging',
                'type' => 'secret',
                'is_secret' => true,
                'label_ar' => 'مفتاح Resend API للبريد (مشفّر - كتابة فقط)',
                'help_ar' => 'يُطبّق على بريد رموز OTP وبريد إيصالات المعاملات والإنذارات التشغيلية.',
                'config' => ['amial_otp.resend.api_key', 'amial_transaction_mail.resend.api_key'],
                'default' => '',
            ],
            'messaging.resend.from_address' => [
                'group' => 'messaging',
                'type' => 'string',
                'label_ar' => 'عنوان المرسل لبريد التحقق (OTP From)',
                'help_ar' => 'مثال: verify@amialpay.com',
                'config' => ['amial_otp.resend.from_address'],
                'default' => 'verify@amialpay.com',
                'max_len' => 160,
            ],
            'messaging.resend.from_name' => [
                'group' => 'messaging',
                'type' => 'string',
                'label_ar' => 'اسم المرسل لبريد التحقق',
                'help_ar' => 'الاسم الظاهر للعميل في صندوق الوارد.',
                'config' => ['amial_otp.resend.from_name'],
                'default' => 'Amial Pay',
                'max_len' => 120,
            ],
            'messaging.resend.receipts_enabled' => [
                'group' => 'messaging',
                'type' => 'bool',
                'label_ar' => 'تفعيل إرسال إيصالات المعاملات بالبريد',
                'help_ar' => 'يرسل إيصالاً بريدياً للعميل عقب العمليات المالية.',
                'config' => ['amial_transaction_mail.enabled'],
                'default' => true,
            ],
            'messaging.resend.receipts_from_address' => [
                'group' => 'messaging',
                'type' => 'string',
                'label_ar' => 'عنوان المرسل لإيصالات المعاملات',
                'help_ar' => 'مثال: receipts@amialpay.com',
                'config' => ['amial_transaction_mail.from_address'],
                'default' => 'receipts@amialpay.com',
                'max_len' => 160,
            ],

            // ==================== 4. جسر موثّق والهوية ====================
            'muwathaq.base_url' => [
                'group' => 'muwathaq',
                'type' => 'string',
                'label_ar' => 'رابط نظام موثّق الأساسي (Base URL)',
                'help_ar' => 'عنوان الاتصال الخلفي بجسر موثّق (يُترك فارغاً للاحتفاظ بالطلبات في صندوق الإرسال).',
                'config' => ['muwathaq.base_url'],
                'default' => '',
                'nullable' => true,
                'max_len' => 255,
            ],
            'muwathaq.timeout_seconds' => [
                'group' => 'muwathaq',
                'type' => 'int',
                'label_ar' => 'مهلة اتصال جسر موثّق (ثوانٍ)',
                'help_ar' => 'المهلة القصوى لانتظار رد خادم موثّق قبل جدولة إعادة المحاولة.',
                'config' => ['muwathaq.timeout_seconds'],
                'default' => 10,
                'min' => 3,
                'max' => 60,
            ],
            'muwathaq.phone_verification' => [
                'group' => 'muwathaq',
                'type' => 'enum',
                'label_ar' => 'آلية إثبات ملكية هاتف العميل',
                'help_ar' => 'reviewer: اعتماد مراجع موثّق؛ otp: إثبات برمز داخل التطبيق (يُقلب بالتزامن مع موثّق).',
                'config' => ['muwathaq.phone_verification'],
                'options' => [
                    'reviewer' => 'اعتماد المراجع في موثّق (reviewer)',
                    'otp' => 'تحقق برمز OTP عبر الهاتف (otp)',
                ],
                'default' => 'reviewer',
            ],
            'muwathaq.tier_upgrade_mode' => [
                'group' => 'muwathaq',
                'type' => 'enum',
                'label_ar' => 'وضع مراجعة ترقية المستوى (Tier 2) عبر موثّق',
                'help_ar' => 'off: معطّل؛ canary: للحسابات المحددة فقط؛ on: مفعّل لجميع العملاء.',
                'config' => ['muwathaq.tier_upgrade_mode'],
                'options' => [
                    'off' => 'معطّل (off)',
                    'canary' => 'إطلاق تجريبي لحسابات محددة (canary)',
                    'on' => 'مفعّل بالكامل (on)',
                ],
                'default' => 'off',
            ],
            'muwathaq.tier_upgrade_accounts' => [
                'group' => 'muwathaq',
                'type' => 'csv_list',
                'label_ar' => 'أرقام محافظ Canary لترقية المستوى (مفصولة بفاصلة)',
                'help_ar' => 'تُستخدم عندما يكون وضع ترقية المستوى مضبوطاً على canary.',
                'config' => ['muwathaq.tier_upgrade_accounts'],
                'default' => [],
            ],
            'muwathaq.residence_review_mode' => [
                'group' => 'muwathaq',
                'type' => 'enum',
                'label_ar' => 'وضع مراجعة إثبات السكن عبر موثّق',
                'help_ar' => 'off: معطّل؛ canary: لحسابات محددة؛ on: مفعّل للجميع.',
                'config' => ['muwathaq.residence_review_mode'],
                'options' => [
                    'off' => 'معطّل (off)',
                    'canary' => 'تجريبي لحسابات محددة (canary)',
                    'on' => 'مفعّل بالكامل (on)',
                ],
                'default' => 'off',
            ],
            'muwathaq.residence_review_accounts' => [
                'group' => 'muwathaq',
                'type' => 'csv_list',
                'label_ar' => 'أرقام محافظ Canary لمراجعة السكن',
                'help_ar' => 'أرقام الحسابات المسموحة في الوضع التجريبي لمراجعة السكن.',
                'config' => ['muwathaq.residence_review_accounts'],
                'default' => [],
            ],
            'muwathaq.profile_change_mode' => [
                'group' => 'muwathaq',
                'type' => 'enum',
                'label_ar' => 'وضع طلبات تعديل البيانات الشخصية عبر موثّق',
                'help_ar' => 'يتحكم بتوجيه طلبات تعديل بيانات العميل إلى موثّق.',
                'config' => ['muwathaq.profile_change_mode'],
                'options' => [
                    'off' => 'معطّل (off)',
                    'canary' => 'تجريبي لحسابات محددة (canary)',
                    'on' => 'مفعّل بالكامل (on)',
                ],
                'default' => 'off',
            ],
            'muwathaq.profile_change_accounts' => [
                'group' => 'muwathaq',
                'type' => 'csv_list',
                'label_ar' => 'أرقام محافظ Canary لتعديل البيانات',
                'help_ar' => 'أرقام الحسابات المسموحة في الوضع التجريبي لتعديل البيانات.',
                'config' => ['muwathaq.profile_change_accounts'],
                'default' => [],
            ],

            // ==================== 5. السياسات المالية والوكلاء ====================
            'finance.agent_max_topup' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'الحد الأقصى لشحن رصيد الوكيل الواحد',
                'help_ar' => 'حاجز أمان أقصى لكل عملية تغذية رصيد وكيل.',
                'config' => ['amial.agent.max_topup'],
                'default' => '100000000',
                'min' => 1000,
                'max' => 1000000000,
            ],
            'finance.agent_location_mode' => [
                'group' => 'finance',
                'type' => 'enum',
                'label_ar' => 'سياسة التحقق الجغرافي لموقع الوكيل',
                'help_ar' => 'soft: يرفض خارج النطاق ويحذر عند الغياب؛ strict: يلزم بإحداثيات داخل النطاق؛ off: تسجيل فقط.',
                'config' => ['amial.agent_location_mode'],
                'options' => [
                    'soft' => 'مرن — يرفض خارج النطاق ويحذّر عند الغياب (soft)',
                    'strict' => 'صارم — يلزم بإرسال موقع داخل النطاق (strict)',
                    'off' => 'مراقبة وتسجيل فقط للطوارئ (off)',
                ],
                'default' => 'soft',
            ],
            'finance.settlement_window_start_hour' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'ساعة بدء نافذة التسوية اليومية للوكلاء (0-23)',
                'help_ar' => 'الساعة التي يُفتح فيها رفع تسوية اليوم للوكلاء (بتوقيت المنصة).',
                'config' => ['amial.daily_settlement.window_start_hour'],
                'default' => 22,
                'min' => 0,
                'max' => 23,
            ],
            'finance.settlement_window_end_hour' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'ساعة إغلاق نافذة التسوية اليومية (1-24)',
                'help_ar' => 'الساعة التي تُقفل عندها نافذة التسوية اليومية.',
                'config' => ['amial.daily_settlement.window_end_hour'],
                'default' => 24,
                'min' => 1,
                'max' => 24,
            ],
            'finance.settlement_grace_minutes' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'مهلة السماح بعد إغلاق نافذة التسوية (دقائق)',
                'help_ar' => '0 تعني إغلاقاً فورياً دون تمديد تلقائي.',
                'config' => ['amial.daily_settlement.grace_minutes'],
                'default' => 0,
                'min' => 0,
                'max' => 720,
            ],
            'finance.settlement_suspicious_variance' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'عتبة الفرق المشبوه في التسوية اليومية',
                'help_ar' => 'أي فرق يتجاوز هذا المبلغ يُعلَّم مشبوهاً ويُرفع للمراجعة.',
                'config' => ['amial.daily_settlement.suspicious_variance'],
                'default' => '50000',
                'min' => 0,
                'max' => 100000000,
            ],
            'finance.settlement_dual_threshold' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'عتبة الموافقة الثنائية للتسويات (Four-Eyes)',
                'help_ar' => 'فوق هذا المبلغ تتطلب التسوية اعتماد مشرفين اثنين (0 = موافقتان دائماً).',
                'config' => ['amial.settlement.dual_approval_threshold'],
                'default' => '100000',
                'min' => 0,
                'max' => 1000000000,
            ],
            'finance.safe_payment_fee_percent' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'نسبة رسوم الدفع الآمن (%)',
                'help_ar' => 'النسبة المئوية المخصومة عند الإفراج عن مبلغ الضمان للبائع.',
                'config' => ['amial.safe_payment.fee_percent'],
                'default' => '1.0',
                'min' => 0,
                'max' => 20,
            ],
            'finance.safe_payment_max_amount' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'الحد الأقصى لمبلغ صفقة الدفع الآمن',
                'help_ar' => 'أعلى مبلغ مسموح به لصفقة ضمان واحدة.',
                'config' => ['amial.safe_payment.max_amount'],
                'default' => '100000.0000',
                'min' => 100,
                'max' => 100000000,
            ],
            'finance.safe_payment_seller_hours' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'مهلة قبول البائع لصفقة الدفع الآمن (ساعات)',
                'help_ar' => 'تُلغى الصفقة تلقائياً ويُسترد المبلغ إن لم يقبل البائع خلالها.',
                'config' => ['amial.safe_payment.seller_response_hours'],
                'default' => 72,
                'min' => 1,
                'max' => 720,
            ],
            'finance.safe_payment_buyer_days' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'مهلة تأكيد الاستلام للمشتري (أيام)',
                'help_ar' => 'عدد الأيام قبل تنبيه المشتري لتأكيد الاستلام.',
                'config' => ['amial.safe_payment.buyer_confirm_days'],
                'default' => 7,
                'min' => 1,
                'max' => 60,
            ],
            'finance.family_fund_max_members' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'الحد الأقصى لأعضاء الصندوق العائلي الواحد',
                'help_ar' => 'أقصى عدد أعضاء مسموح في صندوق عائلي واحد.',
                'config' => ['amial.family_fund.max_members'],
                'default' => 50,
                'min' => 2,
                'max' => 500,
            ],
            'finance.family_fund_max_per_user' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'أقصى عدد صناديق عائلية ينشئها المستخدم',
                'help_ar' => 'يمنع إنشاء صناديق غير محدودة لحساب واحد.',
                'config' => ['amial.family_fund.max_funds_per_user'],
                'default' => 10,
                'min' => 1,
                'max' => 100,
            ],
            'finance.donations_fee_percent' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'نسبة رسوم التبرعات (%)',
                'help_ar' => 'نسبة المنصة من التبرعات (0 لإعفاء الحملات بالكامل).',
                'config' => ['amial.donations.fee_percent'],
                'default' => '1.0',
                'min' => 0,
                'max' => 20,
            ],
            'finance.donations_min_amount' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'الحد الأدنى للتبرع الواحد',
                'help_ar' => 'أقل مبلغ مسموح به في عملية تبرع.',
                'config' => ['amial.donations.min_amount'],
                'default' => '1.0000',
                'min' => 1,
                'max' => 100000,
            ],
            'finance.donations_max_amount' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'الحد الأقصى للتبرع الواحد',
                'help_ar' => 'أعلى مبلغ مسموح به لعملية تبرع مفردة.',
                'config' => ['amial.donations.max_amount'],
                'default' => '50000.0000',
                'min' => 100,
                'max' => 100000000,
            ],
            'finance.whatsapp_bot_max_amount' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'الحد الأقصى للعملية عبر بوت واتساب',
                'help_ar' => 'سقف المبلغ المسموح به للعمليات المنفّذة عبر قناة واتساب.',
                'config' => ['amial.whatsapp_bot_max_amount'],
                'default' => '50000',
                'min' => 100,
                'max' => 10000000,
            ],
            'finance.aml_ctr_threshold' => [
                'group' => 'finance',
                'type' => 'decimal_str',
                'label_ar' => 'حد بلاغ العملة الرقابي الإلزامي (AML CTR)',
                'help_ar' => 'المبلغ الذي تُدرج فوقه العملية تلقائياً في تقارير البلاغ النقدي.',
                'config' => ['amial.aml.ctr_threshold'],
                'default' => '2000000',
                'min' => 1000,
                'max' => 1000000000,
            ],
            'finance.aml_hold_when_uncovered' => [
                'group' => 'finance',
                'type' => 'bool',
                'label_ar' => 'تعليق النوع المالي تلقائياً إن غابت عنه قواعد AML النشطة',
                'help_ar' => 'حارس أمان مصرفي: يمنع مرور نوع معاملات محمي بلا تغطية قواعد.',
                'config' => ['amial.aml.hold_when_uncovered'],
                'default' => true,
            ],
            'finance.admin_idle_minutes' => [
                'group' => 'finance',
                'type' => 'int',
                'label_ar' => 'مهلة خمول جلسة لوحة الإدارة (دقائق)',
                'help_ar' => 'تسجيل خروج تلقائي للمشرف الخامل (5 دقائق فأكثر).',
                'config' => ['amial.admin_idle_minutes'],
                'default' => 30,
                'min' => 5,
                'max' => 240,
            ],

            // ==================== 6. الحارس الأمني (Security Sentinel) ====================
            'sentinel.enabled' => [
                'group' => 'sentinel',
                'type' => 'bool',
                'label_ar' => 'تفعيل الحارس الأمني (Security Sentinel)',
                'help_ar' => 'المفتاح الرئيسي لفحص الطلبات المشبوهة.',
                'config' => ['security_sentinel.enabled'],
                'default' => true,
            ],
            'sentinel.mode' => [
                'group' => 'sentinel',
                'type' => 'enum',
                'label_ar' => 'وضع عمل الحارس الأمني',
                'help_ar' => 'monitor: رصد وتسجيل فقط؛ block: حظر فعلي للطلبات المتجاوزة لعتبة الحظر.',
                'config' => ['security_sentinel.mode'],
                'options' => [
                    'monitor' => 'رصد وتسجيل فقط (monitor)',
                    'block' => 'حظر فعلي للتهديدات (block)',
                ],
                'default' => 'monitor',
            ],
            'sentinel.warning_threshold' => [
                'group' => 'sentinel',
                'type' => 'int',
                'label_ar' => 'عتبة التحذير الأمني (1-100)',
                'help_ar' => 'الدرجة التي يُصنّف عندها الحدث تحذيراً.',
                'config' => ['security_sentinel.warning_threshold'],
                'default' => 40,
                'min' => 1,
                'max' => 100,
            ],
            'sentinel.block_threshold' => [
                'group' => 'sentinel',
                'type' => 'int',
                'label_ar' => 'عتبة الحظر الأمني (1-100)',
                'help_ar' => 'الدرجة التي يُحظر عندها الطلب في وضع الحظر الفعلي.',
                'config' => ['security_sentinel.block_threshold'],
                'default' => 80,
                'min' => 1,
                'max' => 100,
            ],
            'sentinel.whitelist_ips' => [
                'group' => 'sentinel',
                'type' => 'csv_list',
                'label_ar' => 'عناوين IP الموثوقة المستثناة (Whitelist)',
                'help_ar' => 'عناوين الخوادم الداخلية والوكيل العكسي (مثل 10.0.1.1) لمنع الإنذارات الكاذبة.',
                'config' => ['security_sentinel.whitelist_ips'],
                'default' => [],
            ],
            'sentinel.auto_block_enabled' => [
                'group' => 'sentinel',
                'type' => 'bool',
                'label_ar' => 'تفعيل الحظر التلقائي لعناوين IP المتكررة',
                'help_ar' => 'يحظر العنوان تلقائياً عند تكرار الأحداث الحرجة ضمن نافذة الرصد.',
                'config' => ['security_sentinel.auto_block.enabled'],
                'default' => true,
            ],
            'sentinel.auto_block_threshold' => [
                'group' => 'sentinel',
                'type' => 'int',
                'label_ar' => 'عدد الأحداث الحرجة لتفعيل الحظر التلقائي',
                'help_ar' => 'عدد التكرارات من نفس العنوان قبل حظره تلقائياً.',
                'config' => ['security_sentinel.auto_block.threshold'],
                'default' => 5,
                'min' => 1,
                'max' => 1000,
            ],
            'sentinel.auto_block_window_minutes' => [
                'group' => 'sentinel',
                'type' => 'int',
                'label_ar' => 'نافذة احتساب التكرار للحظر التلقائي (دقائق)',
                'help_ar' => 'الفترة الزمنية لاحتساب تكرار الأحداث الحرجة.',
                'config' => ['security_sentinel.auto_block.window_minutes'],
                'default' => 60,
                'min' => 1,
                'max' => 1440,
            ],
            'sentinel.auto_block_duration_minutes' => [
                'group' => 'sentinel',
                'type' => 'int',
                'label_ar' => 'مدة الحظر التلقائي للعنوان المخالف (دقائق)',
                'help_ar' => 'الافتراضي 1440 دقيقة (24 ساعة).',
                'config' => ['security_sentinel.auto_block.duration_minutes'],
                'default' => 1440,
                'min' => 5,
                'max' => 43200,
            ],
            'sentinel.require_dart_client' => [
                'group' => 'sentinel',
                'type' => 'bool',
                'label_ar' => 'إلزام بصمة عميل تطبيق Flutter (Dart Client Guard)',
                'help_ar' => 'حارس إضافي لرفض الطلبات غير القادمة من تطبيق أميال.',
                'config' => ['amial.security.require_dart_client'],
                'default' => false,
            ],

            // ==================== 7. قنوات الإنذار التشغيلي ====================
            'alerts.ops_emails' => [
                'group' => 'alerts',
                'type' => 'csv_list',
                'label_ar' => 'عناوين البريد الإلكتروني للإنذارات التشغيلية الحرجة',
                'help_ar' => 'تستقبل تنبيهات المصالحة الليلية والأعطال الحرجة عبر Resend/Mail (يعالج عطل ops.alert_channel_missing).',
                'config' => ['amial.reconciliation.alert_emails'],
                'default' => [],
            ],
            'alerts.ops_whatsapp_numbers' => [
                'group' => 'alerts',
                'type' => 'csv_list',
                'label_ar' => 'أرقام واتساب للإنذارات التشغيلية (مفصولة بفاصلة)',
                'help_ar' => 'تستقبل تنبيهات المصالحة والأعطال عبر بوابة واتساب المفعّلة.',
                'config' => ['amial.reconciliation.alert_numbers'],
                'default' => [],
            ],
            'alerts.reconciliation_threshold' => [
                'group' => 'alerts',
                'type' => 'decimal_str',
                'label_ar' => 'عتبة فرق المصالحة المثير للإنذار',
                'help_ar' => 'الفروق الأقل من هذا الكسر لا تثير إنذاراً ليلياً.',
                'config' => ['amial.reconciliation.alert_threshold'],
                'default' => '0.01',
                'min' => 0,
                'max' => 10000,
            ],
            'alerts.sentinel_webhook_url' => [
                'group' => 'alerts',
                'type' => 'secret',
                'is_secret' => true,
                'label_ar' => 'رابط Webhook لتنبيهات الحارس الأمني (Slack/Telegram - مشفّر)',
                'help_ar' => 'يُحفظ مشفّراً؛ اتركه فارغاً للاحتفاظ بالرابط الحالي.',
                'config' => ['security_sentinel.alerts.webhook_url'],
                'default' => '',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function safeStoredRows(): array
    {
        try {
            if (! Schema::hasTable('operational_settings')) {
                return [];
            }

            return $this->storedRows();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function storedRows(): array
    {
        $loader = static function (): array {
            $items = DB::table('operational_settings')->get();
            $map = [];
            foreach ($items as $item) {
                $map[(string) $item->key] = [
                    'key' => (string) $item->key,
                    'group_key' => (string) $item->group_key,
                    'value_type' => (string) $item->value_type,
                    'is_secret' => (bool) $item->is_secret,
                    'value_json' => $item->value_json,
                    'secret_ciphertext' => $item->secret_ciphertext,
                    'secret_hint' => $item->secret_hint,
                    'version' => (int) $item->version,
                    'updated_by' => $item->updated_by !== null ? (int) $item->updated_by : null,
                    'reason' => $item->reason,
                    'updated_at' => $item->updated_at,
                ];
            }

            return $map;
        };

        try {
            return Cache::remember(self::CACHE_KEY, 300, $loader);
        } catch (\Throwable) {
            return $loader();
        }
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<string, mixed>  $row
     */
    private function hydrateStoredValue(string $key, array $def, array $row): mixed
    {
        if (! empty($def['is_secret'])) {
            if (empty($row['secret_ciphertext'])) {
                return null;
            }

            return $this->decryptSecret($key, (string) $row['secret_ciphertext']);
        }

        if ($row['value_json'] === null) {
            return $this->defaultValue($def);
        }

        return json_decode((string) $row['value_json'], true);
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function defaultValue(array $def, mixed $fallback = null): mixed
    {
        $targets = (array) ($def['config'] ?? []);
        if ($targets !== []) {
            $current = config($targets[0]);
            if ($current !== null) {
                return $current;
            }
        }

        return $def['default'] ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function formatForForm(array $def, mixed $value): mixed
    {
        if (($def['type'] ?? '') === 'csv_list') {
            if (is_array($value)) {
                return implode(', ', $value);
            }

            return (string) ($value ?? '');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function validateAndNormalize(string $key, array $def, mixed $raw): mixed
    {
        $type = (string) $def['type'];
        $label = (string) ($def['label_ar'] ?? $key);

        if (! empty($def['is_secret'])) {
            $str = trim((string) $raw);
            if ($str === '__CLEAR__') {
                return '__CLEAR__';
            }
            if (mb_strlen($str) > 2048) {
                throw ValidationException::withMessages([
                    $key => ["قيمة «{$label}» تتجاوز الطول المسموح."],
                ]);
            }

            return $str;
        }

        return match ($type) {
            'bool' => $this->normalizeBool($key, $label, $raw),
            'int' => $this->normalizeInt($key, $label, $def, $raw),
            'decimal_str' => $this->normalizeDecimalString($key, $label, $def, $raw),
            'enum' => $this->normalizeEnum($key, $label, $def, $raw),
            'csv_list' => $this->normalizeCsvList($key, $label, $raw),
            default => $this->normalizeString($key, $label, $def, $raw),
        };
    }

    private function normalizeBool(string $key, string $label, mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (in_array($raw, [1, '1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($raw, [0, '0', 'false', 'off', 'no', '', null], true)) {
            return false;
        }

        throw ValidationException::withMessages([
            $key => ["قيمة الحقل «{$label}» يجب أن تكون منطقية (نعم/لا)."],
        ]);
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function normalizeInt(string $key, string $label, array $def, mixed $raw): int
    {
        if ($raw === '' || $raw === null || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» يجب أن تكون عدداً صحيحاً."],
            ]);
        }
        $val = (int) $raw;
        if (isset($def['min']) && $val < (int) $def['min']) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» لا يجوز أن تقل عن {$def['min']}."],
            ]);
        }
        if (isset($def['max']) && $val > (int) $def['max']) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» لا يجوز أن تتجاوز {$def['max']}."],
            ]);
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function normalizeDecimalString(string $key, string $label, array $def, mixed $raw): string
    {
        $str = trim((string) $raw);
        if ($str === '' || ! preg_match('/^\d+(\.\d{1,6})?$/', $str)) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» يجب أن تكون رقماً مالياً موجباً صالحاً."],
            ]);
        }
        $num = (float) $str;
        if (isset($def['min']) && $num < (float) $def['min']) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» لا يجوز أن تقل عن {$def['min']}."],
            ]);
        }
        if (isset($def['max']) && $num > (float) $def['max']) {
            throw ValidationException::withMessages([
                $key => ["قيمة «{$label}» لا يجوز أن تتجاوز {$def['max']}."],
            ]);
        }

        return $str;
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function normalizeEnum(string $key, string $label, array $def, mixed $raw): string
    {
        $val = trim((string) $raw);
        $allowed = array_keys((array) ($def['options'] ?? []));
        if (! in_array($val, $allowed, true)) {
            throw ValidationException::withMessages([
                $key => ["القيمة المختارة في «{$label}» غير مدعومة."],
            ]);
        }

        return $val;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeCsvList(string $key, string $label, mixed $raw): array
    {
        $items = is_array($raw)
            ? $raw
            : (preg_split('/[\s,;]+/u', trim((string) $raw)) ?: []);

        $cleaned = [];
        foreach ($items as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed === '') {
                continue;
            }
            if (mb_strlen($trimmed) > 160) {
                throw ValidationException::withMessages([
                    $key => ["أحد العناصر في «{$label}» يتجاوز الطول المسموح."],
                ]);
            }
            if ($key === 'alerts.ops_emails' && ! filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages([
                    $key => ["عنوان البريد «{$trimmed}» في «{$label}» غير صالح."],
                ]);
            }
            $cleaned[] = $trimmed;
        }

        return array_values(array_unique($cleaned));
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function normalizeString(string $key, string $label, array $def, mixed $raw): string
    {
        $str = trim((string) ($raw ?? ''));
        $nullable = (bool) ($def['nullable'] ?? false);
        if ($str === '' && ! $nullable) {
            throw ValidationException::withMessages([
                $key => ["حقل «{$label}» مطلوب ولا يقبل قيمة فارغة."],
            ]);
        }
        $maxLen = (int) ($def['max_len'] ?? 255);
        if (mb_strlen($str) > $maxLen) {
            throw ValidationException::withMessages([
                $key => ["حقل «{$label}» لا يجوز أن يتجاوز {$maxLen} حرفاً."],
            ]);
        }

        return $str;
    }

    private function encryptSecret(string $key, string $plaintext): string
    {
        $derivedKey = $this->deriveEncryptionKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'amial-op-setting:' . $key,
            16
        );

        if ($ciphertext === false) {
            throw new \RuntimeException('Failed to encrypt operational secret.');
        }

        return base64_encode(json_encode([
            'v' => 1,
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'ct' => base64_encode($ciphertext),
        ], JSON_THROW_ON_ERROR));
    }

    private function decryptSecret(string $key, string $encoded): ?string
    {
        $envelope = json_decode((string) base64_decode($encoded, true), true);
        if (! is_array($envelope) || ! isset($envelope['iv'], $envelope['tag'], $envelope['ct'])) {
            return null;
        }

        $iv = base64_decode((string) $envelope['iv'], true);
        $tag = base64_decode((string) $envelope['tag'], true);
        $ct = base64_decode((string) $envelope['ct'], true);
        if ($iv === false || $tag === false || $ct === false) {
            return null;
        }

        $plain = openssl_decrypt(
            $ct,
            self::CIPHER,
            $this->deriveEncryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'amial-op-setting:' . $key
        );

        return $plain === false ? null : $plain;
    }

    private function deriveEncryptionKey(): string
    {
        $appKey = (string) config('app.key', '');
        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded !== false && strlen($decoded) >= 16) {
                $appKey = $decoded;
            }
        }

        if ($appKey === '') {
            throw new \RuntimeException('APP_KEY is required for operational secret encryption.');
        }

        return hash_hkdf('sha256', $appKey, 32, 'amial-operational-settings-aes-256-gcm');
    }

    public function maskSecret(string $secret): string
    {
        $trimmed = trim($secret);
        if ($trimmed === '') {
            return '';
        }
        $len = mb_strlen($trimmed);
        if ($len <= 6) {
            return '••••••';
        }

        return '••••' . mb_substr($trimmed, -4);
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function summarizeExisting(string $key, array $def, ?object $existing): string
    {
        if (! empty($def['is_secret'])) {
            if ($existing !== null && ! empty($existing->secret_hint)) {
                return 'secret:' . $existing->secret_hint;
            }
            $default = $this->defaultValue($def);

            return (is_string($default) && trim($default) !== '')
                ? 'env:' . $this->maskSecret($default)
                : '[UNSET]';
        }

        if ($existing !== null && $existing->value_json !== null) {
            return $this->summarizeValue(json_decode((string) $existing->value_json, true));
        }

        return $this->summarizeValue($this->defaultValue($def));
    }

    private function summarizeValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '[]';
        }

        return mb_substr((string) ($value ?? ''), 0, 200);
    }
}
