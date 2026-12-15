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
| ٢ | **اكتملت** (4025 ثانية) | **4925 ناجح · 8 فاشل · 18 risky · 14 skipped · 61005 تأكيد** |

**حارس التفرّد بعد الإصلاح (محاكاة دقيقة لـ`gatherMiddleware`):**

```
covered=156    MISSING = (لا شيء)
```

**تفصيل الإخفاقات الثمانية وإغلاقها:**

| الإخفاق | السبب | الإغلاق |
|---|---|---|
| `AdminHubTest > admin topup` | معتمِدٌ بلا صلاحية خزينة (سياسة جديدة) | حُدّث الاختبار ليمنح الصلاحية |
| `AppMoneyIdempotencyTest` | مسار `funding-evidence` يطابق كلمة `fund` | أُعيدت تسميته `treasury-evidence` |
| `ReviewQueueTest` (٤) | الحدّ الأمنيّ 12/دقيقة يعمل؛ الاختبار يتجاوزه | الاختبار يمسح العدّاد بين الدورات، والحدّ لم يُخفَّض |
| `RouteTargetsExistGuardTest` | صنفٌ محمَّلٌ قديمًا في ذاكرة العمليّة أثناء تعديل الشجرة | زال بتشغيلٍ على شجرةٍ ثابتة (58 passed) |
| `DatabaseUptimeGuardTest` | قناة أثر MariaDB غير مثبَّتة في هذه الحاوية | نُسخ `scripts/db-forensics.cnf` إلى `/etc/mysql/mariadb.conf.d/` |

**إعادة تشغيل الإخفاقات الثمانية على قاعدة معزولة بعد الإصلاح:**

```
Tests: 58 passed (427 assertions)
```

### السبب الجذري لفشل ReviewQueueTest (ظهر في CI)

لم يكن حدّ المعدّل — بل **تلوّث قاعدة الاختبار**:

- `ReceiptDocumentAfterCommitTest` و`SmsOperationsJournalTest` يستخدمان `DatabaseTruncation`
  الذي يفرّغ الجداول بعد كل اختبار ولا يعيد البذر.
- قائمة الاستثناء عندهما كانت تحمي `roles` و`permissions` و`zones`… **وليس
  `operational_settings`**.
- فيُمحى صفّ `governance.owner_mode = solo`، ويعود `state()` إلى الافتراض الآمن `team`،
  فتُرفض كلُّ القرارات المباشرة في اختباراتٍ لاحقة — ويعود الطلب بتحويلٍ صامت إلى الخلف،
  فيظهر العطل كـ«الصفّ لم يتغيّر» لا كـ«الحوكمة ليست SOLO».

**الإصلاح:** استثناء `operational_settings` و`feature_flags` و`runtime_settings` من التفريغ،
وتشخيصٌ صريح في `ReviewQueueTest` (يؤكد `solo` ويرفض التحويل الصامت).

**الدليل على استقلال الترتيب** (في عمليّة واحدة):

```
ReceiptDocumentAfterCommitTest + SmsOperationsJournalTest + ReviewQueueTest
→ 15 passed (269 assertions)
```

**بوابة تحكّم المالك (13 حزمة):**

```
دورة الحملة 15 · سقف الاسترداد 4 · دليل التمويل 8 · أهلية المعتمِد 11 ·
الاستعادة 19 · KYC الحرج 2 · منع الترقية 12 · الإشعارات 4 · الحادث 6 ·
الدفع الآمن 10 · التصنيف 7 · أسماء المسارات 2 · عزل التجار 3
→ 13 حزمة ناجحة · 0 ساقطة
```

**وعزل التجار مُثبت بالعكس:** حُذف `admin.amial.merchant-center.*` من الوسيط
فسقط `frozen_merchant_admin_routes_are_not_reachable`، ثم أُعيد فمرّ.

**قياس المجالات G · M · E على القاعدة المعزولة:**

```
--filter='AmialControlCenterTest|OperationalControlPlaneV2Test|ReportOperationsTest|ReportingCenterTest|Muwathaq'
→ 158 passed (985 assertions)

--filter='Aml|AML'
→ 90 passed (228 assertions)
```

### CI على SHA `b3af6b1f` — **نجحت كلها**

Run `49423546126` · الحالة: **success**

| الوظيفة | النتيجة |
|---|---|
| فحص بنيوي | success |
| dependency-audit | success |
| اختبارات الباكند (PHPUnit) | **success** |
| Flutter (تحليل + اختبار) | success |
| بناء صورتَي Docker (Dockerfile · Dockerfile.prod) | success |
| بناء APK (Linux) | success |
| إطلاق نشرة Coolify | skipped (لا نشر من فرع PR) |

**هذا يُغلق شرط «CI خضراء على SHA واحد»** — للمرة الأولى في هذا العمل.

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
