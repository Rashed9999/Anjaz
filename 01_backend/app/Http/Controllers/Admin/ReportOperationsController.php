<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\Reporting\ReportDigestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ReportOperationsController extends Controller
{
    public const TOPICS = [
        'liquidity' => 'السيولة',
        'transaction-exceptions' => 'الاستثناءات المالية',
        'merchant-portfolio' => 'التجار',
        'subscriptions' => 'الاشتراكات',
        'kyc-pipeline' => 'التحقق من الهوية',
        'support-operations' => 'الدعم',
        'auth-security' => 'أمان المصادقة',
        'system-health-history' => 'صحة المنصة',
        'reconciliation' => 'المطابقة',
        'email-otp' => 'رموز التحقق',
        'queue-operations' => 'الطوابير',
    ];

    public function review(Request $request)
    {
        $data = $request->validate([
            'topic' => ['required', Rule::in(array_keys(self::TOPICS))],
            'reference' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'state' => 'required|in:open,investigating,escalated,closed',
            'revision' => 'required|integer|min:0',
            'note' => 'required|string|min:12|max:500',
        ]);

        return DB::transaction(function () use ($request, $data) {
            $key = ['topic' => $data['topic'], 'reference' => $data['reference']];
            $actor = $request->user()->id;
            $query = DB::table('report_reviews')->where($key);
            $before = $query->lockForUpdate()->first();
            if ((int) ($before->revision ?? 0) !== (int) $data['revision']) {
                return back()->withErrors(['review' => 'تغيّرت الحالة أو سبق فتحها. راجع قائمة المتابعة.']);
            }
            $allowed = match ($before->state ?? null) {
                null, 'closed' => ['open'],
                'open' => ['investigating', 'escalated'],
                'escalated' => ['investigating'],
                default => ['escalated', 'closed'],
            };
            abort_unless(in_array($data['state'], $allowed, true), 409);
            if ($data['state'] === 'closed' && (int) $before->owner_id !== (int) $actor) {
                abort(403);
            }
            $changes = [
                'state' => $data['state'], 'note' => $data['note'], 'owner_id' => $actor,
                'revision' => (int) $data['revision'] + 1, 'updated_at' => now(),
            ];
            if ($before) {
                $query->update($changes);
            } else {
                if (! DB::table('report_reviews')->insertOrIgnore($key + $changes + ['created_at' => now()])) {
                    return back()->withErrors(['review' => 'سبق فتح الحالة. راجع سجل المتابعة.']);
                }
            }
            $this->audit($request, 'REPORT_REVIEW', $data['state'], $data['note'],
                $key + ['previous' => $before?->state, 'revision' => $changes['revision']]);

            return back()->with('success', 'حُفظت المتابعة. حالة التحقيق مستقلة عن حالة المعاملة الأصلية.');
        }, 3);
    }

    public function matchNow(Request $request)
    {
        $reason = $request->validate(['reason' => 'required|string|min:12|max:500'])['reason'];
        $lock = Cache::lock('amial:reports:manual-reconciliation', 900);
        if (! $lock->get()) {
            return back()->withErrors(['match' => 'توجد مطابقة يدوية قيد التنفيذ.']);
        }
        try {
            $this->audit($request, 'REPORT_RECONCILE', 'STARTED', $reason);
            $exit = Artisan::call('amial:reconcile-nightly', ['--quiet-alerts' => true]);
            if ($exit !== 0) {
                return back()->withErrors(['match' => 'تعذرت المطابقة. راجع سجل التشغيل.']);
            }

            return back()->with('success', 'اكتمل فحص المطابقة. راجع الفروقات في سجل المطابقات.');
        } finally {
            $lock->release();
        }
    }

    public function digest(Request $request, ReportDigestService $service)
    {
        $data = $request->validate([
            'frequency' => 'required|in:off,daily,weekly,monthly',
            'local_time' => 'required|date_format:H:i',
            'operation' => 'required|in:save,generate',
        ]);
        $generate = $data['operation'] === 'generate';
        $frequency = $data['frequency'];
        $summary = $generate ? $service->generate($frequency) : null;

        DB::transaction(function () use ($request, $service, $frequency, $data, $summary) {
            $fields = ['updated_at' => now()];
            if ($summary) {
                $fields += ['summary' => encrypt($summary), 'generated_at' => now(), 'failed_at' => null];
            } else {
                $fields += [
                    'frequency' => $frequency, 'local_time' => $data['local_time'],
                    'next_run' => $service->next($frequency, $data['local_time']),
                ];
            }
            DB::table('report_digests')->upsert([
                $fields + ['user_id' => $request->user()->id, 'frequency' => 'off',
                    'local_time' => $data['local_time'], 'created_at' => now()],
            ], ['user_id'], array_keys($fields));
            $this->audit($request, 'REPORT_DIGEST', strtoupper($data['operation']), 'إدارة الملخص الشخصي', $data);
        });

        return back()->with('digest_saved', true)->with('success', $generate ? 'أُعدّ الملخص داخل اللوحة.' : 'حُفظت جدولة الملخص الشخصي.');
    }

    public function download(Request $request)
    {
        $payload = DB::table('report_digests')->where('user_id', $request->user()->id)->value('summary');
        abort_unless($payload, 404);
        $summary = decrypt($payload);
        $this->audit($request, 'REPORT_DIGEST', 'EXPORT', 'تصدير الملخص الشخصي');

        return response()->streamDownload(function () use ($summary) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['من', 'إلى', 'المؤشر', 'العملة', 'القيمة'], ',', '"', '');
            foreach ($summary['rows'] as [$label, $currency, $value]) {
                $currency = preg_match('/^[A-Z0-9]{2,12}$/', $currency) ? $currency : '';
                fputcsv($file, [$summary['from'], $summary['to'], $label, $currency, $value], ',', '"', '');
            }
            fclose($file);
        }, 'amial-summary.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function audit(Request $request, string $action, string $decision, string $reason, array $context = []): void
    {
        app(AuditService::class)->recordCritical([
            'actor_type' => 'admin', 'actor_user_id' => $request->user()->id,
            'subject_type' => 'reporting_center', 'subject_id' => $context['reference'] ?? (string) $request->user()->id,
            'action' => $action, 'decision_code' => strtoupper($decision),
            'reason' => $reason, 'severity' => 'info', 'context' => $context,
        ]);
    }
}
