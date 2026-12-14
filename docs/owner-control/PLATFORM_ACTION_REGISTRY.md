# سجلّ إجراءات المنصّة (Platform Action Registry)

**المرجع البرمجيّ:** `01_backend/app/Support/OwnerControl/PlatformActionRegistry.php`
**المرجع الرقميّ الكامل:** `docs/owner-control/ACTION_INVENTORY.csv` (مولَّد آليًّا).
**قاعدة التوليد:**

```bash
cd 01_backend
php artisan route:list --json > /tmp/routes.json
python3 scripts/owner-action-inventory.py /tmp/routes.json
```

## القاعدة الحاكمة

1. **كلّ مسارٍ إداريّ مغيّرٍ للحالة (POST/PUT/PATCH/DELETE) له تصنيفٌ حتميّ.**
   من لا قاعدةَ له يُعدّ غير مصنَّف ويسقط الحارس المعماري.
2. **كلّ مسارٍ إداريّ مغيّرٍ يحمل صلاحية `platform:*`** أو استثناءً مكتوبًا بسببه
   (تسعة استثناءات خدمةٍ ذاتيّة: 2FA · دخول · لغة · PIN · كلمة مرور).
3. **لا يُمنح هذا السجلّ وصولًا ولا يمنعه**؛ الصلاحياتُ تبقى في
   `PlatformPermissionMiddleware`، والسجلّ يحدّد **درجة الحوكمة** حين يُوصل الإجراء
   بـ`OwnerDirectiveService`.

## درجات الحوكمة

| الدرجة | المعنى | أمثلة القاعدة |
|---|---|---|
| `direct` | إجراءٌ إداريّ مشروع ينفّذه المالك بسببه وتدقيقه | إعدادات، محتوى، دعم، مناطق |
| `guarded` | إجراءٌ ماليّ أو أمنيّ يحتاج إثباتًا مرتبطًا بالطلب وحراسةً | خزينة، تسويات، رسوم، KYC، AML، control-center |
| `hard_invariant` | فعلٌ حادّ على مجالٍ حسّاس: محوُ أثرٍ أو تصديرُ دليلٍ أو تعديلٌ قسريّ | `delete` · `export` · `override` · `force` على مجالٍ ماليّ/أمنيّ |

## القواعد الحرفية للتصنيف

```
money_domain        ← أيّ مقطعٍ يطابق: hub · treasury · settlements · payouts · refunds ·
                      safe-payments · fees · profit · ledger · transactions · emoney ·
                      wallets · withdrawals · deposits · funding · liquidity ·
                      reconciliation · fx · catalog · plans · entitlements · subscriptions
security_domain     ← kyc · aml · vault · sentinel · security · 2fa · otp · recovery ·
                      devices · sessions · review-queue · control-center · governance ·
                      operator(s) · roles · permissions · audit · saher · wrong-transfer ·
                      approvals · partners · muwathaq · verification
hard_verb_on_sensitive_domain ← delete · destroy · purge · truncate · wipe · export ·
                      download · restore · force · override · impersonate
```

المطابقةُ جزئيّة للمقاطع الأطول من ثلاثة محارف (`require-kyc` يطابق `kyc`) — كي لا
يُصنَّف مسارٌ حسّاس «مباشرًا» لأن اسمه مركّب.

## الحارسان

| الحارس | الملفّ | ما يمنعه |
|---|---|---|
| `every_mutating_admin_route_is_classified` | `tests/Feature/OwnerActionRegistryTest.php` | مسارٌ إداريّ جديد بلا تصنيف |
| `every_mutating_admin_route_requires_a_platform_permission` | نفس الملفّ | مسارٌ إداريّ جديد بلا صلاحية وبلا استثناءٍ مكتوب |

## الأعداد المقيسة (آخر توليد)

| المجال | مسارات مغيّرة | موصولة بالحوكمة مباشرةً | عبر خدمة | غير موصولة |
|---|---|---|---|---|
| admin | 256 | 4 | 12 | 240 |
| api | 358 | 1 | 3 | 354 |
| agent | 37 | 0 | 1 | 36 |
| public | 19 | 0 | 0 | 19 |
| merchant (مجمّد) | 55 | — | — | — |

«غير موصولة» تعني: محميّةٌ بصلاحية، لكن دورتها لم تُمرَّر بعد بـ`OwnerDirectiveService`.
وهي فجوةٌ معلنة، لا نجاح.

## كيف يُضاف إجراء جديد (بلا كسر الحارس)

1. أضف المسار تحت `platform:<code>` المناسب.
2. تأكّد أن اسمه يقع تحت قاعدةٍ معلنة في `PlatformActionRegistry`
   (وإلّا أضف مقطعًا للقواعد **بمراجعة**، لا بتوسيعٍ صامت).
3. اكتب اختبارًا لإجراءٍ على الحالة كما تفعل بقية الاختبارات.
4. شغّل `php artisan test --filter=OwnerActionRegistryTest`.
