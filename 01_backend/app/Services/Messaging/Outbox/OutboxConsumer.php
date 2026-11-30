<?php

namespace App\Services\Messaging\Outbox;

use Throwable;

final class OutboxConsumer
{
    public function __construct(
        private readonly OutboxDispatcher $dispatcher,
        private readonly OutboxTransport $transport,
    ) {}

    /** sent means a positive transport acknowledgment, not verified delivery. */
    public function drain(int $limit = 50): array
    {
        $this->dispatcher->reclaimStale();
        $sent = $failed = $uncertain = 0;
        $queues = [];
        foreach ($this->dispatcher->claim($limit) as $row) {
            $id = (int) $row->id;
            $token = (string) $row->claim_token;
            if (! $this->dispatcher->beginSend($id, $token)) {
                continue;
            }
            $queue = $this->transport->queueFor((int) $row->priority);
            $queues[$queue] = ($queues[$queue] ?? 0) + 1;
            try {
                $ok = $this->transport->send($row);
            } catch (Throwable) {
                $this->dispatcher->markUncertain($id, $token);
                $uncertain++;
                continue;
            }
            if ($ok) {
                if ($this->dispatcher->markSent($id, $token)) {
                    $sent++;
                } else {
                    $uncertain++;
                }
            } elseif ($this->dispatcher->markFailed($id, $token, 'TRANSPORT_FAILED') === 'stale') {
                $uncertain++;
            } else {
                $failed++;
            }
        }
        return ['sent' => $sent, 'failed' => $failed, 'uncertain' => $uncertain, 'queues' => $queues];
    }
}
