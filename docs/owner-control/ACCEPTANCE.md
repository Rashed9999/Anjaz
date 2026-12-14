# معايير القبول — أدلة قابلة لإعادة القياس

كلُّ سطرٍ هنا أُعيد قياسُه بعد آخر تعديل. الأوامر مذكورة كما شُغّلت، والمخرجات مختصرة
بالأرقام الحاسمة. ولا يُقرأ «نجح» بلا رقمه.

## بيئة القياس

| البند | القيمة المقيسة |
|---|---|
| PHP | 8.3.6 (cli) |
| قاعدة الاختبار | MySQL 8.4.13 على `127.0.0.1:3307` (قاعدة معزولة `amial_pay_test`) |
| قاعدة التطوير | MariaDB 10.11 على `127.0.0.1:3306` |
| رأس الفرع | `4db66c5b` + ستّة التزامات محلية فوقه |
| المسارات في التطبيق | 1448 مسارًا؛ منها 721 مغيّرة للحالة؛ 256 إدارية مغيّرة |

## أدلة الدفعات

| الدفعة | الأمر | النتيجة |
|---|---|---|
| دورة حياة الحملة (F) | `php artisan test --filter=CharityCampaignLifecycleTest` | 15 passed (39 assertions) |
| سجلّ التصنيف والحارسان | `php artisan test --filter=OwnerActionRegistryTest` | 7 passed (27 assertions) |
| سقف الاسترداد الموحَّد (B) | `php artisan test --filter=TransactionRefundInvariantTest` | 4 passed (6 assertions) |
| انحدار النزاع/التحويل الخاطئ | `--filter="WrongTransferRecoveryGuardTest\|DisputeDecisionDoesNotLieGuardTest"` | 30 passed (116 assertions) |
| أهلية معتمِد الخزينة (C) | `php artisan test --filter=TreasuryMakerCheckerTest` | 11 passed (47 assertions) |
| دليل تمويل الخزينة (C) | `php artisan test --filter=TreasuryFundingEvidenceTest` | 8 passed (17 assertions) |
| منع الترقية الذاتية (I) | `php artisan test --filter=OperatorRolesAssignmentTest` | 12 passed |
| استعادة الهاتف المفقود (A) | `php artisan test --filter=AccountRecoveryTest` | 19 passed (59 assertions) |

## الحارس بالعكس (القاعدة الثانية)

كلُّ حارسٍ أُسقط عمدًا ثم أُعيد، والاختبار المسجَّل هو الذي سقط:

| الحارس | كيف أُسقط | النتيجة |
|---|---|---|
| شرط «الهدف أو الأجل» في `closeCampaign` | حُذف الشرط | سقط `close_requires_goal_reached_or_deadline_passed` |
| صلاحية المعتمِد الثاني | أُعيد `isNotEmpty` | سقط `active_admin_without_treasury_permission_is_not_an_approver` |
| منع الدعوى بعد ردّ النزاع | `if (false && …)` | سقط `wrong_transfer_cannot_be_opened_after_a_dispute_refund` |
| صلاحية إدارية لكل مسار | حُذف استثناء `admin.amial.locale` | سقط الحارس وسمّى المسار |
| دليل التمويل قبل الإصدار | `$evidence = null` | سقط `guarded_owner_issuance_requires_existing_limits…` |
| إثبات الرقم الجديد | `if (false)` | سقط `lost_phone_approval_is_refused_when_new_number_otp_is_unverified` |
| الترقية الذاتية | `if (false)` | سقط `an_admin_cannot_grant_themselves_another_role` |

## سجلّ جولات المجموعة الكاملة

| الجولة | الحالة | ما سُجّل |
|---|---|---|
| ١ | **قُتلت** (SIGKILL) عند ~٤٠ دقيقة | بسبب تشغيل اختبارات متزامنة معها (خطأ توقيت)؛ لا نتيجة تُحتسب |
| ٢ | جارية (سجلّها `/tmp/opencode/full-suite.log`) | حتى الآن: 128 حزمة PASS · إخفاقان التُقطا وأُصلحا في الشجرة: `AdminHubTest` (سياسة المعتمِد المؤهّل) و`AppMoneyIdempotencyTest` (مسارٌ سمّيتُه `funding-evidence` فطابق كلمة `fund` فأُعيدت تسميته `treasury-evidence`) |

**حارس التفرّد بعد الإصلاح (محاكاة دقيقة لـ`gatherMiddleware`):**

```
covered=156    MISSING = (لا شيء)
```

**لم تُحتسب الجولة ٢ نتيجةً بعد** لأنها انطلقت قبل الإصلاحين؛ تُعاد على الشجرة المُصلَحة.

## ما لم يُثبَت بعد (لا يُحسب نجاحًا)

1. **المجموعة الكاملة** على SHA واحد — جارية، ولا تُحتسب حتى تُعاد بعد الإصلاحين.
2. **CI على GitHub** — لم يُدفع الفرع بعد عمدًا (تعليمة الوثيقة: لا دفع كل التزام).
3. مجالات D · E · H(كاملة) · K · M — لم تُراجَع بمعيار الوثيقة.
4. اختبار المتصفّح/الأزرار لشاشات هذه الدفعة (`click-check`) — يحتاج جلسة مشرف حقيقية.

## الموانع المعلنة

- `ReviewQueueTest > owner can decide own documentary review in all registered areas` يفشل بـ429
  (تجاوز حدّ المعدّل) على رأس PR #121 نفسه (`77be2bf`) — قائمٌ قبل هذا العمل، وأُثبت في worktree منفصل.
- `resources/lang/ar/messages.php` يتلوّث وقت التشغيل لأن `translate()` تكتب المفاتيح المفقودة
  في الملف؛ لا يُلتزَم ما تكتبه.
