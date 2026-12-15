<?php

namespace App\Services;

use App\Jobs\SendAmialNotificationPushJob;
use App\Models\AmialNotification;
use App\Models\User;
use App\Models\WrongTransferClaim;
use Illuminate\Support\Facades\DB;

/** Financial notices are persisted with the claim transaction; push follows commit. */
final class WrongTransferNoticeService
{
    public const TYPE = 'wrong_transfer_claim_notice';

    public function both(WrongTransferClaim $claim, string $event, string $amount): void
    {
        if (DB::transactionLevel() === 0) throw new \LogicException('Claim notice requires transaction');
        $due = $claim->outstanding();
        $amount = MoneyService::normalize($amount);
        foreach (['claimant', 'recipient'] as $party) {
            $sender = $party === 'claimant';
            [$title, $body] = match ($event) {
                'opened' => ['فتح مطالبة تحويل خاطئ', 'فُتحت مطالبة للتحقيق. المبلغ المحجوز احترازياً: '.$amount.' ريال. لا يعني الحجز ثبوت المطالبة.'],
                'resolved' => ['قرار مطالبة تحويل خاطئ', ($sender ? 'أضيف إلى محفظتك ' : 'خُصم من محجوز محفظتك ').$amount.' ريال بعد اعتماد المطالبة. الذمة المتبقية: '.$due.' ريال.'],
                'voluntary_settlement' => ['سداد اختياري لمطالبة تحويل خاطئ', ($sender ? 'أضيف إلى محفظتك ' : 'سددت باختيارك ').$amount.' ريال. المتبقي: '.$due.' ريال.'],
                'collected' => ['تحصيل ذمة تحويل خاطئ', ($sender ? 'أضيف إلى محفظتك ' : 'اقتُطع من رصيدك ').$amount.' ريال لتسوية المطالبة. الذمة المتبقية: '.$due.' ريال.'],
                'expired' => ['انتهاء مهلة المطالبة', 'انتهت مهلة الحجز دون اعتماد الاسترداد. المبلغ المحرر للمستلم: '.$amount.' ريال.'],
                'objection' => ['اعتراض على المطالبة', 'سُجل اعتراض وأوقف التحصيل الآلي حتى المراجعة.'],
                'objection_reviewed' => ['مراجعة اعتراض', 'تمت مراجعة الاعتراض. التحصيل الآلي غير متاح؛ يمكنك مراجعة القرار أو السداد اختيارياً.'],
                'collection_paused' => ['إيقاف التحصيل', 'أوقف التحصيل الآلي. الذمة المسجلة لا تتغير.'],
                'collection_authorized' => ['تفويض تحصيل', 'سُجل تفويض تحصيل محدود قابل للإلغاء.'],
                'rejected' => ['رفض مطالبة تحويل خاطئ', 'رُفضت المطالبة. المبلغ المحرر للمستلم: '.$amount.' ريال.'],
                default => throw new \LogicException('Unknown claim notice event'),
            };
            if (in_array($event, ['resolved', 'collected', 'voluntary_settlement'], true) && MoneyService::compare($due, '0') === 0) {
                $body .= ' اكتمل الاسترداد ولا توجد ذمة متبقية.';
            }
            $this->send($claim, $party, $event, $title, $body, $amount);
        }
    }

    public function send(WrongTransferClaim $claim, string $party, string $event, string $title, string $body, string $amount = '0.0000'): void
    {
        $user = User::findOrFail($party === 'claimant' ? $claim->claimant_user_id : $claim->recipient_user_id);
        app(NotificationService::class)->dispatch($user, self::TYPE, $title,
            $body.' رقم المطالبة: '.$claim->claim_ulid.' للاستفسار أو الاعتراض تواصل مع الدعم.',
            data: ['claim_ulid' => $claim->claim_ulid, 'transaction_id' => $claim->transaction_id,
                'party' => $party, 'event' => $event, 'amount' => $amount, 'currency' => 'YER',
                'outstanding' => $claim->outstanding()], privateNotice: true);
    }

    private function query(WrongTransferClaim $claim)
    {
        return AmialNotification::where('type', self::TYPE)->where('data->claim_ulid', $claim->claim_ulid)
            ->whereIn('user_id', [$claim->claimant_user_id, $claim->recipient_user_id]);
    }

    /** An explicit acknowledgment is distinct from read-all and provider acceptance. */
    public function responseWindow(WrongTransferClaim $claim): array
    {
        $notice = $this->query($claim)->where('user_id', $claim->recipient_user_id)
            ->whereIn('data->event', ['opened', 'objection_reviewed'])->latest('id')->first();
        $ack = $notice ? DB::table('wrong_transfer_notice_acknowledgments')
            ->where('notification_id', $notice->id)->where('claim_id', $claim->id)
            ->where('user_id', $claim->recipient_user_id)->first() : null;
        $until = $ack ? \Illuminate\Support\Carbon::parse($ack->acknowledged_at)->addHours(24) : null;

        return ['notice_id' => $notice?->id, 'title' => $notice?->title, 'body' => $notice?->body,
            'acknowledged_at' => $ack?->acknowledged_at,
            'response_until' => $until?->toISOString(), 'elapsed' => $until !== null && $until->lte(now())];
    }

