<?php

namespace App\Http\Controllers\Admin;

use App\Models\AccountRecoveryRequest;
use App\Models\AmialNotification;
use App\Models\AuditDecision;
use App\Models\WithdrawRequest;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EvidenceRequestController
{
    public function store(Request $request, string $kind, string $reference): RedirectResponse
    {
        $data = $request->validate([
            'missing' => 'required|in:identity,receipt,ownership,legibility',
            'internal' => 'required|string|min:5|max:240',
            'due' => 'required|date_format:Y-m-d|after_or_equal:today',
            'revision' => 'required|integer|min:0',
        ]);
        $document = match ($data['missing']) {
            'identity' => 'إثبات الهوية',
            'receipt' => 'سند العملية',
            'ownership' => 'إثبات الملكية',
            'legibility' => 'نسخة واضحة من المستند',
        };

        return DB::transaction(function () use ($kind, $reference, $request, $data, $document) {
            $withdraw = $kind === 'withdraw';
            $subject = $withdraw
                ? WithdrawRequest::whereKey($reference)->lockForUpdate()->firstOrFail()
                : AccountRecoveryRequest::where('request_ulid', $reference)->lockForUpdate()->firstOrFail();
            $pending = $withdraw ? $subject->request_status === 'pending' : $subject->status === 'pending_review';
            $latest = AuditDecision::where('subject_type', $kind)->where('subject_id', $reference)
                ->where('action', 'REQUEST_EVIDENCE')->max('id');
            if (!$pending || (int) $latest !== (int) $data['revision']) {
                return back()->withErrors(['evidence' => 'تغيّر الطلب أو سبق إرسال الإشعار. حدّث الصفحة.']);
            }
            $body = "يرجى استكمال {$document} عبر قنوات الدعم الرسمية قبل نهاية يوم {$data['due']}. لا تشارك رمز الدخول أو التحقق.";
            AmialNotification::create([
                'user_id' => $subject->user_id, 'type' => 'evidence_request',
                'title' => $withdraw ? 'استكمال طلب السحب' : 'استكمال طلب استعادة الحساب',
                'body' => $body, 'data' => ['reference' => $reference, 'kind' => $kind],
            ]);
            app(AuditService::class)->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $request->user()->id,
                'subject_type' => $kind, 'subject_id' => $reference,
                'action' => 'REQUEST_EVIDENCE', 'decision_code' => 'AWAITING_EVIDENCE',
                'reason' => $data['internal'], 'context' => ['document' => $document, 'due' => $data['due']],
            ]);
            return back()->with('success', 'سُجل الإشعار في صندوق العميل دون تغيير حالة الطلب.');
        }, 3);
    }
}
