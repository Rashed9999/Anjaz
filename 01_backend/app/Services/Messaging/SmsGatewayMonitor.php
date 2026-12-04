<?php

namespace App\Services\Messaging;

use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SmsGatewayMonitor
{
    public const CACHE_KEY = 'amial.private_sms.health.v1';

    public function check(PrivateSmsGateProvider $provider): array
    {
        $probe = $provider->probeDevices(true);
        $state = match (true) {
            $probe['state'] !== 'active_reported' => $probe['state'],
            ($probe['fresh_active'] ?? 0) > 0 => 'fresh_reported',
            ($probe['known_heartbeats'] ?? 0) > 0 => 'stale_or_unknown',
            default => 'heartbeat_unknown',
        };
        $snapshot = [
            'state' => $state, 'devices' => $probe['devices'],
            'active' => $probe['active'], 'fresh_active' => $probe['fresh_active'] ?? null,
            'checked_at' => now()->toIso8601String(),
        ];
        Cache::lock(self::CACHE_KEY.':lock', 15)->block(2, function () use ($snapshot, $state) {
            $previous = Cache::get(self::CACHE_KEY);
            if (($previous['state'] ?? null) !== $state) {
                if (in_array($state, ['fresh_reported', 'not_enabled'], true)) {
                    Log::info('smsgate.monitor.state_changed', ['state' => $state]);
                } else {
                    Log::warning('smsgate.monitor.state_changed', ['state' => $state]);
                }
            }
            Cache::put(self::CACHE_KEY, $snapshot, now()->addMinutes(15));
        });
        return $snapshot;
    }

    public function snapshot(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }
}
