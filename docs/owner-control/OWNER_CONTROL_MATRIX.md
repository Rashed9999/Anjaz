# مصفوفة تحكّم المالك — تغطية المجالات A–M

**المصدر الرقميّ:** `docs/owner-control/ACTION_INVENTORY.csv` المولَّد من `route:list` على SHA الفرع.
**حالة هذا الملفّ:** مصفوفةُ قياسٍ حيّة، لا إعلانُ اكتمال. العمود «الحالة» يعني حالة *الحوكمة
والدورة الوظيفية* لهذا المجال في هذا الفرع، لا وجودَ الشاشة.

| المجال (الوثيقة) | نطاقات المسارات المقيسة | إجراءات مغيّرة | الحالة | الدليل |
|---|---|---|---|---|
| A — العملاء والحسابات والمحافظ | `customers` · `customer` · `recovery` · `hub.limits` · `support-center.devices` | 20 | **مُثبَت**: دورة الإجراءات (تجميد/تعليق/تفعيل/إغلاق/استعادة) مع preflight وأرشفة شهادة، واستعادة الهاتف بمستندٍ وإثبات رقم | `CustomerCenterTest` + الإغلاق/الإجراءات → 66 (331) · `AccountRecoveryTest` 19 (59) |
| B — المعاملات والنزاعات | `transaction` · `wrong-transfer` · `disputes` · `safe-payments`(نزاعات) | 12 | **مغلقة الثغرة الأساسية**: سقف استرداد واحد على العملية عبر المسارين | `TransactionRefundInvariantTest` (4) |
| C — الخزينة والدفتر والتسويات والأرباح | `hub` · `fees` · `ledger` · `partner-settlements` · `merchant-payouts` · `settlements` · `entitlements` · `catalog` | 50 | **مغلقة**: أهلية المعتمِد الثاني + دليل تمويل مُتحقَّق ومُستهلك | `TreasuryMakerCheckerTest` (11) · `TreasuryFundingEvidenceTest` (8) |
| D — الوكيل | `agents` · `cash-handovers` | 5 | **مُثبَت**: تسويات، حدود، صراف، وتدقيق حركة النقد/تمويل الفرع صار حرجًا | حزم الوكيل → 416 (2044) |
| E — موثّق والتحقق والامتثال | `kyc` · `aml` · `vault` · `review` · `registration-dossiers` | 33 | **مُثبَت للأساس**: قرار هوية ذرّي بتدقيق حرج، ومعاملات موثّق وAML مغطّاة | `KycAuditCriticalityTest` (2) · `Muwathaq*` + `Aml*` → 248 اختبارًا |
| F — التبرعات والجمعيات | `charity` | 18 | **مكتملة الدورة**: إنشاء · مسودة · تعديل · إرسال · اعتماد · رفض · إعادة للتصحيح · إيقاف · استئناف · إغلاق · إلغاء · أرشفة · حذف آمن | `CharityCampaignLifecycleTest` (15) |
| G — الخدمات والبوابات والسياسات | `control-center` · `runtime-settings` · `surface` · `system` · `whatsapp` | 16 | **مُثبَت**: `PAUSE_NEW` يمنع الجديد ولا يقطع التسوية القائمة، حوكمة approvals، وذاكرة/نسخ | `AmialControlCenterTest` · `OperationalControlPlaneV2Test` (ضمن 158) |
| H — الدفع الآمن | `safe-payments` | 4 | **مُثبَت**: حسمٌ واحد لا يتكرّر، حصّتا المشتري/البائع تساويان المحتجز، قرارٌ مقيّد بالأدلّة، وتدقيق حرج | `SafePaymentAdminAuditTest` (10 · 78) |
| I — الموظفون والصلاحيات | `ops`(roles) · `2fa` · `pin` · `two-factor` | 14 | **مغلقة الترقية الذاتية**: لا يعدّل أحدٌ أدوار حسابه | `OperatorRolesAssignmentTest` (12) |
| J — الأمن والمخاطر والدعم | `sentinel` · `insider` · `tickets` · `devices` · `otp` · `security` | 20 | جزئيّ: فكّ حظر الجهاز لا يمنح ثقةً ولا جلسة (مقيس)، والبقية تحتاج مراجعة دورة الحوادث | `SupportConsoleController` · `InsiderDefenseTest` |
| K — التطبيقات والمحتوى والإشعارات | `email-center` · `language` · `category` · `store` · `update` | 20 | غير مُوسَّع | — |
| L — البنية والخادم والمهام | `system` · `saher` · `maintenance` | 12 | جزئيّ: صحّة النظام والساهر قائمان؛ لا shell ولا أسرار | `Saher*Test` · `SystemHealth*` |
| M — التقارير والرقابة | `reporting-center` · `verticals` | 8 | **مُثبَت**: دورة مراجعة التقارير (open→investigating→escalated→closed بمراجعة/مالك)، ملخّص مجدول يُشغَّل ويُوقف، تصدير بصلاحية | `ReportOperationsTest` · `ReportingCenterTest` |

## القراءة الصحيحة لهذه المصفوفة

- «جزئيّ» ≠ «محميّ». كلّ مسارٍ إداريّ هنا يحمل صلاحية `platform:*` (مثبتٌ بـ`OwnerActionRegistryTest`)،
  لكن **دورة الحياة الكاملة** (رفض/إعادة/إغلاق/تدقيق قبل-بعد) لم تُثبَت إلّا لمجالَي F وC وI وبند B.
- «إجراءات مغيّرة» عددُ مسارات POST/PUT/PATCH/DELETE في نطاقات المجال كما وردت في `route:list`.
- لا يُحسب في هذه المصفوفة أيُّ مسارٍ مجمّدٍ للتجار (55 مسارًا) — عزلُهم شرطُ قبولٍ لا بندُ تطوير.

## الفجوات المعلنة (لا تُسكت)

1. مجالات D · E · H · K · M: لم تُراجَع بمعيار الوثيقة بعد.
2. دورة الحوادث الأمنية (J): فكّ الحظر مُثبت، أمّا «فتح تحقيق → دليل → قبول/رفض/تصعيد/إغلاق» فلم تُختبر كدورة.
3. «تعديل بيانات العميل القديم» و«رفض مقترح السياسة» مبنيّان في التحضير، ولم تُعَد مراجعتُهما في هذه الدفعة.
