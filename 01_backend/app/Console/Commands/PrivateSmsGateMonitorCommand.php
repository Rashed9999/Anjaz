<?php

namespace App\Console\Commands;

use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use App\Services\Messaging\SmsGatewayMonitor;
use Illuminate\Console\Command;

class PrivateSmsGateMonitorCommand extends Command
{
    protected $signature = 'amial:smsgate:monitor';
    protected $description = 'Check device heartbeats and record health transitions without sending SMS';

    public function handle(SmsGatewayMonitor $monitor, PrivateSmsGateProvider $provider): int
    {
        $snapshot = $monitor->check($provider);
        $this->line(json_encode($snapshot, JSON_THROW_ON_ERROR));
        return $snapshot['state'] === 'fresh_reported' ? self::SUCCESS : self::FAILURE;
    }
}
