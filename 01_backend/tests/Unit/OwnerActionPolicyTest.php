<?php

namespace Tests\Unit;

use App\Models\ApprovalRequest;
use App\Services\OwnerActionPolicy;
use PHPUnit\Framework\TestCase;

final class OwnerActionPolicyTest extends TestCase
{
    public function test_all_general_approval_actions_are_classified_and_unknown_actions_fail_closed(): void
    {
        self::assertEqualsCanonicalizing(ApprovalRequest::ACTIONS, array_keys(OwnerActionPolicy::APPROVAL_LEVELS));
        self::assertSame(OwnerActionPolicy::OWNER_DIRECT, OwnerActionPolicy::level('approval.approve.reset_pin'));
        self::assertSame(OwnerActionPolicy::OWNER_GUARDED, OwnerActionPolicy::level('approval.approve.treasury_issuance'));
        self::assertSame(OwnerActionPolicy::HARD_INVARIANT, OwnerActionPolicy::level('approval.approve.vault_export'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('approval.approve.treasury_issuance'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('approval.approve.vault_export'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('approval.reject.treasury_issuance'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('review.approve.unknown'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('review.execute.leadership'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('approval.reject.unknown'));
        self::assertSame('independent', OwnerActionPolicy::legacyApprovalPolicy()['treasury_issuance']);
        $this->expectExceptionMessage('INDEPENDENT_APPROVAL_REQUIRED');
        OwnerActionPolicy::assertSolo('approval.approve.unknown');
    }
}
