# الإنتاج (Production Reference)

**المرجع التنفيذيّ:** `01_backend/Dockerfile` (+`entrypoint.sh`) و`Dockerfile.prod` ·
`codemagic.yaml` · `docs/التعافي.md` · `DEPLOY_COOLIFY.md`.

## ١. المكوّنات

| المكوّن | القيمة/الموضع |
|---|---|
| المستودع | `Rashed9999/Anjaz` |
| الفرع المنشور | `main` (محمي؛ لا دفع مباشر) |
| المنصّة | Coolify — نشرٌ يدويّ (`Source: Manual`)؛ لا نشرَ تلقائيًّا |
| النطاق | `https://amialpay.com` — شهادة Let's Encrypt تتجدّد تلقائيًّا |
| قاعدة البيانات | MySQL/MariaDB (`DB_*` في بيئة الحاوية) |
| الكاش/الطوابير | قاعدة البيانات (`CACHE_STORE=database` · `QUEUE_CONNECTION=database`) |
| فحص الصحّة | `/health/liveness` (نبض) · `/health/readiness` (جاهزيّة حقيقيّة) |

## ٢. مفاتيحٌ لا تُنشر

`APP_KEY` · `AMIAL_PII_ENCRYPTION_KEY` · `AMIAL_PII_BLIND_INDEX_KEY` ·
مفاتيح Passport · `AMIAL_*_SECRET` · بيانات Coolify/SSH.
لا تُسجَّل في logs ولا تُكتب في Git. وغياب مفتاح PII يمنع الإقلاع — وهو المقصود.

## ٣. حواجز الإقلاع

- `APP_DEBUG` يُحجب من `entrypoint.sh` لا من ملفّ `Dockerfile` غير المنشور.
- `railway-health` لا يُستعمل كإثبات جاهزيّة: مسبارُ النشر يسأل `/health/readiness`
  بنافذة سماحٍ للإقلاع.
- فشلُ المسبار يُفشل النشرة — لا «نجح النشر» لأن nginx أقلع.

## ٤. الهجرات

```bash
php artisan migrate --force        # عند الإقلاع/النشر حسب خطّة النشرة
```

- لا `migrate:fresh` ولا `db:wipe` على الإنتاج.
- الهجرات التوافقية فقط؛ وتراجُعُ هجرةٍ ماليّة يرفض إن استُهلك دليلٌ أو أُرسل إشعار
  (لا إتلاف سجلّ تشغيليّ).

## ٥. ما يمنع الإطلاق اليوم (ضبطٌ لا بناء)

1. **OTP التجربة** (`AMIAL_PILOT_CUSTOMER_PHONE_OTP_ENABLED`) — يبقى طوال التجربة،
   ويُفرَّغ قبل الإطلاق الحقيقيّ بعد ربط مزوّد واتساب/SMS.
2. **قناة إنذار خارجيّة** — تُضبط ثم تُثبت بـ`php artisan amial:alert-test` وفتح الهاتف.
3. **تمرين تعافٍ على الخادم** — لقياس RTO الحقيقيّ (RPO/RTO في `docs/التعافي.md`).

## ٦. قائمة النشر

```bash
cd 01_backend
bash scripts/verify.sh                     # خضراء بالكامل
php artisan amial:health-check             # نبضٌ محلّيّ
bash scripts/smoke.sh                      # دخانٌ بعد النشرة
```

ثم من Coolify: نشرُ `main` بالـSHA المتفق عليه، ومقارنةُ الرأس المنشور بـ`main`،
وسؤال `/health/readiness`، وتفريغُ الكاش إن تغيّرت السياسات.

## ٧. الرجوع (Rollback)

- الصورة/الإصدار السابق يُعاد من Coolify (نشرٌ سابق معروف SHA).
- إن رافق النشرة هجرة: لا رجوعَ أعمى — تُقيَّم الهجرة أوّلًا وتُعالج بقيدٍ/هجرةٍ عكسيّة
  توافقية. ولا تُحذف بيانات.
- `rolling update is not supported` في Coolify ⇒ انقطاعٌ قصير في كلّ نشرة؛ يُقال ولا يُفاجئ.

## ٨. حدود هذا الملفّ

لا يثبت أن الإنتاج يعمل: الإثباتُ في `ACCEPTANCE.md` بقياس SHA منشور، ووصولُ
الإنذار بهاتفٍ حقيقيّ، وتمرينِ استعادةٍ على الخادم.
