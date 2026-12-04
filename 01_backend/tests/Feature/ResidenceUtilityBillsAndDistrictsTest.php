<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Kyc\ResidenceVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * AMIAL-RESIDENCE-BILLS-001 — خيارات فواتير الكهرباء والمياه والهاتف متاحة
 * ومقبولة كدليل سكن قوي، وقائمة المديريات تُعاد حسب المحافظة المختارة.
 */
class ResidenceUtilityBillsAndDistrictsTest extends TestCase
{
    use RefreshDatabase;

    public function test_evidence_options_include_electricity_water_and_phone_bills(): void
    {
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        Passport::actingAs($customer);

        $res = $this->getJson('/api/v1/amial/me/kyc/residence')
            ->assertOk()
            ->assertJsonPath('success', true);

        $codes = collect($res->json('evidence_options'))->pluck('code')->all();
        $this->assertContains('electricity_bill', $codes);
        $this->assertContains('water_bill', $codes);
        $this->assertContains('phone_bill', $codes);
    }

    public function test_districts_endpoint_returns_districts_for_selected_governorate(): void
    {
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        Passport::actingAs($customer);

        $res = $this->getJson('/api/v1/amial/geo/yemen/districts?governorate=YE-AD')
            ->assertOk()
            ->assertJsonPath('success', true);

        $items = $res->json('data');
        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
        $this->assertArrayHasKey('id', $items[0]);
        $this->assertArrayHasKey('name_ar', $items[0]);
    }

    public function test_customer_can_submit_residence_with_utility_bills(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        Passport::actingAs($customer);

        $districts = $this->getJson('/api/v1/amial/geo/yemen/districts?governorate=YE-AD')
            ->assertOk()
            ->json('data');
        $districtId = (int) $districts[0]['id'];

        foreach (['electricity_bill', 'water_bill', 'phone_bill'] as $billType) {
            $this->assertSame('strong', ResidenceVerificationService::EVIDENCE_TYPES[$billType]['strength']);

            $this->post('/api/v1/amial/me/kyc/residence', [
                'birth_governorate' => 'YE-AD',
                'residence_governorate' => 'YE-AD',
                'residence_district_id' => $districtId,
                'residence_area' => 'حي المنصورة',
                'evidence_type' => $billType,
                'declaration_accepted' => '1',
                'evidence' => UploadedFile::fake()->image("{$billType}.jpg", 600, 600),
            ], ['Accept' => 'application/json'])
                ->assertStatus(201)
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.evidence_type', $billType);
        }
    }
}
