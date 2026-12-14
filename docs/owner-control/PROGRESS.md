# سجلّ تنفيذ AMIAL OWNER CONTROL 360

هذا سجلّ **أدلة**، لا تقرير تقدّم. كلّ سطر فيه قابل لإعادة القياس بالأمر المذكور.
الوثيقة المرجعية: تكليف «AMIAL OWNER CONTROL 360 — Claude Code Engineering Handoff» (2026-12-14).

## الدفعة ٠ — استعادة العمل السابق (منجزة)

| الفحص | القياس | الحكم |
|---|---|---|
| `main` | `be2c2a2f44b0cd59a995c1ff5e665d41f81a4945` | مطابق للوثيقة |
| PR #121 | مفتوح · `MERGEABLE` · `BLOCKED` · 13 ملفًا · +377/−37 · رأس `77be2bf` | مطابق |
| رأس التحضير `4db66c5` | لم يكن محليًا، جُلب من origin، نوعه `commit` | مستردّ |
| اتصال السلسلة | `git merge-base --is-ancestor 77be2bf 4db66c5` = true | سليمة |
| فرق التحضير | 37 ملفًا · +1185/−153 · 11 التزامًا | مطابق |

**تصحيح في الوثيقة:** الـSHA المذكور لالتزام «اعتماد الجمعيات» فيه حرفان مقلوبان.
الصحيح `83f5ace36a8dd1ce4e7948b34e6643402e770e38`، والمذكور `…4e664302e770e38`.

## الدفعة ١ — الجرد (أساس منجز، والتغطية مستمرّة)

الأداة: `01_backend/scripts/owner-action-inventory.py` (تقرأ `route:list` ومسح أجساد الدوال، وتتبع خطوةً واحدة إلى الخدمات).

```bash
cd 01_backend
php artisan route:list --json > /tmp/routes.json
python3 scripts/owner-action-inventory.py /tmp/routes.json
```

المخرجات: `docs/owner-control/ACTION_INVENTORY.csv` و`.md`.

| المجال | إجراءات مغيّرة | موصول مباشرة | موصول عبر خدمة | غير موصول | مجمّد |
|---|---|---|---|---|---|
| admin | 256 | 4 | 12 | 240 | 0 |
| api | 358 | 1 | 3 | 354 | 0 |
| agent | 37 | 0 | 1 | 36 | 0 |
| public | 19 | 0 | 0 | 19 | 0 |
| merchant | 55 | — | — | — | 55 (مجمّد) |

**تحذير قياس:** «غير موصول» مؤشّر أوّليّ من مسحٍ نصّيّ، وليس إثبات تغطية.
كثيرٌ من الإجراءات تحمل صلاحية `platform:*` وتعمل — لكنها لا تمرّ بـ`OwnerDirectiveService`
ولا مفتاحُها مصنَّفٌ في `OwnerActionPolicy`. الفرق بين «محميّ بصلاحية» و«مخضوعٍ لحوكمة المالك
بإثباتٍ مرتبط بالطلب» هو ما يقيسه هذا العمود.

## الدفعة ٣ (أولى) — دورة حياة الحملة الخيرية

كانت الحملة: إنشاء · مسودة · إرسال · اعتماد · إيقاف · حذف. ولا رفضَ ولا إلغاءَ نهائيًّا
ولا إغلاقَ ولا أرشفة — فالرفضُ كان يستلزم الحذف (فيمحو السبب)، والحملةُ المنتهية تبقى «نشطة».

المُنجَز:

| العنصر | الملف |
|---|---|
| حالتان جديدتان (`rejected`, `archived`) بترحيلٍ توافقيّ وتراجُعٍ يرفض تضييق التعداد إن استُعملت | `database/migrations/2026_12_14_130000_extend_charity_campaign_status_lifecycle.php` |
| `rejectCampaign` · `cancelCampaign` · `closeCampaign` · `archiveCampaign` — أقفال صفٍّ، تحقّق حالة، تدقيق حرج، وبصمة تمويل/قرار عند تقديم رمز المالك | `app/Services/CharityService.php` |
| تصنيف المفاتيح الأربعة `OWNER_DIRECT` في السجلّ | `app/Services/OwnerActionPolicy.php` |
| أربع نقاط نهاية تحت `platform.approvals.decide` | `app/Http/Controllers/Admin/AdminCharityController.php` · `routes/admin/amial.php` |
| أزرار الشاشة (رفض · إغلاق · إلغاء نهائي · أرشفة) مع طلب سببٍ إلزاميّ | `resources/views/admin-views/amial/charity/index.blade.php` |
| 8 اختبارات (21 تأكيدًا) | `tests/Feature/CharityCampaignLifecycleTest.php` |

