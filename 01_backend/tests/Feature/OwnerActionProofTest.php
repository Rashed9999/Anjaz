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
}
