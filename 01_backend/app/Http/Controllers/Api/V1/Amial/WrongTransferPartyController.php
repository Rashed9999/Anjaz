<?php
namespace App\Http\Controllers\Api\V1\Amial;

use App\Http\Controllers\Controller;
use App\Models\WrongTransferClaim;
use App\Services\WrongTransferProtectionService;
use Illuminate\Http\Request;

final class WrongTransferPartyController extends Controller
{
    private function claims(Request $r) {
        return WrongTransferClaim::where(function ($q) use ($r) {
            $q->where('claimant_user_id', $r->user()->id)->orWhere('recipient_user_id', $r->user()->id);
        });
    }
    public function index(Request $r) {
        $rows = $this->claims($r)->latest('id')->paginate(20);
        $rows->through(fn ($c) => ['ulid' => $c->claim_ulid, 'transaction_id' => $c->transaction_id,
            'party' => (int) $c->recipient_user_id === (int) $r->user()->id ? 'recipient' : 'claimant',
            'status' => $c->status, 'amount' => (string) $c->amount, 'held' => (string) $c->held_amount,
            'recovered' => (string) $c->recovered_amount, 'outstanding' => $c->outstanding(),
            'hold_expires_at' => $c->hold_expires_at,
            'notice_window' => app(\App\Services\WrongTransferNoticeService::class)->responseWindow($c), 'protection' => array_diff_key(app(WrongTransferProtectionService::class)->snapshot($c), ['objection' => true])]);
        return response()->json(['success' => true, 'data' => $rows]);
    }
    public function object(Request $r, string $ulid) {
        $d = $r->validate(['reason' => 'required|string|min:10|max:1000']);
        return $this->act($r, $ulid, fn ($c) => app(WrongTransferProtectionService::class)->object($c, $r->user(), $d['reason']));
    }
    public function pause(Request $r, string $ulid) {
        return $this->act($r, $ulid, fn ($c) => app(WrongTransferProtectionService::class)->pause($c, $r->user(), 'إلغاء تفويض المستلم'));
    }
    public function authorizeCollection(Request $r, string $ulid) {
        // Preserve party isolation; never request or verify a PIN for a blocked action.
        $this->claims($r)->where('recipient_user_id', $r->user()->id)
            ->where('claim_ulid', $ulid)->firstOrFail();

        return response()->json([
            'success' => false,
            'code' => WrongTransferProtectionService::COLLECTION_BLOCKER,
            'message' => 'التحصيل التلقائي غير متاح؛ الذمة محفوظة دون خصم من الأموال الواردة. تواصل مع الدعم.',
        ], 409);
    }
    public function acknowledge(Request $r, string $ulid) {
        $d = $r->validate(['notice_id' => 'required|integer|min:1', 'acknowledged' => 'accepted']);
        return $this->act($r, $ulid, fn ($c) => app(\App\Services\WrongTransferNoticeService::class)
            ->acknowledge($c, $r->user(), (int) $d['notice_id']));
    }

    public function settle(Request $r, string $ulid) {
        $c = $this->claims($r)->where('recipient_user_id', $r->user()->id)->where('claim_ulid', $ulid)->firstOrFail();
        $d = $r->validate(['pin' => 'required|string|min:4|max:10', 'consent' => 'accepted',
            'amount' => 'required|string|regex:/^\d{1,16}(\.\d{1,4})?$/D',
            'expected_due' => 'required|string|regex:/^\d{1,16}(\.\d{1,4})?$/D']);
        try {
            $receipt = app(\App\Services\WrongTransferRecoveryService::class)->settleVoluntarily(
                $c, $r->user(), $d['amount'], $d['expected_due'], $d['pin'],
                (string) $r->attributes->get('amial.idempotency_key'));
            return response()->json(['success' => true, 'data' => $receipt, 'message' => 'تم السداد الاختياري']);
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e;
        } catch (\DomainException|\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    private function act(Request $r, string $ulid, callable $fn) {
        $c = $this->claims($r)->where('recipient_user_id', $r->user()->id)->where('claim_ulid', $ulid)->firstOrFail();
        try { $fn($c); } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        return response()->json(['success' => true, 'message' => 'تم تسجيل الإجراء']);
    }
}
