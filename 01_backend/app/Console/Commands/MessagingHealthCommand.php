<?php

namespace App\Console\Commands;

use App\Services\Messaging\MessagingHealthService;
use Illuminate\Console\Command;

class MessagingHealthCommand extends Command
{
    protected $signature = 'amial:messaging:health {--json : إخراج JSON}';

    protected $description = 'لقطة حالة الرسائل: المزوّدون، الـOutbox، ورموز OTP';

    public function handle(MessagingHealthService $health): int
    {
        $snapshot = $health->snapshot();

        if ($this->option('json')) {
            $this->line(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        foreach ($snapshot['providers'] as $channel => $state) {
            $this->line(sprintf('%s: %s', $channel, $state['enabled'] ? implode(',', $state['providers']) : 'معطّل'));
        }
        $this->line('outbox pending=' . ($snapshot['outbox']['pending'] ?? 0) . ' dead=' . ($snapshot['outbox']['dead'] ?? 0) . ' uncertain=' . ($snapshot['outbox']['uncertain'] ?? 0));

        return self::SUCCESS;
    }
}
