<?php

namespace App\Services\Treasury;

use App\Models\User;
use App\Services\AuditService;
use App\Services\OwnerActionPolicy;
use App\Services\OwnerDirectiveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **سياسةُ توزيع الأرباح صارت في اللوحة لا في env.**
 *
 * كان تشغيلُ توزيع الأرباح يتطلّب ثلاثة مفاتيح بيئة (`AMIAL_PROFIT_*`):
 * مفتاحُ تشغيل، وحدُّ احتياطيٍّ أدنى، ومرجعُ المستفيد. والنتيجةُ العمليّة:
 * زرُّ التوزيع موجودٌ و**كلُّ طلبٍ يفشل** برسالة `PROFIT_DISTRIBUTION_DISABLED`
 * أو `PROFIT_BENEFICIARY_NOT_CONFIGURED`، ولا يعرف المالك من اللوحة ما ينقصه
 * ولا كيف يُضبط.
 *
 * فصار الإعدادُ صفًّا في `operational_settings` يُضبط من الشاشة بإثبات المالك،
 * وتُقرأ القيمُ من القاعدة أولًا ثم من config كخلفيّةٍ متوافقة.
 */
final class ProfitDistributionSettings
{
    public const KEY = 'profit.distribution';
    public const CHANGE = 'profit.settings.update';

    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * @return array{enabled:bool, beneficiary:string, reserve:string, revision:int, source:string}
     */
    public function current(): array
    {
        $fallback = [
            'enabled' => (bool) config('amial_profit_distribution.enabled', false),
            'beneficiary' => trim((string) config('amial_profit_distribution.beneficiary_reference', '')),
            'reserve' => trim((string) config('amial_profit_distribution.minimum_reserve', '')),
            'revision' => 0,
            'source' => 'config',
        ];

        if (! Schema::hasTable('operational_settings')) {
            return $fallback;
        }

        $row = DB::table('operational_settings')->where('key', self::KEY)->first();
        if (! $row) {
            return $fallback;
        }

        $value = json_decode((string) $row->value_json, true);
        if (! is_array($value)) {
            return $fallback;
        }

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'beneficiary' => trim((string) ($value['beneficiary'] ?? '')),
            'reserve' => trim((string) ($value['reserve'] ?? '')),
            'revision' => (int) $row->version,
            'source' => 'panel',
        ];
    }

    /** هل الإعداد مكتملٌ وقابلٌ للتشغيل؟ */
    public function readiness(): array
    {
        $s = $this->current();
        $missing = [];
        if (! $s['enabled']) $missing[] = 'التوزيعُ غيرُ مُفعَّل.';
        if ($s['beneficiary'] === '') $missing[] = 'مرجعُ المستفيد (الحساب البنكي/المحفظة التي تُصرف لها الأرباح) غير مضبوط.';
        if ($s['reserve'] === '' || bccomp($s['reserve'], '0', 4) <= 0) $missing[] = 'الاحتياطي الأدنى (الحدُّ الذي لا يُصرف منه) غير مضبوط.';

        return ['ready' => $missing === [], 'missing' => $missing, 'settings' => $s];
    }

    /**
     * ضبطٌ من اللوحة بإثبات مالك (رمز 2FA) وسببٍ مكتوب ونسخةٍ لمنع التعارض.
     */
    public function update(User $actor, array $data, int $revision, string $reason, string $code): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw new \RuntimeException('سبب تغيير سياسة التوزيع مطلوب (10 أحرف على الأقل).');
        }

        $beneficiary = trim((string) ($data['beneficiary'] ?? ''));
        $reserve = trim((string) ($data['reserve'] ?? ''));
        $enabled = (bool) ($data['enabled'] ?? false);

        if ($enabled && ($beneficiary === '' || $reserve === '' || bccomp($reserve, '0', 4) <= 0)) {
            throw new \RuntimeException('لا يُفعَّل التوزيع قبل ضبط المستفيد والاحتياطي الأدنى.');
        }
        if ($beneficiary !== '' && mb_strlen($beneficiary) > 160) {
            throw new \RuntimeException('مرجع المستفيد طويلٌ جدًا (160 حرفًا كحد أقصى).');
        }
        if ($reserve !== '' && ! preg_match('/^\d{1,16}(\.\d{1,4})?$/D', $reserve)) {
            throw new \RuntimeException('الاحتياطي يجب أن يكون رقمًا صحيحًا بخانات عشرية.');
        }

        $subject = ['before' => $this->current(), 'after' => [
            'enabled' => $enabled, 'beneficiary' => $beneficiary, 'reserve' => $reserve,
        ]];

        $directive = app(OwnerDirectiveService::class);
        $proof = $directive->verifyAction($actor, self::CHANGE, $code, $reason, $subject);

        return DB::transaction(function () use ($actor, $enabled, $beneficiary, $reserve, $reason, $revision, $directive, $proof, $subject) {
            $directive->assertActionCurrent($actor, self::CHANGE, $reason, $subject, $proof);

            $row = DB::table('operational_settings')->where('key', self::KEY)->lockForUpdate()->first();
            $currentRevision = (int) ($row->version ?? 0);
            if ($currentRevision !== $revision) {
                throw new \RuntimeException('تغيّرت سياسة التوزيع في هذه اللحظة — حدّث الصفحة وأعد المحاولة.');
            }

            $payload = [
                'enabled' => $enabled,
                'beneficiary' => $beneficiary,
                'reserve' => $reserve,
                'updated_by' => (int) $actor->id,
            ];

            if ($row) {
                DB::table('operational_settings')->where('key', self::KEY)->update([
                    'value_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'value_type' => 'json',
                    'version' => $currentRevision + 1,
                    'reason' => mb_substr($reason, 0, 255),
                    'updated_by' => $actor->id,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('operational_settings')->insert([
                    'key' => self::KEY,
                    'group_key' => 'governance',
                    'value_type' => 'json',
                    'is_secret' => false,
                    'value_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'version' => 1,
                    'reason' => mb_substr($reason, 0, 255),
                    'updated_by' => $actor->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $actor->id,
                'subject_type' => 'treasury_issuance',
                'subject_id' => self::KEY,
                'action' => 'PROFIT_DISTRIBUTION_POLICY_UPDATED',
                'decision_code' => $enabled ? 'ENABLED' : 'DISABLED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'critical',
                'context' => [
                    'action_key' => self::CHANGE,
                    'before' => $subject['before'],
                    'after' => $subject['after'],
                ],
            ]);

            return ['revision' => $currentRevision + 1] + $payload;
        }, 3);
    }
}
