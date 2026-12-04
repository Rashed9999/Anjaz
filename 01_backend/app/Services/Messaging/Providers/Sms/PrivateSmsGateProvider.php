<?php

namespace App\Services\Messaging\Providers\Sms;

use App\Services\Messaging\AbstractProvider;
use App\Support\Phone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AMIAL-SMSGATE-OTP-001 — opt-in SMSGate private-server transport.
 *
 * SMSGate returns HTTP 202 for QUEUED messages. This is NOT evidence that the
 * modem sent a text. The legacy MessageProvider contract returns a boolean
 * for actual send success, so we verify the state before returning true.
 *
 * This adapter never connects to the public SMSGate cloud. Configure an HTTPS
 * private server in Coolify and keep the feature disabled until it is tested.
 */
final class PrivateSmsGateProvider extends AbstractProvider
{
    public function key(): string { return 'smsgate'; }

    public function channel(): string { return 'sms'; }

    public function priority(): int { return 5; }

    public function isEnabled(): bool
    {
        $c = (array) config('services.smsgate', []);
        $base = rtrim((string) ($c['base_url'] ?? ''), '/');

        $parts = parse_url($base);
        return ($c['enabled'] ?? false) === true
            && is_array($parts) && ! empty($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && strtolower($parts['host']) !== 'api.sms-gate.app'
            && filter_var($base, FILTER_VALIDATE_URL) !== false
            && str_starts_with($base, 'https://')
            && (string) ($c['username'] ?? '') !== ''
            && (string) ($c['password'] ?? '') !== '';
    }

    public function sendOtp(string $to, string $otp): bool
    {
        return in_array($this->sendTrackedOtp($to, $otp)['state'], ['sent', 'delivered'], true);
    }

    /** @return array{state:string,message_id:?string} */
    public function sendTrackedOtp(string $to, string $otp): array
    {
        if (! preg_match('/^[0-9]{6}$/D', $otp)) {
            return ['state' => 'failed', 'message_id' => null];
        }
        $journal = app(\App\Services\Messaging\SmsOperationsJournal::class);
        $version = config('services.smsgate.otp_template') !== null
            ? 'configured' : \App\Services\Messaging\SmsOtpTemplate::VERSION;
        try {
            $attempt = $journal->start($version);
        } catch (\Throwable) {
            Log::critical('smsgate.journal.start_write_failed');
            return ['state' => 'failed', 'message_id' => null];
        }
        $started = hrtime(true);
        $result = $this->performTrackedOtp($to, $otp);
        $journal->finish($attempt, $result, (int) ((hrtime(true) - $started) / 1000000));
        return $result;
    }

    private function performTrackedOtp(string $to, string $otp): array
    {
        if (! $this->isEnabled()) {
            return ['state' => 'failed', 'message_id' => null];
        }

        $c = (array) config('services.smsgate', []);
        $url = rtrim((string) $c['base_url'], '/') . '/api/3rdparty/v1/messages';
        $canonical = Phone::canonical($to);
        if (preg_match('/^9677[0-9]{8}$/', $canonical) !== 1) {
            Log::warning('smsgate.otp.recipient_out_of_scope');
            return ['state' => 'failed', 'message_id' => null];
        }
        $body = [
            'phoneNumbers' => ['+' . $canonical],
            'textMessage' => ['text' => isset($c['otp_template']) ? $this->template($c, $otp) : app(\App\Services\Messaging\SmsOtpTemplate::class)->render($otp)],
            'ttl' => max(60, min(300, (int) ($c['ttl_seconds'] ?? 300))),
            'withDeliveryReport' => true,
        ];
        $sim = (int) ($c['sim_number'] ?? 0);
        if ($sim > 0) {
            $body['simNumber'] = $sim;
        }

        $id = null;
        try {
            $response = $this->client($c)->post($url, $body);
            if ($response->status() !== 202) {
                Log::warning('smsgate.otp.enqueue_rejected', ['http_status' => $response->status()]);
                // A transport/server error may occur after the message was accepted.
                return ['state' => in_array($response->status(), [400, 401, 403, 404, 422], true) ? 'failed' : 'unknown', 'message_id' => null];
            }
            $candidate = $response->json('id');
            if (! $this->validMessageId($candidate)) {
                Log::warning('smsgate.otp.missing_message_id');
                return ['state' => 'unknown', 'message_id' => null];
            }
            $id = $candidate;
            $state = $this->normalizeState($response->json('state'));
            if ($state !== 'unknown') {
                return ['state' => $state, 'message_id' => $id];
            }
            $polls = max(1, min(24, (int) ($c['poll_attempts'] ?? 12)));
            $deadline = hrtime(true) + 18000000000;
            for ($attempt = 0; $attempt < $polls; $attempt++) {
                if ($attempt > 0) {
                    usleep(1_500_000);
                }
                if (hrtime(true) >= $deadline) {
                    break;
                }
                $state = $this->trackedMessageState($id);
                if ($state !== 'unknown') {
                    return ['state' => $state, 'message_id' => $id];
                }
            }
            Log::warning('smsgate.otp.status_unconfirmed');
        } catch (\Throwable $e) {
            Log::warning('smsgate.otp.transport_error', ['type' => class_basename($e)]);
        }

        return ['state' => 'unknown', 'message_id' => $id];
    }

    /** Read-only, sanitized status; never returns the provider response body. */
    public function trackedMessageState(string $id): string
    {
        if (! $this->isEnabled() || ! $this->validMessageId($id)) {
            return 'unknown';
        }
        $c = (array) config('services.smsgate', []);
        try {
            $url = rtrim((string) $c['base_url'], '/') . '/api/3rdparty/v1/messages/' . rawurlencode($id);
            $response = $this->client($c)->get($url);
            return $response->successful() ? $this->normalizeState($response->json('state')) : 'unknown';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /** @return array{state:string,http_status:?int,devices:?int,active:?int} */
    public function probeDevices(bool $includeHeartbeat = false): array
    {
        if (! $this->isEnabled()) {
            return ['state' => 'not_enabled', 'http_status' => null, 'devices' => null, 'active' => null];
        }
        $c = (array) config('services.smsgate', []);
        try {
            $response = $this->client($c)->get(rtrim((string) $c['base_url'], '/') . '/api/3rdparty/v1/devices');
            if (! $response->successful()) {
                return ['state' => 'unreachable', 'http_status' => $response->status(), 'devices' => null, 'active' => null];
            }
            $devices = $response->json();
            if (! is_array($devices) || ! array_is_list($devices)) {
                return ['state' => 'unknown', 'http_status' => $response->status(), 'devices' => null, 'active' => null];
            }
            $active = 0;
            $fresh = 0;
            $heartbeatKnown = 0;
            foreach ($devices as $device) {
                if (! is_array($device)) {
                    return ['state' => 'unknown', 'http_status' => $response->status(), 'devices' => null, 'active' => null];
                }
                if (strtolower((string) ($device['state'] ?? '')) === 'active') {
                    $active++;
                    $lastSeen = $device['lastSeen'] ?? null;
                    if ($includeHeartbeat && is_string($lastSeen)
                        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $lastSeen)) {
                        try {
                            $age = now()->getTimestamp() - (new \DateTimeImmutable($lastSeen))->getTimestamp();
                            if ($age >= 0) {
                                $heartbeatKnown++;
                                if ($age <= (int) config('messaging.private_sms.heartbeat_max_age_seconds', 300)) {
                                    $fresh++;
                                }
                            }
                        } catch (\Throwable) {
                            // Invalid provider timestamp is unknown, never healthy.
                        }
                    }
                }
            }
            $result = ['state' => $active > 0 ? 'active_reported' : 'no_active_reported', 'http_status' => $response->status(), 'devices' => count($devices), 'active' => $active];
            if ($includeHeartbeat) {
                $result += ['fresh_active' => $fresh, 'known_heartbeats' => $heartbeatKnown];
            }
            return $result;
        } catch (\Throwable) {
            return ['state' => 'unreachable', 'http_status' => null, 'devices' => null, 'active' => null];
        }
    }

    private function validMessageId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,127}$/D', $id) === 1;
    }

    private function normalizeState(mixed $state): string
    {
        return match (is_string($state) ? strtolower($state) : '') {
            'sent' => 'sent',
            'delivered' => 'delivered',
            'failed', 'cancelled' => 'failed',
            default => 'unknown',
        };
    }

    private function client(array $c): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth((string) $c['username'], (string) $c['password'])
            ->withoutRedirecting()
            ->acceptJson()
            ->asJson()
            ->connectTimeout(2)
            ->timeout(4);
    }

}