    public function acknowledge(WrongTransferClaim $claim, User $recipient, int $noticeId): array
    {
        return DB::transaction(function () use ($claim, $recipient, $noticeId) {
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ((int) $claim->recipient_user_id !== (int) $recipient->id
                || !in_array($claim->status, WrongTransferClaim::LIVE, true)
                || !$claim->hold_expires_at || $claim->hold_expires_at->lte(now())) {
                throw new \DomainException('لا يمكن تسجيل الإقرار لهذه المطالبة.');
            }
            $window = $this->responseWindow($claim);
            if ((int) $window['notice_id'] !== $noticeId || !$window['notice_id']) {
                throw new \DomainException('تغير الإشعار؛ أعد فتح المطالبة.');
            }
            if ($window['acknowledged_at'] === null) {
                DB::table('wrong_transfer_notice_acknowledgments')->insert([
                    'notification_id' => $noticeId, 'claim_id' => $claim->id,
                    'user_id' => $recipient->id, 'acknowledged_at' => now(),
                ]);
                app(AuditService::class)->recordCritical([
                    'actor_type' => 'user', 'actor_user_id' => $recipient->id,
                    'subject_type' => 'wrong_transfer_claim', 'subject_id' => $claim->claim_ulid,
                    'action' => 'WRONG_TRANSFER_NOTICE_ACKNOWLEDGED', 'decision_code' => 'ACKNOWLEDGED',
                    'severity' => 'notice', 'context' => ['notification_id' => $noticeId],
                ]);
            }
            return $this->responseWindow($claim);
        }, 3);
    }

    private function latest(int $id)
    {
        return DB::table('notification_delivery_logs')->where('notification_id', $id)
            ->where('channel', 'fcm')->orderByDesc('id')->first();
    }

    private function retryable(AmialNotification $notice, $last): bool
    {
        if (DB::table('notification_delivery_logs')->where('notification_id', $notice->id)
            ->where('channel', 'fcm')->where('status', 'provider_accepted')->exists()) return false;
        if ($last && !in_array($last->status, ['permanent_failure', 'skipped', 'provider_failed'], true)) return false;
        return \Illuminate\Support\Carbon::parse($last?->created_at ?? $notice->created_at)->lte(now()->subMinutes(15));
    }

    public function history(WrongTransferClaim $claim): array
    {
        return $this->query($claim)->latest('id')->limit(30)->get()->map(function ($notice) {
            $last = $this->latest($notice->id);
            return ['id' => $notice->id, 'party' => $notice->data['party'] === 'claimant' ? 'المرسل' : 'المستلم',
                'title' => $notice->title, 'status' => $notice->read_at ? 'مقروء داخل التطبيق' : ($last?->status ?? 'محفوظ — لا توجد نتيجة إرسال'),
                'created_at' => $notice->created_at?->toISOString(), 'retryable' => !$notice->read_at && $this->retryable($notice, $last)];
        })->all();
    }

    public function retry(WrongTransferClaim $claim, User $actor, int $id): void
    {
        DB::transaction(function () use ($claim, $actor, $id) {
            if (!$actor->fresh()?->hasPlatformPermission('platform.disputes.decide')) throw new \DomainException('غير مصرح');
            $notice = $this->query($claim)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($notice->read_at || !$this->retryable($notice, $this->latest($id))) throw new \DomainException('الإشعار مقروء أو مقبول أو لا يزال قيد المحاولة.');
            DB::table('notification_delivery_logs')->insert([
                'notification_id' => $id, 'user_id' => $notice->user_id, 'channel' => 'fcm',
                'notification_type' => self::TYPE, 'status' => 'skipped', 'error_code' => 'MANUAL_RETRY_QUEUED',
                'attempt' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(AuditService::class)->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'subject_type' => 'wrong_transfer_claim',
                'subject_id' => $claim->claim_ulid, 'action' => 'WRONG_TRANSFER_NOTICE_RETRY',
                'decision_code' => 'QUEUED', 'severity' => 'notice', 'context' => ['notification_id' => $id],
            ]);
            SendAmialNotificationPushJob::dispatch((int) $notice->user_id, $id, self::TYPE,
                'إشعار مالي من أميال باي', 'افتح التطبيق للاطلاع على تفاصيل الإشعار.')->afterCommit();
        }, 3);
    }

    public function requestEvidence(WrongTransferClaim $claim, User $actor, string $party, string $reason): void
    {
        DB::transaction(function () use ($claim, $actor, $party, $reason) {
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (!$actor->fresh()?->hasPlatformPermission('platform.disputes.decide')
                || !in_array($claim->status, WrongTransferClaim::LIVE, true)
                || !in_array($party, ['claimant', 'recipient'], true) || mb_strlen($reason) < 10) {
                throw new \DomainException('طلب الأدلة غير مسموح.');
            }
            $this->send($claim, $party, 'evidence_requested', 'طلب أدلة للتحقيق', $reason);
            app(AuditService::class)->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'subject_type' => 'wrong_transfer_claim',
                'subject_id' => $claim->claim_ulid, 'action' => 'WRONG_TRANSFER_EVIDENCE_REQUESTED',
                'decision_code' => 'REQUESTED', 'severity' => 'notice', 'context' => ['party' => $party, 'reason' => $reason],
            ]);
        }, 3);
    }
}
