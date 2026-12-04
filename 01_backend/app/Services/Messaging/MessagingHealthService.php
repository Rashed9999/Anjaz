<?php

namespace App\Services\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-MSG-HEALTH-001 — لقطةُ حالةٍ للمركز: مزوّدون، Outbox، ورموز.
 * لا تُرجع أي مفتاح أو سرّ: أسماءٌ وأعدادٌ وحالاتٌ فقط.
 */
final class MessagingHealthService
{
    public function __construct(private readonly ProviderRegistry $registry) {}

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $providers = [];
        foreach (['sms', 'whatsapp', 'email'] as $channel) {
            $enabled = array_map(fn ($p) => $p->key(), $this->registry->enabledFor($channel));
            $providers[$channel] = ['enabled' => $enabled !== [], 'providers' => $enabled];
        }

        $outbox = [];
        if (Schema::hasTable('messaging_outbox')) {
            foreach (['pending', 'dispatched', 'sending', 'sent', 'failed', 'dead', 'uncertain'] as $status) {
                $outbox[$status] = (int) DB::table('messaging_outbox')->where('status', $status)->count();
            }
            $outbox['oldest_pending_at'] = DB::table('messaging_outbox')
                ->where('status', 'pending')->min('created_at');
        }

        $otp = ['last_hour' => 0, 'locked' => 0, 'expired' => 0];
        if (Schema::hasTable('otp_challenges')) {
            $otp['last_hour'] = (int) DB::table('otp_challenges')
                ->where('created_at', '>=', now()->subHour())->count();
            $otp['locked'] = (int) DB::table('otp_challenges')
                ->where('delivery_status', 'locked')->where('created_at', '>=', now()->subDay())->count();
            $otp['expired'] = (int) DB::table('otp_challenges')
                ->where('delivery_status', 'expired')->where('created_at', '>=', now()->subDay())->count();
        }

        // Operational counters describe stored challenge state, not carrier
        // delivery guarantees. Never expose recipients, codes or provider IDs.
        $otpByChannel = [];
        $otpAvailable = Schema::hasTable('otp_challenges');
        if ($otpAvailable) {
            $since = now()->subDay();
            $statuses = ['pending', 'sent', 'delivered', 'failed', 'unknown', 'unconfirmed',
                'expired', 'locked', 'superseded'];
            foreach (['sms', 'email', 'whatsapp'] as $channel) {
                $query = DB::table('otp_challenges')->where('channel', $channel)
                    ->where('created_at', '>=', $since);
                $counts = (clone $query)->select('delivery_status')
                    ->selectRaw('COUNT(*) AS total')->groupBy('delivery_status')
                    ->pluck('total', 'delivery_status');
                $bucket = array_fill_keys($statuses, 0);
                $other = 0;
                foreach ($counts as $status => $count) {
                    if (array_key_exists($status, $bucket)) {
                        $bucket[$status] = (int) $count;
                    } else {
                        $other += (int) $count;
                    }
                }
                $otpByChannel[$channel] = [
                    'total' => array_sum($bucket) + $other,
                    'states' => $bucket,
                    'other' => $other,
                    'verified' => (clone $query)->whereNotNull('verified_at')->count(),
                ];
            }
        }

        $queue = null;
        if (Schema::hasTable('jobs')) {
            $queue = (int) DB::table('jobs')->count();
        }

        return [
            'providers' => $providers,
            'outbox' => $outbox,
            'otp' => $otp,
            'otp_available' => $otpAvailable,
            'otp_by_channel_24h' => $otpByChannel,
            'queue_backlog' => $queue,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
