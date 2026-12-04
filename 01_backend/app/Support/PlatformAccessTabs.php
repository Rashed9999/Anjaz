<?php

namespace App\Support;

/**
 * قاموس واجهة صلاحيات موظفي المنصة.
 *
 * كل سطر هنا صلاحية مستقلة؛ التبويب تجميع بصري فقط. يجب أن يبقى هذا
 * القاموس متطابقاً مع الصلاحيات التي تفحصها الـmiddleware لأن
 * PlatformPermissionCatalogGuardTest يقارن الطرفين.
 */
final class PlatformAccessTabs
{
    /**
     * @return array<string,array{
     *     label:string, icon:string,
     *     read:array<string,string>, write:array<string,string>}>
     */
    public static function all(): array
    {
        return [
            'executive' => ['label' => 'نظرة عامة', 'icon' => '📊',
                'read' => [
                    'platform.analytics.view' => 'لوحة القيادة والمؤشّرات',
                ],
                'write' => []],

            'customer_support' => ['label' => 'دعم العملاء والحسابات', 'icon' => '👥',
                'read' => [
                    'platform.customers.view' => 'ملفّات العملاء والبحث',
                    'platform.transactions.view' => 'سجلّ العمليّات',
                    'platform.customers.wallets.view' => 'أرصدة محافظ العميل',
                    'platform.customers.notifications.view' => 'إشعارات العميل المُرسَلة',
                    'platform.customers.devices.view' => 'أجهزة العميل وحالتها دون قطع الجلسات',
                    'platform.recovery.view' => 'طلبات استعادة الحساب وحالتها',
                    'platform.tickets.view' => 'تذاكر الدعم',
                    'platform.email.view' => 'مركز البريد والتحقق وسجلّ التسليم',
                ],
                'write' => [
                    'platform.tickets.manage' => 'الردّ على التذاكر وإغلاقها',
                    'platform.customers.notes.create' => 'كتابة ملاحظةٍ في ملفّ العميل',
                    'platform.customers.lifecycle.manage' => 'إنشاء حسابٍ وتعديلُ بياناته',
                    'platform.customers.reset_pin' => 'تصفير الرمز السرّيّ للعميل',
                    'platform.customers.pii.reveal' => 'كشف البيانات الشخصيّة كاملةً (يُسجَّل)',
                    'platform.customers.limits.update' => 'تعديل حدود العميل',
                    'platform.customers.unfreeze.request' => 'طلب رفع التجميد',
                    'platform.customers.close.request' => 'طلب إغلاق حساب',
                    'platform.customers.deceased.request' => 'طلب تسجيل وفاة صاحب الحساب',
                    'platform.wrong_transfer.claim.open' => 'فتح بلاغ تحويل إلى مستلم خاطئ (حجز احترازي)',
                    'platform.email.manage' => 'إبطال تحديات التحقق البريدية النشطة',
                ]],

            'merchants' => ['label' => 'التجّار', 'icon' => '🏪',
                'read' => [
                    'platform.merchants.compliance' => 'ملفّ التاجر وامتثالُه',
                    'platform.merchants.money' => 'مبيعات التاجر وتسوياتُه',
                    'platform.merchants.risk' => 'مخاطر التاجر',
                ],
                'write' => [
                    'platform.merchants.investigate' => 'فتح تحقيقٍ على تاجر',
                    'platform.risk.investigations.create' => 'رفع درجة المخاطر وفتح تحقيق',
                ]],

            'agents' => ['label' => 'الوكلاء والتسويات', 'icon' => '🤝',
                'read' => [
                    'platform.customers.view' => 'ملفّات الوكلاء',
                    'platform.money.view' => 'أرصدة الوكلاء وسيولتُهم',
                ],
                'write' => [
                    'platform.treasury.issue' => 'إصدار سيولةٍ للوكيل',
                    'platform.settlements.decide' => 'اعتماد التسويات ورفضُها',
                ]],

            'finance' => ['label' => 'المالية والدفتر', 'icon' => '📚',
                'read' => [
                    'platform.money.view' => 'الأرصدة والخزانة',
                    'platform.transactions.view' => 'سجلّ العمليّات',
                    'platform.fees.view' => 'الرسوم والعمولات',
                    'platform.reports.view' => 'مركز التقارير المؤسسية والتقارير المالية',
                ],
                'write' => [
                    'platform.money.move' => 'تحريك المال بين المحافظ',
                    'platform.treasury.issue' => 'إصدار سيولة',
                    'platform.fees.update' => 'تعديل الرسوم',
                    'platform.reports.export' => 'تصدير التقارير المالية والتشغيلية',
                ]],

            'compliance' => ['label' => 'الامتثال والتحقق', 'icon' => '🪪',
                'read' => [
                    'platform.audit.view' => 'سجلّ التدقيق',
                    'platform.customers.kyc.view' => 'مراجعة وثائق الهويّة العامة',
                    'platform.registrations.view' => 'ملفّات فتح الحسابات',
                ],
                'write' => [
                    'platform.approvals.decide' => 'اعتماد التوثيق ورفضُه',
                    'platform.customers.kyc.request' => 'طلب وثائقَ ورفعُها',
                    'platform.customers.freeze' => 'تجميد حسابٍ وفكُّه',
                    'platform.registrations.create' => 'إنشاء ملفّ فتح حساب',
                ]],

            // AMIAL-KYC-SENSITIVE-RBAC-001 — هذا تبويب مستقل عمداً.
            // وضعُ هذه المفاتيح تحت «الامتثال» يجعل منح التبويب كاملاً
            // يمنح صور الوجه والحالات المقيدة ضمناً. هنا لا يصل إليها أحد
            // إلا بمنح تبويب الهوية الحساسة أو اختيار الصلاحية نفسها.
            'identity_sensitive' => ['label' => 'الهوية الحساسة', 'icon' => '🔒',
                'read' => [
                    'platform.customers.kyc.biometric.view' => 'عرض الصور البيومترية الحساسة (السيلفي)',
                    'platform.customers.kyc.restricted.view' => 'عرض طابور KYC المقيد ومستنداته',
                ],
                'write' => [
                    'platform.customers.kyc.restricted.decide' => 'اعتماد ورفض حالات KYC المقيدة والتحقق الحضوري',
                ]],

            'risk_security' => ['label' => 'المخاطر والأمن', 'icon' => '🛡️',
                'read' => [
                    'platform.audit.view' => 'سجلّ التدقيق',
                    'platform.customers.security.view' => 'أجهزة العميل وجلساتُه',
                    'platform.customers.devices.view' => 'عرض أجهزة العميل',
                    'platform.staff.security.view' => 'حالة المصادقة الثنائية والأدوار لموظفي المنصّة',
                    'platform.recovery.view' => 'عرض طلبات استعادة الحساب',
                    'platform.ops.status.view' => 'حالة النظام',
                    'saher.view' => 'رادار ساهر — الشاشة',
                    'saher.findings.view' => 'تفاصيل الاكتشافات',
                    'saher.evidence.view' => 'أدلّة الاكتشاف (شيفرةٌ ومسارات)',
                ],
                'write' => [
                    'platform.customers.freeze' => 'تجميد حسابٍ وفكُّه',
                    'platform.customers.sessions' => 'إنهاء جلسات العميل',
                    'platform.recovery.approve' => 'اعتماد استعادة الحساب',
                    'platform.recovery.reject' => 'رفض استعادة الحساب',
                    'platform.security.act' => 'إجراءاتُ الأمن',
                    'platform.aml.investigate' => 'تحقيقُ غسل الأموال',
                    'platform.aml.decide' => 'حسمُ بلاغ غسل الأموال',
                    'saher.scan.run' => 'تشغيل جولة فحصٍ يدويّة',
                    'saher.findings.suppress' => 'كتمُ اكتشافٍ أو الحكمُ عليه',
                    'saher.autofix.quarantine' => 'احتواءُ مسار كتابةٍ خطير وإلغاء احتوائه',
                    'saher.autofix.plan' => 'فتحُ طلب معالجةٍ موثّق لاكتشاف ساهر',
                ]],

            'platform_services' => ['label' => 'خدمات المنصّة والنزاعات', 'icon' => '🧩',
                'read' => [
                    'platform.transactions.view' => 'سجلّ العمليّات',
                    'platform.receipts.view' => 'التحقق من الإيصالات ومراجعتها',
                ],
                'write' => [
                    'platform.disputes.decide' => 'حسمُ النزاعات',
                ]],

            'operations' => ['label' => 'التشغيل والإعدادات', 'icon' => '⚙️',
                'read' => [
                    'platform.ops.view' => 'المهامّ والطوابير',
                    'platform.zones.view' => 'المناطق التشغيليّة',
                    'platform.zones.audit.view' => 'سجلّ تغيّر المناطق',
                ],
                'write' => [
                    'platform.ops.retry' => 'إعادة تشغيل مهمّةٍ متعثّرة',
                    'platform.settings.manage' => 'إدارة الإعدادات',
                    'platform.settings.update' => 'تعديل الإعدادات',
                    'platform.control.approve' => 'اعتماد تغيير تشغيلي حساس من موظف ثانٍ',
                    'platform.zones.assign' => 'إسناد منطقةٍ لحساب',
                    'platform.zones.override' => 'تجاوز المنطقة يدويّاً',
                    'platform.zones.policy.update' => 'تعديل سياسة المناطق',
                ]],

            'staff' => ['label' => 'الموظفون والصلاحيات', 'icon' => '🔐',
                'read' => [
                    'platform.staff.view' => 'قائمة الموظّفين وصلاحيّاتهم',
                ],
                'write' => [
                    'platform.staff.manage' => 'إنشاء موظّفٍ ومنحُ الصلاحيات',
                ]],

            'vault' => ['label' => 'الأرشيف المصرفي والخزنة', 'icon' => '🏛️',
                'read' => [
                    'platform.vault.view' => 'عرض مركز الأرشيف المصرفي وآلة الزمن ومستكشف الأموال',
                    'platform.vault.documents.download' => 'تنزيل وثائق الخزنة الرقمية المختومة (يُسجَّل)',
                ],
                'write' => [
                    'platform.vault.legal_hold.request' => 'طلب فرض أو رفع تجميد قانوني على سجل مؤرشف',
                    'platform.vault.export.request' => 'طلب تصدير حزمة أرشيفية خاضعة للموافقة الثنائية',
                    'platform.vault.integrity.run' => 'تشغيل جولة فحص سلامة الأرشيف والبصمات الرقمية',
                ]],
        ];
    }

    /**
     * رموز تبويب عند مستوى — للتوافق ولمنح المجموعة دفعة واحدة.
     *
     * @return list<string>
     */
    public static function permissionCodes(string $tab, string $level): array
    {
        $definition = self::all()[$tab] ?? null;
        if (! $definition) {
            return [];
        }

        return array_values(array_unique($level === 'write'
            ? array_merge(array_keys($definition['read']), array_keys($definition['write']))
            : array_keys($definition['read'])));
    }

    /** @return array<string,array{label:string,tab:string,level:string}> */
    public static function allPermissions(): array
    {
        $out = [];

        foreach (self::all() as $tab => $definition) {
            foreach (['read', 'write'] as $level) {
                foreach ($definition[$level] as $code => $label) {
                    $out[$code] ??= ['label' => $label, 'tab' => $tab, 'level' => $level];
                }
            }
        }

        return $out;
    }

    public static function isGrantable(string $code): bool
    {
        return isset(self::allPermissions()[$code]);
    }
}
