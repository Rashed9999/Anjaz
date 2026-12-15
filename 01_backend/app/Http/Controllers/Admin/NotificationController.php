<?php

namespace App\Http\Controllers\Admin;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\AuditService;
use App\Traits\UploadSizeHelperTrait;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    use UploadSizeHelperTrait;

    public function __construct(
        private Notification $notification,
        private readonly AuditService $audit,
    ){}

    function index(Request $request): View
    {
        $queryParam = [];
        $search = $request['search'];
        if ($request->has('search')) {
            $key = explode(' ', $request['search']);
            $notifications = $this->notification->where(function ($q) use ($key) {
                foreach ($key as $value) {
                    $q->orWhere('title', 'like', "%{$value}%")
                        ->orWhere('description', 'like', "%{$value}%");
                }
            });
            $queryParam = ['search' => $request['search']];
        } else {
            $notifications = $this->notification;
        }

        $notifications = $notifications->latest()->paginate(Helpers::pagination_limit())->appends($queryParam);
        return view('admin-views.notification.index', compact('notifications', 'search'));
    }

    public function store(Request $request): RedirectResponse
    {
        $check = $this->validateUploadedFile($request, ['image']);
        if ($check !== true) {
            return $check;
        }

        $request->validate([
            'title' => 'required',
            'receiver' => 'required',
            'description' => 'required',
            'image' => 'required|image|max:'. $this->maxImageSizeKB .'|mimes:' . implode(',', array_column(IMAGE_EXTENSIONS, 'key')),
        ], [
            'title.required' => 'title is required!',
        ]);

        $notification = $this->notification;
        $notification->title = $request->title;
        $notification->receiver = $request->receiver;
        $notification->description = $request->description;
        $notification->image = $request->has('image') ? Helpers::upload('notification/', APPLICATION_IMAGE_FORMAT, $request->file('image')) : null;
        $notification->status = 1;
        $notification->save();

        $data = [];
        $data['title'] = $request->title;
        $data['description'] = $request->description;
        $data['image'] = '';
        $data['receiver'] = strtolower($request->receiver);
        $data['type'] = 'general';

        $pushSent = false;
        try {
            if (in_array($request->receiver, ['all', 'customers', 'agents'], true)) {
                $pushSent = Helpers::send_push_notif_to_topic($data);
            }
        } catch (\Throwable $e) {
            $pushSent = false;
        }

        // AMIAL-OWNER-CONTROL-360 · K — الإرسالُ واقعةٌ تُكتب: متى، وكم، وبأيّ نتيجة.
        $notification->sent_at = now();
        $notification->send_count = 1;
        $notification->last_send_result = $pushSent ? 'accepted' : 'rejected';
        $notification->last_sent_by_admin_id = $request->user()?->id;
        $notification->save();

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_BROADCAST',
            'decision_code' => $pushSent ? 'DELIVERY_ACCEPTED' : 'DELIVERY_REJECTED',
            'reason' => mb_substr((string) $notification->title, 0, 255),
            'severity' => 'notice',
            'context' => ['receiver' => (string) $notification->receiver, 'send_count' => 1],
        ]);

        if ($pushSent) {
            Toastr::success('Notification sent successfully!');
        } else {
            Toastr::warning('Notification saved, but Push delivery was not accepted by FCM.');
        }

        return back();
    }

    public function edit(int $id): View
    {
        // AMIAL-SWEEP-001 — **`find` تُرجع `null` والقالبُ يقرأ `->id`.**
        // فإشعارٌ محذوفٌ يُفتح رابطُه من سجلٍّ قديمٍ يُخرج صفحةً بيضاءَ
        // بخطأ ٥٠٠ بدل «غير موجود». كشفه مسحُ اللوحة.
        $notification = $this->notification->findOrFail($id);

        return view('admin-views.notification.edit', compact('notification'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $check = $this->validateUploadedFile($request, ['image']);
        if ($check !== true) {
            return $check;
        }

        $request->validate([
            'title' => 'required',
            'description' => 'required',
            'image' => 'nullable|image|max:'. $this->maxImageSizeKB .'|mimes:' . implode(',', array_column(IMAGE_EXTENSIONS, 'key')),
        ], [
            'title.required' => 'title is required!',
        ]);

        // AMIAL-CONTENT-001: كان يستخدم النموذج الفارغ ($this->notification) فيُدرج
        // سجلّاً جديداً بدل التعديل. الآن نُعدّل السجلّ الموجود نفسه.
        $oldNotification = $this->notification->find($id);
        $notification = $oldNotification;
        $notification->title = $request->title;
        $notification->description = $request->description;
        $notification->receiver = $request->has('receiver') ? $request->receiver : $oldNotification->receiver;
        $notification->image = $request->has('image') ? Helpers::update('notification/', $oldNotification->image, APPLICATION_IMAGE_FORMAT, $request->file('image')) : $oldNotification->image;
        $notification->save();

        // AMIAL-OWNER-CONTROL-360 · K — **التصحيحُ ليس إرسالًا.**
        //
        // كان حفظُ تعديلٍ يُرسل الإشعارَ إلى كلّ هاتفٍ من جديد: من صحّح
        // حرفًا أزعج ملايين. صار الحفظُ حفظًا، والإرسالُ فعلًا صريحًا
        // (`resend`) له سببه وأثره.
        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_UPDATED',
            'decision_code' => 'UPDATED_WITHOUT_RESEND',
            'reason' => mb_substr((string) $notification->title, 0, 255),
            'severity' => 'notice',
            'context' => ['receiver' => (string) $notification->receiver],
        ]);

        Toastr::success('Notification updated without resending. Use «إعادة إرسال» when you intend to broadcast.');

        return redirect()->route('admin.notification.add-new');
    }

    public function status(Request $request): RedirectResponse
    {
        $notification = $this->notification->findOrFail($request->id);
        $notification->status = $request->status;
        $notification->save();

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_STATUS_CHANGED',
            'decision_code' => $notification->status ? 'ENABLED' : 'DISABLED',
            'severity' => 'notice',
        ]);

        Toastr::success('Notification status updated!');
        return back();
    }

    /**
     * AMIAL-OWNER-CONTROL-360 · K — إعادةُ إرسالٍ صريحة.
     *
     * لا تُرسل إشعارًا لم يُحفظ، ولا تزيد عدّادَ الإرسال إلا بمحاولةٍ وقعت،
     * وتُسجّل سببَ الإرسال ومن أطلقه ونتيجته. والسببُ إلزاميّ لأنّ إعادة
     * الإرسال تُزعج كلّ مستخدمٍ مرّةً أخرى.
     */
    public function resend(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $notification = $this->notification->findOrFail($id);

        if (! in_array((string) $notification->receiver, ['all', 'customers', 'agents'], true)) {
            Toastr::error('هذا الإشعار لا يستهدف جمهورًا قابلًا للبثّ.');
            return back();
        }

        $payload = [
            'title' => (string) $notification->title,
            'description' => (string) $notification->description,
            'image' => '',
            'receiver' => strtolower((string) $notification->receiver),
            'type' => 'general',
        ];

        $pushSent = false;
        try {
            $pushSent = Helpers::send_push_notif_to_topic($payload);
        } catch (\Throwable $e) {
            $pushSent = false;
        }

        $notification->send_count = (int) $notification->send_count + 1;
        $notification->sent_at = now();
        $notification->last_send_result = $pushSent ? 'accepted' : 'rejected';
        $notification->last_sent_by_admin_id = $request->user()?->id;
        $notification->save();

        $this->audit->recordCritical([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_RESENT',
            'decision_code' => $pushSent ? 'DELIVERY_ACCEPTED' : 'DELIVERY_REJECTED',
            'reason' => mb_substr($data['reason'], 0, 255),
            'severity' => 'notice',
            'context' => [
                'receiver' => (string) $notification->receiver,
                'send_count' => (int) $notification->send_count,
            ],
        ]);

        $pushSent
            ? Toastr::success('Notification resent.')
            : Toastr::warning('Resend attempted, but FCM did not accept the delivery.');

        return back();
    }

    public function delete(Request $request): RedirectResponse
    {
        $notification = $this->notification->findOrFail($request->id);

        $this->audit->recordCritical([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_DELETED',
            'decision_code' => 'DELETED',
            'reason' => mb_substr((string) $notification->title, 0, 255),
            'severity' => 'warning',
            'context' => ['send_count' => (int) $notification->send_count],
        ]);

        Helpers::delete('notification/' . $notification['image']);
        $notification->delete();
        Toastr::success('Notification removed!');
        return back();
    }
}
