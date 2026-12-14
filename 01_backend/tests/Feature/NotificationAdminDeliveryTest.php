<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\NotificationController;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · K — **التصحيحُ ليس إرسالًا.**
 *
 * كان حفظُ تعديل إشعارٍ يُعيد بثَّه إلى كلّ هاتف: من صحّح حرفًا أزعج الجميع.
 * وصار الإرسالُ فعلًا صريحًا (`resend`) له سببٌ وعدّادٌ وأثرٌ حرج.
 */
class NotificationAdminDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['type' => 0, 'is_active' => 1]);
    }

    private function notification(array $overrides = []): Notification
    {
        $notification = new Notification();
        $notification->forceFill(array_merge([
            'title' => 'صيانة مجدولة الليلة',
            'description' => 'سيتوقف التطبيق ساعتين للصيانة.',
            'receiver' => 'all',
            'status' => 1,
            'send_count' => 1,
            'sent_at' => now()->subDay(),
            'last_send_result' => 'accepted',
        ], $overrides))->save();

        return $notification->fresh();
    }

    private function request(User $admin, array $payload = []): Request
    {
        $request = Request::create('/admin/notification', 'POST', $payload);
        $request->setUserResolver(fn () => $admin);

        return $request;
    }

    public function test_editing_an_existing_notification_does_not_rebroadcast_it(): void
    {
        $admin = $this->admin();
        $notification = $this->notification();
        $sentAt = $notification->sent_at;

        app(NotificationController::class)->update(
            $this->request($admin, [
                'title' => 'صيانة مجدولة الليلة (تصحيح إملائي)',
                'description' => 'سيتوقف التطبيق ساعتين للصيانة.',
                'receiver' => 'all',
            ]),
            $notification->id,
        );

        $fresh = $notification->fresh();
        $this->assertSame('صيانة مجدولة الليلة (تصحيح إملائي)', $fresh->title);
        $this->assertSame(1, (int) $fresh->send_count, 'التعديل أعاد البثّ');
        $this->assertEquals($sentAt->toDateTimeString(), $fresh->sent_at->toDateTimeString(), 'زمن الإرسال تغيّر بالتحرير');

        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'notification',
            'subject_id' => (string) $notification->id,
            'action' => 'NOTIFICATION_UPDATED',
            'decision_code' => 'UPDATED_WITHOUT_RESEND',
        ]);
    }

    public function test_explicit_resend_increments_the_counter_and_is_audited(): void
    {
        $admin = $this->admin();
        $notification = $this->notification();

        app(NotificationController::class)->resend(
            $this->request($admin, ['reason' => 'إعادة إرسال بعد تصحيح موعد الصيانة']),
            $notification->id,
        );

        $this->assertSame(2, (int) $notification->fresh()->send_count);

        $row = \DB::table('audit_decisions')
            ->where('subject_type', 'notification')
            ->where('subject_id', (string) $notification->id)
            ->where('action', 'NOTIFICATION_RESENT')
            ->first();

        $this->assertNotNull($row, 'إعادة الإرسال مرّت بلا أثر');
        $this->assertStringContainsString('تصحيح موعد', (string) $row->reason);
    }

    public function test_resend_without_a_reason_is_refused(): void
    {
        $admin = $this->admin();
        $notification = $this->notification();

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(NotificationController::class)->resend(
            $this->request($admin, []),
            $notification->id,
        );
    }

    public function test_deleting_a_notification_leaves_a_critical_audit_trail(): void
    {
        $admin = $this->admin();
        $notification = $this->notification();
        $id = $notification->id;

        app(NotificationController::class)->delete($this->request($admin, ['id' => $id]));

        $this->assertDatabaseMissing('notifications', ['id' => $id]);
        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'notification',
            'subject_id' => (string) $id,
            'action' => 'NOTIFICATION_DELETED',
        ]);
    }
}
