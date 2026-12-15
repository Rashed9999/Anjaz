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
            'hold_expires_at' => $c->hold_expires_at, 'protection' => array_diff_key(app(WrongTransferProtectionService::class)->snapshot($c), ['objection' => true])]);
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
        $d = $r->validate(['pin' => 'required|string|min:4|max:10', 'consent' => 'accepted',
            'daily_cap' => 'required|string|regex:/^\d{1,16}(\.\d{1,4})?$/D',
            'protected_floor' => 'required|string|regex:/^\d{1,16}(\.\d{1,4})?$/D',
            'expected_due' => 'required|string|regex:/^\d{1,16}(\.\d{1,4})?$/D']);
        if ($r->user()->pin_locked_until?->isFuture() || !\App\CentralLogics\Helpers::pin_check($r->user()->id, $d['pin'])) {
            return response()->json(['success' => false, 'message' => 'تعذر التحقق من رمز المعاملات'], 403);
        }
        return $this->act($r, $ulid, fn ($c) => app(WrongTransferProtectionService::class)->authorize($c, $r->user(), $d['daily_cap'], $d['protected_floor'], $d['expected_due']));
    }
    private function act(Request $r, string $ulid, callable $fn) {
        $c = $this->claims($r)->where('recipient_user_id', $r->user()->id)->where('claim_ulid', $ulid)->firstOrFail();
        try { $fn($c); } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        return response()->json(['success' => true, 'message' => 'تم تسجيل الإجراء']);
    }
}
