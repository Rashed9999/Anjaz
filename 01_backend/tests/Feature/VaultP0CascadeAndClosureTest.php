<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\User;
use App\Services\AccountClosureService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-VAULT-P0-001 + AMIAL-VAULT-P0-002
 *
 * حارس الدفعة 1 من نظام الأرشيف المصرفي (AMIAL VAULT):
 * 1) منع فقدان الإيصالات وسجلات التوثيق والامتثال عبر ON DELETE CASCADE أو forceDelete.
 * 2) منع إغلاق الحساب عند وجود رصيد بأيّ عملة أجنبية، أو رصيد دفتري، أو صفقة دفع آمن، أو سحب معلّق.
 */
class VaultP0CascadeAndClosureTest extends TestCase
{
    use RefreshDatabase;

    private function insertReceiptFor(User $user): int
    {
        return (int) DB::table('receipts')->insertGetId([
            'receipt_number' => 'RCP-' . strtoupper(Str::random(10)),
            'verification_code' => strtoupper(Str::random(16)),
            'receipt_type' => 'send_money',
            'user_id' => $user->id,
            'reference_transaction_id' => (string) Str::ulid(),
            'amount' => '5000.0000',
            'fee' => '25.0000',
            'net_amount' => '4975.0000',
            'direction' => 'debit',
            'status' => 'pdf_generated',
            'zone_code' => 'SOUTH',
            'issued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_restricts_raw_user_deletion_when_receipt_exists(): void
    {
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $receiptId = $this->insertReceiptFor($customer);

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $cascades = DB::select(
                "SELECT kcu.TABLE_NAME AS tbl
                 FROM information_schema.KEY_COLUMN_USAGE kcu
                 JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                   ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
                  AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
                  AND rc.TABLE_NAME = kcu.TABLE_NAME
                 WHERE kcu.TABLE_SCHEMA = DATABASE()
                   AND kcu.REFERENCED_TABLE_NAME = 'users'
                   AND kcu.TABLE_NAME IN (
                       'receipts',
                       'account_recovery_requests',
                       'muwathaq_account_opening_applications',
                       'muwathaq_review_requests',
                       'kyc_ai_reviews',
                       'aml_user_risk_profiles',
                       'aml_rule_evaluations',
                       'agent_profiles'
                   )
                   AND rc.DELETE_RULE = 'CASCADE'"
            );
            $this->assertEmpty($cascades, 'بقيت علاقة ON DELETE CASCADE على جدول محمي في الأرشيف');
        }

        try {
            DB::table('users')->where('id', $customer->id)->delete();
            $this->fail('كان يجب أن ترفض قاعدة البيانات الحذف المباشر لمستخدم يملك إيصالاً');
        } catch (QueryException) {
            // السلوك المطلوب: RESTRICT يمنع الحذف ويحمي الإيصال.
        }

        $this->assertDatabaseHas('receipts', ['id' => $receiptId, 'user_id' => $customer->id]);
    }

    public function test_user_model_blocks_force_delete_when_financial_records_exist_but_allows_soft_delete(): void
    {
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $receiptId = $this->insertReceiptFor($customer);

        // الحذف المنطقي يبقى متاحاً ولا يمسّ الإيصال
        $customer->delete();
        $this->assertSoftDeleted('users', ['id' => $customer->id]);
        $this->assertDatabaseHas('receipts', ['id' => $receiptId]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/VAULT_PHYSICAL_DELETE_FORBIDDEN/');
        $customer->forceDelete();
    }

    public function test_closure_checks_all_currencies_in_emoney_and_ledger_accounts(): void
    {
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $closures = app(AccountClosureService::class);

        // محفظة الريال صفر، لكن محفظة الدولار تحمل رصيداً!
        DB::table('e_money')->updateOrInsert(
            ['user_id' => $customer->id, 'currency' => 'YER'],
            ['current_balance' => '0.0000', 'held_balance' => '0.0000', 'pending_balance' => '0.0000', 'zone_code' => 'SOUTH', 'created_at' => now(), 'updated_at' => now()]
        );
        DB::table('e_money')->updateOrInsert(
            ['user_id' => $customer->id, 'currency' => 'USD'],
            ['current_balance' => '250.0000', 'held_balance' => '0.0000', 'pending_balance' => '0.0000', 'zone_code' => 'SOUTH', 'created_at' => now(), 'updated_at' => now()]
        );

        $preflight = $closures->preflight($customer);
        $this->assertFalse($preflight['allowed']);
        $codes = array_column($preflight['blockers'], 'code');
        $this->assertContains('WALLET_CURRENT_BALANCE', $codes);

        // نصفّر محفظة الدولار، لكن نضع رصيداً غير مصفّى في الدفتر المحاسبي
        DB::table('e_money')->where('user_id', $customer->id)->where('currency', 'USD')
            ->update(['current_balance' => '0.0000']);

        DB::table('ledger_accounts')->insert([
            'account_code' => 'USER_WALLET_USD_' . $customer->id,
            'account_type' => 'liability',
            'name_ar' => 'محفظة دولار',
            'owner_user_id' => $customer->id,
            'owner_type' => 'user',
            'current_balance' => '15.5000',
            'normal_balance' => 'credit',
            'currency' => 'USD',
            'zone_code' => 'SOUTH',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preflight2 = $closures->preflight($customer->fresh());
        $this->assertFalse($preflight2['allowed']);
        $this->assertContains('LEDGER_NONZERO_BALANCE', array_column($preflight2['blockers'], 'code'));
    }

    public function test_closure_blocks_on_active_safe_payment_and_records_audit_when_settled(): void
    {
        $buyer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $seller = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $admin = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);
        $closures = app(AccountClosureService::class);

        EMoney::where('user_id', $buyer->id)->update([
            'current_balance' => '0.0000',
            'held_balance' => '0.0000',
            'pending_balance' => '0.0000',
        ]);
        DB::table('ledger_accounts')->where('owner_user_id', $buyer->id)->update([
            'current_balance' => '0.0000',
        ]);

        $spId = DB::table('safe_payments')->insertGetId([
            'payment_ulid' => (string) Str::ulid(),
            'buyer_user_id' => $buyer->id,
            'seller_user_id' => $seller->id,
            'title' => 'جهاز حاسوب',
            'description' => 'صفقة ضمان قيد التسليم',
            'amount' => '50000.0000',
            'platform_fee' => '750.0000',
            'held_amount' => '50000.0000',
            'status' => 'funded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preflight = $closures->preflight($buyer);
        $this->assertFalse($preflight['allowed']);
        $this->assertContains('ACTIVE_SAFE_PAYMENT', array_column($preflight['blockers'], 'code'));

        // بعد انتهاء صفقة الضمان يُسمح بالإغلاق ويُسجّل في سلسلة التدقيق
        DB::table('safe_payments')->where('id', $spId)->update(['status' => 'released_to_seller']);

        $result = $closures->close($buyer->fresh(), 'إغلاق بناءً على طلب العميل بعد التسوية', $admin->id);
        $this->assertSame('passed', $result['context']['preflight']);
        $this->assertSame('closed', $buyer->fresh()->lifecycle_state);
        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'user',
            'subject_id' => (string) $buyer->id,
            'action' => 'ACCOUNT_CLOSED_SYSTEMATICALLY',
        ]);
    }
}
