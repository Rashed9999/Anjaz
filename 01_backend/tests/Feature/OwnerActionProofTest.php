<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OwnerDirectiveService;
use App\Services\PlatformRoleService;
use App\Services\TwoFactorAuthService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OwnerActionProofTest extends TestCase
{
    use RefreshDatabase;

    public function test_proof_is_bound_to_action_subject_revision_reason_and_current_owner(): void
    {
        $owner = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($owner, PlatformRoleService::ADMIN);
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->withArgs(fn ($u,$code) => $u->id === $owner->id && $code === '123456')->once()->andReturn(true);
        });
        $service = app(OwnerDirectiveService::class);
        $action = 'review.approve.leadership';
        $reason = 'Owner reviewed the documentary evidence';
        $subject = ['id'=>42,'revision'=>1];
        $proof = $service->verifyAction($owner,$action,'123456',$reason,$subject);
        DB::transaction(fn () => app(\App\Services\FourEyesService::class)->assertRegisteredDecision(
            [$owner->id],$owner,$action,$reason,$subject,$proof
        ));
        try {
            app(\App\Services\FourEyesService::class)->assertRegisteredDecision(
                [$owner->id],$owner,$action,$reason,$subject,null
            );
            $this->fail('Independent decision accepted the maker without proof');
        } catch (DomainException $e) {
            $this->assertSame('FOUR_EYES_VIOLATION',$e->getMessage());
        }
        foreach ([
            ['review.reject.leadership',$reason,$subject],
            [$action,$reason,['id'=>43,'revision'=>1]],
            [$action,$reason,['id'=>42,'revision'=>2]],
            [$action,'A different reason for the decision',$subject],
        ] as [$otherAction,$otherReason,$otherSubject]) {
            try {
                DB::transaction(fn () => $service->assertActionCurrent($owner,$otherAction,$otherReason,$otherSubject,$proof));
                $this->fail('A mismatched owner proof was accepted');
            } catch (DomainException $e) {
                $this->assertSame('OWNER_FORBIDDEN',$e->getMessage());
            }
        }
        $owner->forceFill(['two_factor_secret'=>'rotated-encrypted-secret'])->save();
        $this->expectExceptionMessage('OWNER_FORBIDDEN');
        DB::transaction(fn () => $service->assertActionCurrent($owner,$action,$reason,$subject,$proof));
    }
    public function test_governance_switch_invalidates_prior_proof_and_keeps_hard_invariants(): void
    {
        $owner = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($owner, PlatformRoleService::ADMIN);
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(TwoFactorAuthService::class,fn ($mock) => $mock->shouldReceive('verify')->times(3)->andReturn(true));
        $service = app(OwnerDirectiveService::class);
        $governance = app(\App\Services\OwnerGovernanceService::class);
        $reason = 'Owner reviewed the governance policy';
        $subject = ['id'=>42,'revision'=>1];
        $action = 'review.approve.leadership';
        $proof = $service->verifyAction($owner,$action,'123456',$reason,$subject);
        $this->assertSame(['mode'=>'team','revision'=>2],$governance->change($owner,'team',1,$reason,'123456'));
        try {
            DB::transaction(fn () => $service->assertActionCurrent($owner,$action,$reason,$subject,$proof));
            $this->fail('Team mode accepted solo proof');
        } catch (DomainException $e) { $this->assertSame('INDEPENDENT_APPROVAL_REQUIRED',$e->getMessage()); }
        $this->assertSame(['mode'=>'solo','revision'=>3],$governance->change($owner,'solo',2,$reason,'123456'));
        $this->assertFalse(\App\Services\OwnerActionPolicy::permitsSolo('approval.approve.vault_export'));
        $this->expectExceptionMessage('OWNER_FORBIDDEN');
        DB::transaction(fn () => $service->assertActionCurrent($owner,$action,$reason,$subject,$proof));
    }

}
