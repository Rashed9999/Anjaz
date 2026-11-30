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

        $queue = null;
        if (Schema::hasTable('jobs')) {
            $queue = (int) DB::table('jobs')->count();
        }

        return [
            'providers' => $providers,
            'outbox' => $outbox,
            'otp' => $otp,
            'queue_backlog' => $queue,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
