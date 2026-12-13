<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountSecurityEvent;
use Illuminate\Http\Request;

/**
 * AMIAL-PIN-SECURITY-001 (v0.8 — Admin)
 *
 * عرض account_security_events للأدمن — رصد أنشطة PIN/phone/login suspicious.
 *
 * Filters:
 *   - user_id
 *   - event_type (PIN_FAILED, PIN_LOCKED, PHONE_CHANGED, ...)
 *   - severity
 */
class SecurityEventsController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'user_id' => 'nullable|integer|min:1',
            'event_type' => 'nullable|string|max:100',
            'severity' => 'nullable|in:info,notice,warning,critical',
        ]);

        $query = AccountSecurityEvent::query()->with('user')->orderByDesc('id');

        if ($userId = ($filters['user_id'] ?? null)) {
            $query->where('user_id', (int)$userId);
        }
        if ($type = ($filters['event_type'] ?? null)) {
            $query->where('event_type', 'like', "%{$type}%");
        }
        if ($severity = ($filters['severity'] ?? null)) {
            $query->where('severity', $severity);
        }

        $events = $query->paginate(50)->withQueryString();

        // top users بمحاولات PIN فاشلة في آخر ساعة (للكشف عن brute-force)
        $suspiciousUsers = AccountSecurityEvent::where('event_type', 'PIN_FAILED')
            ->where('created_at', '>=', now()->subHour())
            ->selectRaw('user_id, COUNT(*) as failed_count')
            ->groupBy('user_id')
            ->orderByDesc('failed_count')
            ->havingRaw('COUNT(*) > ?', [3])
            ->limit(10)
            ->get();

        return view('admin-views.amial.security_events.index', [
            'events' => $events,
            'suspicious_users' => $suspiciousUsers,
            'filters' => $filters,
        ]);
    }
}