**القياس:**

```
php artisan test --filter=CharityCampaignLifecycleTest   → 8 passed (21 assertions)
php artisan test --filter="CharityServiceTest|DonationsServiceTest|DonationsRegressionTest|CharityPayoutAndFundTraceGuardTest"
                                                          → 71 passed (265 assertions)
php artisan test --filter="ViewAssetIntegrity|AdminPanelReachabilityGuard|OwnerActionProof|ReviewQueue"
                                                          → 23 passed, 1 failed (قائمٌ قبل هذا العمل)
```

**الحارس جُرّب بالعكس:** أُزيل شرط «بلغت الهدف أو انقضى الأجل» من `closeCampaign`،
فسقط الاختبار `close_requires_goal_reached_or_deadline_passed`، ثم أُعيد فمرّ.

## قرارات يجب أن تُعرف

1. **الإلغاء لا يمحو شيئًا.** التبرّعات والإيصالات والقيود تبقى، ويُكتب في التدقيق الحرج
   عددُ التبرّعات وإجماليها وصافي ما لم يُسوَّ بعد — فلا يُغلق الملفّ ويُنسى حقّ الجمعية.
2. **لا استئناف بعد إلغاء نهائيّ.** `approveCampaign` يقبل `paused` وحدها؛ أُضيف اختبارٌ يثبت ذلك.
3. **«الإغلاق» يُخزَّن `completed`** — القيمة كانت موجودة في المخطّط؛ لم تُخترع قيمة سادسة
   بلا داعٍ، والأرشفةُ `archived` جديدة.

## مانع قائم (ليس من هذا العمل)

`Tests\Feature\ReviewQueueTest::test_owner_can_decide_own_documentary_review_in_all_registered_areas`
يفشل بـ**429** بدل 403. أُثبت أنه يفشل **على رأس PR #121 نفسه** (`77be2bf`) في worktree منفصل،
فهو قائمٌ قبل التحضير وقبل هذا التغيير. السبب: الدورة تُرسل ~60 طلبًا في أقلّ من دقيقة فتضرب
محدِّد المعدّل. يحتاج قرارًا: توسيع الحدّ في الاختبار أو إعادة تصميمه — **ولم يُخفَّض أيُّ حدٍّ
أمنيّ لأجله**.

## الدفعة ٢ (أولى) — سجلّ تصنيف إجراءات الإدارة

الفراغ المقيس: 256 إجراءً إداريًّا مغيّرًا للحالة، و`OwnerActionPolicy` تعرف 16 منها.
فأُضيف سجلّ تصنيف مركزيّ (`PlatformActionRegistry`) لا يمنح وصولًا بل يصنّف درجة الحوكمة:

| القاعدة | النتيجة |
|---|---|
| مجال مال (`treasury` · `settlements` · `refunds` · `ledger` · `fees` …) | `guarded` |
| مجال هوية/أمن (`kyc` · `aml` · `vault` · `control-center` · `2fa` …) | `guarded` |
| فعل حادّ على مجال حسّاس (`delete` · `export` · `override` · `force`) | `hard_invariant` |
| إدارة عاديّة (محتوى · دعم · مناطق · إعدادات تشغيل) | `direct` |

**الحارسان المعماريّان** (وكلاهما جُرّب بالعكس):

1. `every_mutating_admin_route_is_classified` — أي مسار إداريّ مغيّرٍ يُضاف بلا تصنيف يسقط.
2. `every_mutating_admin_route_requires_a_platform_permission` — أي مسار بلا
   `PlatformPermissionMiddleware` وبلا استثناءٍ مكتوبٍ بسببه يسقط. الاستثناءات تسعة فقط،
   كلها خدمةٌ ذاتيّة على حساب الموظّف (2FA · دخول · لغة · PIN · كلمة مرور).

القياس: `OwnerActionRegistryTest` → 7 passed (27 assertions). وبالعكس: حُذف استثناء
`admin.amial.locale` فسقط الحارس وسمّى المسار، ثم أُعيد فمرّ.

## P0-B — سقف الاسترداد الموحَّد على العمليّة (منجز)

**الثغرة القابلة للاستغلال:** مسار النزاع (`dispute_resolution`, `source_id=trx`) ومسار
التحويل الخاطئ (`wrong_transfer_recovery`, `source_id=claim_ulid`) يردّان المال لنفس المُرسِل
بمفتاحين مختلفين. فحصُ كلّ مسارٍ كان ينظر إلى مفتاحه وحده ⇒ يمكن ردّ المبلغ مرّتين:
إعادة رصيدٍ من النزاع + حجزٍ وصرفٍ من المستلِم في الدعوى.

