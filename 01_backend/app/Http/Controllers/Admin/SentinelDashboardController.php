<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SentinelBlockedIp;
use App\Models\SentinelEvent;
use App\Services\AuditService;
use App\Services\RuntimeConfigService;
use App\Services\Security\SecuritySentinelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-SENTINEL-001 / V2 — لوحة تحكم وسياسات الحارس الأمني الحيّة.
 */
class SentinelDashboardController extends Controller
{
    public function __construct(
        private readonly SecuritySentinelService $sentinel,
        private readonly RuntimeConfigService $runtime,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request)
    {
        $hours = (int) $request->query('hours', 24);
        $since = now()->subHours($hours);

        $base = SentinelEvent::where('created_at', '>=', $since);

        $stats = [
            'total' => (clone $base)->count(),
            'critical' => (clone $base)->where('severity', 'critical')->count(),
            'warning' => (clone $base)->where('severity', 'warning')->count(),
            'blocked_now' => SentinelBlockedIp::active()->count(),
        ];

        $severityBreakdown = (clone $base)
            ->select('severity', DB::raw('COUNT(*) as cnt'))
            ->groupBy('severity')
            ->pluck('cnt', 'severity')
            ->all();

        $topIps = (clone $base)
            ->select('ip_address', DB::raw('COUNT(*) as hits'), DB::raw('MAX(threat_score) as max_score'))
            ->whereNotNull('ip_address')
            ->groupBy('ip_address')
            ->orderByDesc('hits')
            ->limit(10)
            ->get();

        $eventsQuery = SentinelEvent::query()->orderByDesc('id');
        if ($sev = $request->query('severity')) {
            $eventsQuery->where('severity', $sev);
        }
        if ($ip = $request->query('ip')) {
            $eventsQuery->where('ip_address', $ip);
        }
        $events = $eventsQuery->paginate(50)->withQueryString();
        $blocked = SentinelBlockedIp::active()->orderByDesc('updated_at')->limit(50)->get();

        $whitelistIps = array_values(array_filter((array) config('security_sentinel.whitelist_ips', [])));

        return view('admin-views.amial.sentinel.index', [
            'hours' => $hours,
            'stats' => $stats,
            'severity_breakdown' => $severityBreakdown,
            'top_ips' => $topIps,
            'events' => $events,
            'blocked' => $blocked,
            'filters' => $request->only(['severity', 'ip']),
            'sentinel_policy' => [
                'enabled' => (bool) config('security_sentinel.enabled', true),
                'mode' => (string) config('security_sentinel.mode', 'monitor'),
                'warning_threshold' => (int) config('security_sentinel.warning_threshold', 40),
                'block_threshold' => (int) config('security_sentinel.block_threshold', 80),
                'whitelist_ips' => $whitelistIps,
                'whitelist_csv' => implode(', ', $whitelistIps),
                'auto_block_enabled' => (bool) config('security_sentinel.auto_block.enabled', true),
                'auto_block_threshold' => (int) config('security_sentinel.auto_block.threshold', 5),
            ],
        ]);
    }

    public function updatePolicy(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['nullable'],
            'mode' => ['required', 'in:monitor,block'],
            'warning_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'block_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'whitelist_ips' => ['nullable', 'string', 'max:1000'],
            'auto_block_enabled' => ['nullable'],
            'auto_block_threshold' => ['required', 'integer', 'min:1', 'max:1000'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->runtime->updateMany([
            'sentinel.enabled' => $request->boolean('enabled'),
            'sentinel.mode' => $data['mode'],
            'sentinel.warning_threshold' => (int) $data['warning_threshold'],
            'sentinel.block_threshold' => (int) $data['block_threshold'],
            'sentinel.whitelist_ips' => (string) ($data['whitelist_ips'] ?? ''),
            'sentinel.auto_block_enabled' => $request->boolean('auto_block_enabled'),
            'sentinel.auto_block_threshold' => (int) $data['auto_block_threshold'],
        ], (string) $data['reason'], Auth::guard('user')->id(), $request->ip());

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'code' => 'SENTINEL_POLICY_UPDATED',
                'message' => 'تم تحديث سياسة الحارس الأمني وتطبيقها فوراً.',
            ]);
        }

        return back()->with('success', 'تم تحديث سياسة الحارس الأمني وتطبيقها فوراً.');
    }

    public function whitelistIp(Request $request)
    {
        $data = $request->validate([
            'ip_address' => ['required', 'ip'],
            'clear_events' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $ip = trim((string) $data['ip_address']);
        $current = array_values(array_filter((array) config('security_sentinel.whitelist_ips', [])));
        if (! in_array($ip, $current, true)) {
            $current[] = $ip;
        }

        $this->runtime->updateMany([
            'sentinel.whitelist_ips' => $current,
        ], (string) $data['reason'], Auth::guard('user')->id(), $request->ip());

        $this->sentinel->unblockIp($ip);

        $cleared = 0;
        if ($request->boolean('clear_events')) {
            $cleared = SentinelEvent::where('ip_address', $ip)->delete();
        }

        $this->audit->recordCritical([
            'actor_type' => 'admin',
            'actor_user_id' => Auth::guard('user')->id(),
            'subject_type' => 'sentinel_ip',
            'subject_id' => $ip,
            'action' => 'SENTINEL_IP_WHITELISTED',
            'decision_code' => 'WHITELISTED',
            'reason' => (string) $data['reason'],
            'severity' => 'warning',
            'context' => [
                'ip_address' => $ip,
                'cleared_false_positive_events' => $cleared,
            ],
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'code' => 'IP_WHITELISTED',
                'message' => "تمت إضافة {$ip} للقائمة البيضاء" . ($cleared > 0 ? " ومسح {$cleared} حدث ضوضاء سابق." : '.'),
                'meta' => ['cleared_events' => $cleared],
            ]);
        }

        return back()->with('success', "تمت إضافة {$ip} للقائمة البيضاء" . ($cleared > 0 ? " ومسح {$cleared} حدث ضوضاء سابق." : '.'));
    }

    public function block(Request $request)
    {
        $data = $request->validate([
            'ip_address' => ['required', 'ip'],
            'reason' => ['nullable', 'string', 'max:255'],
            'minutes' => ['nullable', 'integer', 'min:1'],
        ]);

        $this->sentinel->blockIp(
            $data['ip_address'],
            $data['reason'] ?? 'manual block by admin',
            $data['minutes'] ?? null,
            'admin:' . (optional($request->user())->id ?? 'unknown'),
        );

        return back()->with('success', translate('IP blocked successfully'));
    }

    public function unblock(Request $request)
    {
        $data = $request->validate([
            'ip_address' => ['required', 'ip'],
        ]);

        $this->sentinel->unblockIp($data['ip_address']);

        return back()->with('success', translate('IP unblocked successfully'));
    }
}
