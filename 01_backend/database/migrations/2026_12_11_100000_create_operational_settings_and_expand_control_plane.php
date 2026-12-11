<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{name_ar:string, description_ar:string, category:string, money_source:?string, is_core:bool}>
     */
    private const CONNECTED_FEATURE_DEFAULTS = [
        'safe_payment' => [
            'name_ar' => 'الدفع الآمن',
            'description_ar' => 'حجز المبلغ حتى تأكيد الاستلام',
            'category' => 'financial',
            'money_source' => 'safe_payment',
            'is_core' => true,
        ],
        'send_money' => [
            'name_ar' => 'تحويل الأموال',
            'description_ar' => 'التحويل بين المحافظ',
            'category' => 'financial',
            'money_source' => 'pending_transfers',
            'is_core' => true,
        ],
        'cash_out' => [
            'name_ar' => 'السحب النقدي',
            'description_ar' => 'سحب عبر الوكلاء',
            'category' => 'financial',
            'money_source' => null,
            'is_core' => true,
        ],
        'cash_in' => [
            'name_ar' => 'الإيداع النقدي',
            'description_ar' => 'شحن الرصيد عبر الوكلاء',
            'category' => 'financial',
            'money_source' => null,
            'is_core' => true,
        ],
        'payment_requests' => [
            'name_ar' => 'طلبات الأموال',
            'description_ar' => 'إنشاء واستقبال طلبات الدفع المباشرة ورموز الطلب',
            'category' => 'financial',
            'money_source' => null,
            'is_core' => false,
        ],
        'family_fund' => [
            'name_ar' => 'الصندوق العائلي',
            'description_ar' => 'صناديق ادّخار ومساهمات عائلية',
            'category' => 'financial',
            'money_source' => 'family_fund',
            'is_core' => false,
        ],
        'donations' => [
            'name_ar' => 'التبرّعات',
            'description_ar' => 'حملات وتبرّعات خيرية',
            'category' => 'financial',
            'money_source' => 'donations',
            'is_core' => false,
        ],
        'bill_pay' => [
            'name_ar' => 'دفع الفواتير',
            'description_ar' => 'كهرباء/ماء/اتصالات عبر مزوّدين',
            'category' => 'financial',
            'money_source' => 'bill_pay',
            'is_core' => false,
        ],
        'whatsapp_bot' => [
            'name_ar' => 'بوت واتساب',
            'description_ar' => 'التحويل والاستعلام عبر واتساب',
            'category' => 'channel',
            'money_source' => null,
            'is_core' => false,
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('operational_settings')) {
            Schema::create('operational_settings', function (Blueprint $table) {
                $table->string('key', 120)->primary();
                $table->string('group_key', 50)->index();
                $table->string('value_type', 24);
                $table->boolean('is_secret')->default(false);
                $table->text('value_json')->nullable();
                $table->text('secret_ciphertext')->nullable();
                $table->string('secret_hint', 32)->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->text('reason')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('operational_setting_histories')) {
            Schema::create('operational_setting_histories', function (Blueprint $table) {
                $table->id();
                $table->string('setting_key', 120)->index();
                $table->unsignedInteger('version');
                $table->text('before_summary')->nullable();
                $table->text('after_summary')->nullable();
                $table->unsignedBigInteger('changed_by')->nullable();
                $table->text('reason');
                $table->string('ip_address', 64)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('control_center_requests')) {
            Schema::table('control_center_requests', function (Blueprint $table) {
                if (! Schema::hasColumn('control_center_requests', 'expected_mode')) {
                    $table->string('expected_mode', 24)->nullable()->after('expected_revision');
                }
                if (! Schema::hasColumn('control_center_requests', 'desired_mode')) {
                    $table->string('desired_mode', 24)->nullable()->after('desired_enabled');
                }
            });
        }

        $now = now();

        if (Schema::hasTable('feature_flags')) {
            foreach (self::CONNECTED_FEATURE_DEFAULTS as $key => $meta) {
                if (! DB::table('feature_flags')->where('key', $key)->exists()) {
                    DB::table('feature_flags')->insert([
                        'key' => $key,
                        'name_ar' => $meta['name_ar'],
                        'description_ar' => $meta['description_ar'],
                        'category' => $meta['category'],
                        'money_source' => $meta['money_source'],
                        'is_core' => $meta['is_core'],
                        'enabled' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        if (Schema::hasTable('control_center_policies')) {
            foreach (array_keys(self::CONNECTED_FEATURE_DEFAULTS) as $key) {
                if (DB::table('control_center_policies')->where('feature_key', $key)->exists()) {
                    continue;
                }
                $wasEnabled = Schema::hasTable('feature_flags')
                    ? DB::table('feature_flags')->where('key', $key)->value('enabled')
                    : null;

                DB::table('control_center_policies')->insert([
                    'feature_key' => $key,
                    'mode' => $wasEnabled === null || (bool) $wasEnabled ? 'RUNNING' : 'PAUSE_NEW',
                    'revision' => 1,
                    'changed_by' => null,
                    'reason' => 'Initial operational policy: preserved pre-migration service state.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('control_center_requests')) {
            Schema::table('control_center_requests', function (Blueprint $table) {
                $drop = [];
                if (Schema::hasColumn('control_center_requests', 'expected_mode')) {
                    $drop[] = 'expected_mode';
                }
                if (Schema::hasColumn('control_center_requests', 'desired_mode')) {
                    $drop[] = 'desired_mode';
                }
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        Schema::dropIfExists('operational_setting_histories');
        Schema::dropIfExists('operational_settings');
    }
};
