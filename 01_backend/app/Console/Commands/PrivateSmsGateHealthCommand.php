<?php

namespace App\Console\Commands;

use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PrivateSmsGateHealthCommand extends Command
{
    protected $signature = 'amial:smsgate:health {--reconcile : Recheck stored private SMS references} {--limit=25 : Maximum records per reconciliation}';

    protected $description = 'Inspect private SMS gateway without sending SMS; optionally reconcile recorded opening challenges';

    public function handle(PrivateSmsGateProvider $provider): int
    {
        $health = $provider->probeDevices();
        $this->line(json_encode($health, JSON_THROW_ON_ERROR));
        if (! $this->option('reconcile')) {
            return $health['state'] === 'active_reported' ? self::SUCCESS : self::FAILURE;
        }
        if (! $provider->isEnabled() || ! Schema::hasTable('otp_challenges')) {
            return self::FAILURE;
        }

        // Only direct private-gateway opening/activation challenges are in scope.
        // Never resend, change expiry, unlock, or revive an OTP.
        $query = DB::table('otp_challenges')->where('channel', 'sms')
            ->where('requested_by_type', 'opening')
            ->whereIn('purpose', ['opening_phone', 'account_activation'])
            ->whereIn('delivery_status', ['unknown', 'pending', 'sent'])
            ->whereNotNull('provider_message_id')
            ->whereNull('consumed_at')->whereNull('verified_at')
            ->where('expires_at', '>', now());

        $rows = (clone $query)->orderBy('id')->limit(max(1, min(100, (int) $this->option('limit'))))
            ->get(['id', 'provider_message_id', 'delivery_status']);
        $updated = 0;
        foreach ($rows as $row) {
            $state = $provider->trackedMessageState($row->provider_message_id);
            if ($state === 'unknown' || $state === $row->delivery_status
                || ($row->delivery_status === 'sent' && $state !== 'delivered')) {
                continue;
            }
            $updated += (clone $query)->where('id', $row->id)
                ->where('expires_at', '>', now())
                ->where('provider_message_id', $row->provider_message_id)
                ->where('delivery_status', $row->delivery_status)
                ->update(['delivery_status' => $state, 'updated_at' => now()]);
        }
        $this->line(json_encode(['checked' => $rows->count(), 'updated' => $updated], JSON_THROW_ON_ERROR));
        return $health['state'] === 'active_reported' ? self::SUCCESS : self::FAILURE;
    }
}
