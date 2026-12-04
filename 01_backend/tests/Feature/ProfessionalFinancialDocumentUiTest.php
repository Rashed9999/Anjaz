<?php

namespace Tests\Feature;

use App\Services\ReceiptDocumentService;
use Tests\TestCase;

/** AMIAL-DOCUMENT-UI-003 — عقد بصري وأمني موحّد للمستندات المالية. */
class ProfessionalFinancialDocumentUiTest extends TestCase
{
    /** @test */
    public function financial_documents_share_the_verified_a4_identity(): void
    {
        $partial = resource_path('views/receipts/partials/professional-a4-styles.blade.php');
        $this->assertFileExists($partial);

        foreach ([
            resource_path('views/receipts/wallet-voucher.blade.php'),
            resource_path('views/receipts/merchant-invoice.blade.php'),
            resource_path('views/admin-views/transaction/statement.blade.php'),
        ] as $template) {
            $source = file_get_contents($template);
            $this->assertStringContainsString(
                "@include('receipts.partials.professional-a4-styles')",
                $source,
                $template
            );
        }

        $styles = file_get_contents($partial);
        $this->assertStringContainsString('#053391', $styles);
        $this->assertStringContainsString('#feca1e', $styles);
        $this->assertStringContainsString('.verification, .verify', $styles);
    }

    /** @test */
    public function regenerated_receipts_use_the_new_document_version(): void
    {
        $this->assertSame('3', ReceiptDocumentService::DOCUMENT_VERSION);
    }

    /** @test */
    public function customer_receipts_explain_qr_data_minimisation(): void
    {
        foreach (['wallet-voucher', 'merchant-invoice'] as $view) {
            $source = file_get_contents(resource_path("views/receipts/{$view}.blade.php"));
            $this->assertStringContainsString('لا يتضمن رصيد المحفظة', $source);
            $this->assertStringContainsString('رقم', $source);
        }
    }

    /** @test */
    public function android_release_pins_the_ndk_required_by_native_plugins(): void
    {
        $gradle = file_get_contents(base_path('../02_flutter_app/android/app/build.gradle.kts'));

        $this->assertStringContainsString('ndkVersion = "28.2.13676358"', $gradle);
    }
}