**العلاج:** `App\Services\Ledger\TransactionRefundInvariant` — المرجعُ العمليّةُ وعملتُها،
لا مفتاحُ المسار:
- `recoveredTotal()` يجمع قيود المسارين للعمليّة (بما فيها قيود الدعاوى المرتبطة بها).
- `assertRoomFor()` يرفض أيّ استردادٍ يتجاوز المبلغ الأصليّ.
- `hasRecoveryFromOtherPath()` يمنع فتح دعوى على عمليّةٍ ردّها النزاع.

**مُوصَل في:** `DisputeController::changeStatus('disputed')` · `WrongTransferRecoveryService::open`
· `WrongTransferRecoveryService::resolve`.

**القياس:** `TransactionRefundInvariantTest` → 4 passed (6 assertions).
اختبارات الانحدار ذات الصلة → 30 passed (116 assertions).
**وبالعكس:** عُطّل فحص `open()` فسقط اختبار منع الدعوى بعد ردّ النزاع، ثم أُعيد فمرّ.

## C — «المعتمِد الثاني» صار أهليةً لا وجودًا (منجز)

**الضعف المقيس:** `PlatformTreasuryService::hasAnotherApprover()` كانت تسأل:
«أيُّ حسابِ مشرفٍ نشطٍ غيرِ الطالب؟» — فمشرفُ دعمٍ بلا صلاحية مالٍ يُعدّ «عيناً ثانيةً»
للخزينة. فإن طُلب إصدارٌ لمستحقّ، قُبل الطلبُ وانتظر اعتمادًا لا يستطيع أحدٌ تقديمَه،
أو فُتح بابُ إصدارِ المال لمن ليست له أهليّةُ المال.

**العلاج:** الشرط صار `hasPlatformPermission('platform.treasury.issue')` — نفسُ الصلاحية
التي يعتمد بها الطلب. وحُدّث مُهيّئ الاختبارات ليمنح المعتمِد صلاحيته بدل الاعتماد على النشاط.

**القياس:** `TreasuryMakerCheckerTest` → 11 passed (43 assertions)، منها اختباران جديدان:
- مشرفٌ نشطٌ بلا الصلاحية **لا** يُعدّ معتمِدًا (يرمي `لا مشرفَ ثانٍ يعتمد الطلب`).
- مشرفٌ يحمل الصلاحية يُعدّ معتمِدًا ويُنشأ الطلب.

**وبالعكس:** أُعيد الشرط القديم (`isNotEmpty`) فسقط الاختبار، ثم أُعيد فمرّ.

## F — تعديل مسودة الحملة (منجز)

**الفجوة:** لم يكن في المشروع إجراءُ تعديلٍ لحملةٍ قائمة إطلاقًا. من أخطأ في مبلغٍ أو عنوانٍ
قبل الإرسال لا يملك إلّا حذف المسودة وإعادة إنشائها — فيضيع رقمُها ورابطُها وسجلُّها.

**المُضاف:** `updateCampaign` — المسودة وحدها تُعدَّل (بعد الإرسال صار للمبلغ أثرٌ يُراجَع،
وتعديله صامتًا يهدم معنى الاعتماد). قفلُ صفّ، تحقّق جمعيةٍ موثّقة، رفض هدفٍ ≤ صفر وأجلٍ ماضٍ،
وتدقيق حرج يحمل **قبل/بعد** للحقول التي مُسّت فقط (لا «عُدّلت الحملة»).

**يظهر في:** لوحة الإدارة ← الجمعيات والتبرّعات ← تبويب الحملات ← زرّ «تعديل المسودة» في صفّ
المسودة؛ يُعيد استعمال النموذج نفسه إلى وضع التعديل (`PUT /campaigns/{ulid}`) ثم يُعيده للإنشاء.
لا يظهر في تطبيق العميل (لا يرى المسودات أصلًا).

**القياس:** `CharityCampaignLifecycleTest` → 12 passed (32 assertions)، أربعةٌ منها للتعديل
(تعديلٌ يُكتب قبل/بعد · غير المسودة يُرفض · الأجل الماضي يُرفض · التصنيف direct).
وفحصُ جافاسكربت القالب بـ`node --check` → OK.

## التالي

- إكمال الجرد: ربط كل مفتاح إجراء بمساره (المصفوفة الآن على مستوى المسار والصلاحية، لا على مستوى المفتاح).
- الدفعة ٢: توحيد السجلّ الموجود (`OwnerActionPolicy` · `OwnerDirectiveService`) وتصنيف المفاتيح المستخدمة فعلًا.
- بقية مجالات الدفعة ٣: المعاملات والنزاعات، الخزينة، الوكيل، موثّق، الخدمات.
