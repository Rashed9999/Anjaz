<?php

namespace App\Services\Messaging\Outbox;

use Throwable;

/**
 * AMIAL-MSG-OUTBOX-003 — مستهلكُ الـOutbox.
 *
 * يسحب بالأولوية، يرسل عبر الناقل، ثم يُثبت النتيجة: نجاحٌ مسجَّل، أو فشلٌ
 * مُعاد جدولته بتباعد. ولا يُعلن نجاحاً لم يثبته الناقل.
 */
final class OutboxConsumer
{
    public function __construct(
        private readonly OutboxDispatcher $dispatcher,
        private readonly OutboxTransport $transport,
    ) {}

    /** @return array{sent:int,failed:int,queues:array<string,int>} */
    public function drain(int $limit = 50): array
    {
        $rows = $this->dispatcher->claim($limit);
        $sent = 0;
        $failed = 0;
        $queues = [];

        foreach ($rows as $row) {
            $queue = $this->transport->queueFor((int) $row->priority);
            $queues[$queue] = ($queues[$queue] ?? 0) + 1;

            try {
                $ok = $this->transport->send($row) === true;
            } catch (Throwable) {
                $ok = false;
            }

            if ($ok) {
                $this->dispatcher->markSent((int) $row->id);
                $sent++;
            } else {
                $this->dispatcher->markFailed((int) $row->id, 'TRANSPORT_FAILED');
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'queues' => $queues];
    }
}
