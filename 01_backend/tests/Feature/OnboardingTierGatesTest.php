<?php

namespace Tests\Feature;

use App\Models\KycDocument;
use App\Models\User;
use App\Services\Kyc\CustomerVerificationJourneyService;
use App\Services\Kyc\ResidenceVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AMIAL-AXIS9-TIERS-001 — **بوابات المستويات الثلاثة كما هي في الكود.**
 *
 * المصدر: `CustomerVerificationJourneyService` (مصدر شروط رحلة العميل
 * الفرد حصراً). لا سياسة جديدة هنا؛ إثباتٌ للسياسة القائمة.
 */
class OnboardingTierGatesTest extends TestCase
{
    use RefreshDatabase;
    private function journey(string $residence = ResidenceVerificationService::STATUS_VERIFIED): CustomerVerificationJourneyService
    {
        $residenceService = $this->mock(ResidenceVerificationService::class);
        $residenceService->shouldReceive('forUser')->andReturn(['status' => $residence]);

        return new CustomerVerificationJourneyService($residenceService);
    }

    private function user(bool $phoneVerified): User
    {
        $user = new User();
        $user->is_phone_verified = $phoneVerified ? 1 : 0;

        return $user;
    }

    public function test_tier_one_needs_both_a_verified_phone_and_a_verified_residence(): void
    {
        $this->assertFalse($this->journey()->tierOneReady($this->user(false)), 'هاتف غير موثق فتح المستوى الأول');
        $this->assertFalse(
            $this->journey(ResidenceVerificationService::STATUS_PENDING)->tierOneReady($this->user(true)),
            'سكن غير معتمد فتح المستوى الأول',
        );
        $this->assertTrue($this->journey()->tierOneReady($this->user(true)));
    }

    public function test_tier_one_requirements_report_each_gate_separately(): void
    {
        $requirements = $this->journey()->requirementsFor($this->user(false), 1);
        $byCode = collect($requirements)->keyBy('code');

        $this->assertSame(['phone', 'residence'], $byCode->keys()->all());
        $this->assertFalse($byCode['phone']['complete']);
        $this->assertTrue($byCode['residence']['complete']);

        $withPhone = collect($this->journey()->requirementsFor($this->user(true), 1))->keyBy('code');
        $this->assertTrue($withPhone['phone']['complete']);
    }

    public function test_tier_two_requires_tier_one_and_tier_three_adds_ownership(): void
    {
        $tierTwo = collect($this->journey()->requirementsFor($this->user(false), 2))->keyBy('code');
        $this->assertArrayHasKey('tier1', $tierTwo);
        $this->assertArrayHasKey('identity_document', $tierTwo);
        $this->assertFalse($tierTwo['tier1']['complete'], 'Tier 2 مرّ بلا Tier 1');

        $tierThree = collect($this->journey()->requirementsFor($this->user(true), 3, ['ready' => false]))->keyBy('code');
        $this->assertArrayHasKey('ownership', $tierThree);
        $this->assertFalse($tierThree['ownership']['complete'], 'ملكية غير مُثبتة فتحت Tier 3');

        $proven = collect($this->journey()->requirementsFor($this->user(true), 3, ['ready' => true]))->keyBy('code');
        $this->assertTrue($proven['ownership']['complete']);
    }

    public function test_both_registration_paths_remain_distinct(): void
    {
        $source = file_get_contents(app_path('Services/Muwathaq/MuwathaqAccountOpeningService.php'));

        $this->assertStringContainsString('standard_customer', $source, 'مسار الرجال غير موجود');
        $this->assertStringContainsString('women_progressive', $source, 'مسار النساء غير موجود');
    }

    public function test_tier_two_needs_both_approved_identity_faces(): void
    {
        $user = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'is_active' => 1, 'is_phone_verified' => 1,
            'phone' => '967771230099',
        ]);
        $journey = $this->journey();

        $before = collect($journey->requirementsFor($user, 2))->keyBy('code');
        $this->assertFalse($before['identity_document']['complete'], 'Tier 2 فُتح بلا مستند');

        foreach ([KycDocument::TYPE_ID_FRONT, KycDocument::TYPE_ID_BACK] as $type) {
            DB::table('kyc_documents')->insert([
                'user_id' => $user->id,
                'doc_type' => $type,
                'encrypted_path' => 'vault/' . $type . '.bin',
                'size_bytes' => 10,
                'status' => KycDocument::STATUS_APPROVED,
                'document_expires_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $after = collect($journey->requirementsFor($user->fresh(), 2))->keyBy('code');
        $this->assertTrue($after['tier1']['complete'], 'Tier 1 غير مكتمل مع هاتف وسكن معتمدين');
        $this->assertTrue($after['identity_document']['complete'], 'وجها الهوية المعتمدان لم يفتحا Tier 2');
    }
}
