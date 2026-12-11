<?php

namespace App\Services\Messaging;

use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AMIAL-OPERATIONAL-CONFIG-001 — إدارة بوابات SMS/واتساب من اللوحة.
 *
 * - الأسرار كتابةٌ فقط: لا تُعاد للمتصفح، والحقل الفارغ يعني «أبقِ الحالي».
 * - كل تعديل يُوثَّق بسبب في سجل التدقيق الحرج.
 * - smsgate وresend تُدار من RuntimeConfigService (مفاتيح مشفّرة) لا من هنا.
 */
class MessagingProviderAdminService
{
    /** مزوّدون إعداداتهم في RuntimeConfigService لا في addon_settings. */
    public const RUNTIME_MANAGED = ['smsgate', 'resend'];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AuditService $audit,
    ) {}

    public static function isSecretField(string $field): bool
    {
        return (bool) preg_match('/(token|secret|password|api_key|auth_key|^sid$)/i', $field);
    }

    public static function mask(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return mb_strlen($value) <= 6 ? '••••••' : '••••' . mb_substr($value, -4);
    }

    /** @return list<array<string,mixed>> */
    public function catalog(): array
    {
        $out = [];
        foreach ($this->registry->all() as $provider) {
            $runtime = in_array($provider->key(), self::RUNTIME_MANAGED, true)
                || ! $provider instanceof AbstractProvider;

            $row = [
                'key' => $provider->key(),
                'channel' => $provider->channel(),
                'priority' => $provider->priority(),
                'enabled' => $provider->isEnabled(),
                'managed_by' => $runtime ? 'runtime_config' : 'addon_settings',
                'status' => false,
                'fields' => [],
            ];

            if (! $runtime) {
                /** @var AbstractProvider $provider */
                $stored = $provider->adminStoredConfig();
                $row['status'] = (int) ($stored['status'] ?? 0) === 1;
                $required = $provider->adminRequiredKeys();
                foreach ($provider->adminConfigKeys() as $field) {
                    $secret = self::isSecretField($field);
                    $value = (string) ($stored[$field] ?? '');
                    $row['fields'][] = [
                        'key' => $field,
                        'required' => in_array($field, $required, true),
                        'secret' => $secret,
                        'configured' => trim($value) !== '',
                        'hint' => $secret ? self::mask($value) : null,
                        'value' => $secret ? null : $value,
                    ];
                }
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed> صف الكتالوج بعد الحفظ (مقنّع)
     */
    public function update(string $channel, string $key, bool $status, array $fields, string $reason, ?int $actorId, ?string $ip = null): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => ['اكتب سبباً تشغيلياً واضحاً (5 أحرف على الأقل).']]);
        }

        $provider = null;
        foreach ($this->registry->all() as $p) {
            if ($p->key() === $key && $p->channel() === $channel) {
                $provider = $p;
                break;
            }
        }
        if ($provider === null) {
            throw ValidationException::withMessages(['provider' => ['المزوّد غير معروف.']]);
        }
        if (in_array($key, self::RUNTIME_MANAGED, true) || ! $provider instanceof AbstractProvider) {
            throw ValidationException::withMessages(['provider' => ['هذا المزوّد يُدار من «الإعدادات التشغيلية» (مفاتيح مشفّرة).']]);
        }

        $allowed = $provider->adminConfigKeys();
        $type = $provider->adminSettingsType();

        DB::transaction(function () use ($provider, $key, $type, $allowed, $fields, $status, $reason, $actorId, $ip, $channel) {
            $row = Setting::where('key_name', $key)->where('settings_type', $type)->lockForUpdate()->first();
            $existing = (array) ($row?->live_values ?? []);
            $next = $existing;
            $changed = [];

            foreach ($allowed as $field) {
                if (! array_key_exists($field, $fields)) {
                    continue;
                }
                $value = trim((string) ($fields[$field] ?? ''));
                if (mb_strlen($value) > 2000) {
                    throw ValidationException::withMessages([$field => ['القيمة أطول من المسموح.']]);
                }
                if (self::isSecretField($field) && $value === '') {
                    continue; // كتابة فقط: الفارغ يُبقي السر الحالي
                }
                if (($existing[$field] ?? null) !== $value) {
                    $changed[] = $field;
                }
                $next[$field] = $value;
            }

            if ($status) {
                foreach ($provider->adminRequiredKeys() as $required) {
                    if (trim((string) ($next[$required] ?? '')) === '') {
                        throw ValidationException::withMessages([$required => ["لا يمكن تفعيل المزوّد قبل ضبط الحقل المطلوب «{$required}»."]]);
                    }
                }
            }

            $beforeStatus = (int) ($existing['status'] ?? 0);
            $next['status'] = $status ? 1 : 0;

            Setting::updateOrCreate(
                ['key_name' => $key, 'settings_type' => $type],
                [
                    'live_values' => $next,
                    'test_values' => $next,
                    'mode' => 'live',
                    'is_active' => $next['status'],
                ]
            );

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $actorId,
                'subject_type' => 'messaging_provider',
                'subject_id' => $channel . ':' . $key,
                'action' => 'MESSAGING_PROVIDER_UPDATED',
                'decision_code' => $status ? 'PROVIDER_ENABLED' : 'PROVIDER_DISABLED',
                'reason' => $reason,
                'severity' => 'warning',
                'context' => [
                    'changed_fields' => $changed,
                    'status_before' => $beforeStatus,
                    'status_after' => $next['status'],
                    'ip' => $ip,
                ],
            ]);
        });

        foreach ($this->catalog() as $row) {
            if ($row['key'] === $key && $row['channel'] === $channel) {
                return $row;
            }
        }

        return [];
    }
}
