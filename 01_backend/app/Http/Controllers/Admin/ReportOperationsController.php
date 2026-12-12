<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\Reporting\ReportDigestService;
use Illuminate\Http\Request;
use App\Services\Reconciliation\ManualReconciliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ReportOperationsController extends Controller
{
    public const TOPICS = [
        'liquidity' => 'السيولة',
        'fees-commissions' => 'الرسوم والعمولات',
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
            'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:today',
            'owner_id' => 'nullable|integer|min:1',
            'inventory_branch' => 'nullable|integer|min:1',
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
            $owner = $actor;
            if (!empty($data['owner_id']) && $data['state'] !== 'closed') {
                $person = \App\Models\User::find($data['owner_id']);
                if (!$person || (int) $person->type !== ADMIN_TYPE || !$person->is_active
                    || !$person->hasPlatformPermission('platform.settings.update')
                    || !$person->hasPlatformPermission('platform.reports.view')) {
                    return back()->withErrors(['review' => 'اختر مسؤولًا يملك صلاحيات متابعة التقارير.']);
                }
                $owner = $person->id;
            }
            $notifyBranch = !empty($data['inventory_branch']);
            if ($notifyBranch) {
                $branch = \App\Models\Agent\AgentBranch::findOrFail($data['inventory_branch']);
                $expected = 'custody-'.$branch->agent_user_id.'-'.now()->format('Ymd').'-'.$branch->id;
                abort_unless($data['reference'] === $expected && $data['topic'] === 'reconciliation'
                    && $data['state'] === 'open' && !empty($data['due_on']), 422);
            }
            $changes = [
                'state' => $data['state'], 'note' => $data['note'], 'owner_id' => $owner,
                'due_on' => $data['due_on'] ?? $before?->due_on,
                'revision' => (int) $data['revision'] + 1, 'updated_at' => now(),
            ];
            if ($before) {
                $query->update($changes);
            } else {
                if (! DB::table('report_reviews')->insertOrIgnore($key + $changes + ['created_at' => now()])) {
                    return back()->withErrors(['review' => 'سبق فتح الحالة. راجع سجل المتابعة.']);
                }
            }
            if ($notifyBranch) {
                \App\Models\AmialNotification::create([
                    'user_id' => $branch->agent_user_id, 'type' => 'inventory_request',
                    'title' => 'طلب إثبات جرد',
                    'body' => 'يرجى تقديم إثبات الجرد للفرع #'.$branch->id.' عبر الدعم حتى '.$data['due_on'],
                    'data' => ['reference' => $expected],
                ]);
            }
            $this->audit($request, 'REPORT_REVIEW', $data['state'], $data['note'],
                $key + ['previous' => $before?->state, 'due_on' => $changes['due_on'], 'owner' => $owner, 'revision' => $changes['revision']]);

            return back()->with('success', 'حُفظت المتابعة. حالة التحقيق مستقلة عن حالة المعاملة الأصلية.');
        }, 3);
    }

    public function matchNow(Request $request, ManualReconciliation $manual)
    {
        $reason = $request->validate(['reason' => 'required|string|min:12|max:500'])['reason'];
        $summary = $manual->run($request->user()->id, 'full', $reason);
        if ($summary === null) {
            return back()->withErrors(['match' => 'توجد مطابقة يدوية قيد التنفيذ.']);
        }

        $outcome = $summary['status'] === 'clean' ? 'لم تُرصد فروق' : 'توجد فروق تتطلب المراجعة';

        return back()->with('success', $outcome.' — عدد المحافظ المفحوصة '.$summary['checked'].'، المختلفة '.$summary['diverged']);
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

    public function watch(Request $request)
    {
        $data = $request->validate([
            'currency' => ['required', Rule::in(\App\Support\Money\Currencies::codes())],
            'warning_pct' => 'required|integer|min:101|max:1000',
            'critical_pct' => 'required|integer|min:100|lt:warning_pct',
            'revision' => 'required|integer|min:0',
            'enabled' => 'required|boolean',
            'external' => 'required|boolean',
            'reason' => 'required|string|min:12|max:500',
        ]);

        return DB::transaction(function () use ($data, $request) {
            $query = DB::table('liquidity_watches')->where('currency', $data['currency']);
            $old = $query->lockForUpdate()->first();
            $fields = [
                'updated_by' => $request->user()->id, 'updated_at' => now(),
                'revision' => (int) $data['revision'] + 1,
                'level' => null, 'coverage' => null, 'checked_at' => null,
                'attempted_at' => null, 'delivered' => null,
            ] + array_intersect_key($data, array_flip(['currency', 'warning_pct', 'critical_pct', 'enabled', 'external']));
            $saved = $old
                ? $query->where('revision', $data['revision'])->update($fields)
                : ((int) $data['revision'] === 0 && DB::table('liquidity_watches')
                    ->insertOrIgnore($fields + ['created_at' => now()]));
            if (! $saved) {
                return back()->withErrors(['watch' => 'تغيرت إعدادات العملة. راجع القيم الجديدة.']);
            }
            $this->audit($request, 'LIQUIDITY_WATCH', 'SAVED', $data['reason'], [
                'reference' => $data['currency'], 'previous' => (array) $old, 'current' => $fields,
            ]);

            return back()->with('success', 'حُفظت مراقبة '.$data['currency'].'، تسري عند الفحص المجدول التالي.')
                ->with('watch_saved', $data['currency']);
        }, 3);
    }

    public function download(Request $request)
    {
        $payload = DB::table('report_digests')->where('user_id', $request->user()->id)->value('summary');
        abort_unless($payload, 404);
        $summary = decrypt($payload);
        $format = pathinfo($request->path(), PATHINFO_EXTENSION);
        $this->audit($request, 'REPORT_DIGEST', 'EXPORT', 'تصدير الملخص الشخصي', ['format' => $format]);
        if ($format === 'pdf') {
            $key = 'report-digest-v1:'.$request->user()->id.':'.hash('sha256', $payload);
            $bytes = app(\App\Services\PdfCacheService::class)->remember($key, static function () use ($summary): string {
                $html = view('admin-views.amial.reporting-center.digest-pdf', compact('summary'))->render();

                return \App\Support\ArabicPdf::render($html, ['format' => 'A4', 'margin' => 12]);
            });

            return response($bytes, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Length' => (string) strlen($bytes),
                'Content-Disposition' => 'attachment; filename="amial-summary.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($format === 'xlsx') {
            $rows = collect($summary['rows'])->map(fn ($row) => [
                'من' => $summary['from'], 'إلى' => $summary['to'],
                'المؤشر' => $row[0], 'العملة' => $row[1], 'القيمة' => $row[2],
            ]);

            $response = (new \Rap2hpoutre\FastExcel\FastExcel($rows))->download('amial-summary.xlsx');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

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
