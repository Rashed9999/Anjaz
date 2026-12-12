<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\ApprovalService;

trait UsesReviewedPinRecovery
{
    private function reviewedPinRecovery(User $customer): array
    {
        $identity = '870123458';
        $handoff = bin2hex(random_bytes(12));
        $customer->forceFill(['identification_number' => $identity, 'is_kyc_verified' => 1])->save();
        $approvals = app(ApprovalService::class);
        $maker = User::factory()->create(['type' => 0]);
        $checker = User::factory()->create(['type' => 0]);
        $request = $approvals->submit($maker, 'reset_pin', $customer->id, 'In-person recovery fixture');
        $approved = $approvals->approve($checker, $request->id, null, $identity, $handoff);

        return [
            'challenge_id' => $approved->payload['pin_recovery']['challenge_id'],
            'identification_number' => $identity,
            'in_person_code' => $handoff,
        ];
    }
}
