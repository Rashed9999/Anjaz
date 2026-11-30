<?php

namespace App\Console\Commands;

use App\Services\Messaging\Outbox\OutboxConsumer;
use Illuminate\Console\Command;

/** AMIAL-MSG-OUTBOX-004 — تشغيل الـOutbox من العامل. */
class OutboxDrainCommand extends Command
{
    protected $signature = 'amial:outbox:drain {--limit=50 : أقصى عدد رسائل في الدورة}';

    protected $description = 'يسحب رسائل الـOutbox بالأولوية P0–P3 ويرسلها عبر سجلّ المزوّدين';

    public function handle(OutboxConsumer $consumer): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $result = $consumer->drain($limit);

        $this->info(sprintf('sent=%d failed=%d uncertain=%d', $result['sent'], $result['failed'], $result['uncertain']));
        foreach ($result['queues'] as $queue => $count) {
            $this->line("{$queue}={$count}");
        }

        return self::SUCCESS;
    }
}
