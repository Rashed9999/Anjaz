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
        self::assertTrue(OwnerActionPolicy::permitsSolo('review.cancel.leadership'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('review.close.leadership'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('charity.verify.organization'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('charity.approve.campaign'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('charity.pay.settlement'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('security.unblock.device'));
        self::assertSame('platform.customers.sessions',OwnerActionPolicy::permission('security.unblock.device'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('security.trust.device'));
        foreach (\App\Services\ServiceControlRegistry::CONNECTED_KEYS as $key) {
            foreach (\App\Services\ServiceControlRegistry::VALID_MODES as $mode) {
                $action = 'service.'.strtolower($mode).'.'.$key;
                self::assertTrue(OwnerActionPolicy::permitsSolo($action));
                self::assertSame('platform.settings.update', OwnerActionPolicy::permission($action));
            }
        }
        self::assertFalse(OwnerActionPolicy::permitsSolo('service.running.unknown'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('service.delete.send_money'));
        self::assertTrue(OwnerActionPolicy::permitsSolo('service.cancel.donations'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('approval.reject.unknown'));
        self::assertSame('independent', OwnerActionPolicy::legacyApprovalPolicy()['treasury_issuance']);
        $this->expectExceptionMessage('INDEPENDENT_APPROVAL_REQUIRED');
        OwnerActionPolicy::assertSolo('approval.approve.unknown');
    }
    public function test_profile_rejection_is_direct_but_approval_is_guarded(): void
    {
        self::assertTrue(OwnerActionPolicy::permitsSolo('profile.reject.change'));
        self::assertSame(OwnerActionPolicy::OWNER_GUARDED,OwnerActionPolicy::level('profile.approve.change'));
        self::assertFalse(OwnerActionPolicy::permitsSolo('profile.approve.change'));
    }

}
