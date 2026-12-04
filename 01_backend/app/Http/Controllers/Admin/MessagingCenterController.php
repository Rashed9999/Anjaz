<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Messaging\MessagingHealthService;
use Illuminate\Http\JsonResponse;

/**
 * AMIAL-MSG-CENTER-001 — بياناتُ مركز الرسائل للوحة الإدارة.
 * القراءة فقط، وبصلاحية إعدادات المنصّة، وبلا أي سرّ في الردّ.
 */
class MessagingCenterController extends Controller
{
    public function __construct(private readonly MessagingHealthService $health) {}

    private function snapshot(): array
    {
        return $this->health->snapshot() + [
            'private_sms_monitor' => app(\App\Services\Messaging\SmsGatewayMonitor::class)->snapshot(),
            'private_sms_events_24h' => app(\App\Services\Messaging\SmsOperationsJournal::class)->summary(),
            'private_sms_monitor_enabled' => (bool) config('messaging.private_sms.monitor_enabled'),
            'private_sms_journal_enabled' => (bool) config('messaging.private_sms.journal_enabled'),
        ];
    }

    public function page()
    {
        return view('admin-views.amial.messaging.index', ['snapshot' => $this->snapshot()]);
    }

    public function stats(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->health->snapshot()]);
    }
}
