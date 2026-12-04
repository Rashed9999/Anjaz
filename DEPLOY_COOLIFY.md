# نشر أميال باي على Coolify — دليل جاهز للّصق (من الهاتف)

## 0) ما تحتاجه
- خادم سحابي Ubuntu 24.04 (Hetzner موصى به لمستخدم الهاتف — انظر أدناه).
- **دومين رخيص** (Namecheap / Porkbun / Cloudflare) — .com ~$10/سنة، أو
  .site/.xyz ~$2 للتجربة. (يمكنك التجربة أولاً بلا دومين عبر عنوان IP
  التلقائي من Coolify sslip.io، لكن الدومين أفضل لـ SSL والعرض على البنك.)

## ★ المسار الأسهل من الهاتف: Hetzner + تثبيت تلقائي (بلا SSH)
1. أنشئ حساباً على **console.hetzner.cloud** (من متصفّح الهاتف).
2. **New Project** → **Add Server**.
3. **Location**: Singapore (أقرب لليمن).
4. **Image**: Ubuntu 24.04.
5. **Type**: **CX22** (2 vCPU / 4GB — كافٍ ورخيص) أو CPX21.
6. انزل إلى **Cloud config** والصق هذا (يثبّت Coolify وحده عند الإقلاع):
   ```
   #cloud-config
   runcmd:
     - curl -fsSL https://cdn.coollabs.io/coolify/install.sh | bash
   ```
7. سمِّ الخادم → **Create & Buy now**.
8. انتظر ~2 دقيقة للإقلاع ثم ~5 دقائق ليكتمل تثبيت Coolify.
9. افتح من متصفّح الهاتف: `http://SERVER_IP:8000` وأنشئ حساب المدير.
   (الـ IP تجده في صفحة الخادم داخل Hetzner.)

> بديل Contabo: اطلب VPS بـ Ubuntu، ثم من تطبيق **Termius** (SSH على الهاتف)
> اتصل بالخادم والصق أمر التثبيت:
> `curl -fsSL https://cdn.coollabs.io/coolify/install.sh | bash`

## 1) بعد فتح Coolify — كل ما يلي بالنقر من متصفّح الهاتف

## 2) الدومين
- وجّه سجل A من دومينك إلى IP الخادم:
  `api.YOURDOMAIN.com  →  SERVER_IP`
- في Coolify سيصدر شهادة SSL تلقائياً لهذا الدومين.

## 3) قاعدة البيانات (داخل Coolify)
Project → Resources → **+ New** → **Database → MySQL 8**.
انسخ من صفحتها: اسم القاعدة، المستخدم، كلمة المرور، والـ Host الداخلي
(يكون اسم الخدمة، مثل `mysql-xxxx`).

## 4) التطبيق (الخادم Laravel)
Resources → **+ New** → **Public/Private Repository** → اختر مستودع GitHub
`rashed9999/anjaz`، الفرع الذي ستنشره، و**Build Pack = Dockerfile**،
و **Base Directory = `01_backend`** (مهم — الـ Dockerfile داخل 01_backend).
Ports Exposes: **80**.  Healthcheck Path: **`/railway-health`**.

## 5) متغيّرات البيئة (الصقها في تبويب Environment Variables للتطبيق)
> أنشئ مفاتيح خاصة عند التثبيت الأول. عند تحديث خدمة قائمة استخدم مفاتيحها المحفوظة. تدوير مفاتيح التشفير يحتاج إلى خطة مستقلة تحفظ إمكانية قراءة البيانات السابقة.

```
APP_NAME=AmialPay
APP_ENV=production
APP_KEY=base64:REPLACE_WITH_NEW_KEY
APP_DEBUG=false
APP_URL=https://api.YOURDOMAIN.com

LOG_CHANNEL=stack
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=mysql-xxxx          # اسم خدمة MySQL الداخلي من Coolify
DB_PORT=3306
DB_DATABASE=REPLACE
DB_USERNAME=REPLACE
DB_PASSWORD=REPLACE

CACHE_DRIVER=database
CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database

# مفاتيح تشفير بيانات العملاء (PII) — ولّد جديدة للإنتاج:
#   php artisan tinker --execute="echo base64_encode(random_bytes(32));"
AMIAL_PII_ENCRYPTION_KEY=REPLACE_32_BYTE_BASE64
AMIAL_PII_BLIND_INDEX_KEY=REPLACE_32_BYTE_BASE64

AMIAL_DEMO_OTP=
AMIAL_PILOT_CUSTOMER_PHONE_OTP_ENABLED=false
AMIAL_ALLOW_DEMO_ACCOUNTS=false
```

## 6) تحديث خدمة قائمة

سجّل معرّف النسخة العاملة ومرجع النسخة الاحتياطية قبل التحديث. يتولى برنامج بدء الحاوية ترحيل قاعدة البيانات. أزل من تعليمات التحديث الدوري أوامر إنشاء الحسابات التجريبية وإعادة توليد مفاتيح Passport وإنشاء عميل شخصي عند كل تحديث. احتفظ بمفاتيح Passport المستمرة بين عمليات النشر.

طابق معرّف Git الكامل في آخر نشر ناجح داخل Coolify مع معرّف الإصدار الذي اجتاز اختبارات الخادم. افحص حالة المورد ثم شغّل أمر الجاهزية على نطاق الخدمة. سجّل النتيجة قبل قبول الإصدار.

```bash
php artisan amial:readiness --base=https://amialpay.com
```

## 6.1) نطاق التاجر — merchant.amialpay.com

نطاق مستقل لبوابة التاجر على **تطبيق Laravel الحالي نفسه**، بلا خدمة ثانية أو قاعدة بيانات منفصلة.
احتفظ بـ `APP_URL` على النطاق الرئيسي، وبنطاق تطبيق Flutter/API كما هو. لا يُفعَّل الفصل قبل نجاح اختبارات الويب.

1. أضف سجل DNS: اسم `merchant` ونوع `A` إلى IP خادم Coolify، أو `CNAME` إلى النطاق الرئيسي إذا كانت إعدادات DNS تسمح.
2. في Coolify أضف `https://merchant.amialpay.com` إلى نطاقات **نفس تطبيق Laravel**، ثم تحقّق من إصدار TLS/HTTPS لهذا الاسم.
3. اترك `SESSION_DOMAIN=` فارغاً و`SESSION_SECURE_COOKIE=true` في الإنتاج. بوابة التاجر تستعمل كوكي جلسة مخصصة ومستقلة.
4. **بعد DNS والشهادة فقط** ضع `AMIAL_MERCHANT_HOST=merchant.amialpay.com` في متغيرات بيئة التطبيق، ثم أعد النشر وافرغ config/route cache بالطريقة المتبعة في النشر.
5. تحقق من `https://merchant.amialpay.com` (يحوّلك إلى `/merchant`) و`https://merchant.amialpay.com/login` (إلى `/merchant/login`). الرابط القديم `https://amialpay.com/merchant/login` يجب أن يحوّل GET فقط قبل إدخال كلمة المرور.
6. جرّب دخول مالك تاجر، المحفظة، الباقات، القطاع، ثم خروج الجلسة. لا تحجب وصول التاجر من التطبيق حتى تنجح هذه المسارات على بيئة تجريبية.

للتراجع الآمن عند تعذّر DNS/TLS: اجعل `AMIAL_MERCHANT_HOST` فارغاً وأعد نشر الإعدادات؛ تعود بوابة `/merchant` على النطاق الرئيسي.

## 7) النسخ الاحتياطي (إلزامي لمشروع مالي)
في صفحة قاعدة MySQL داخل Coolify → **Backups** → فعّل جدولة يومية
(وربطها بتخزين S3 إن أمكن). لا تؤجّل هذا.

## 8) تحديث التطبيق (Flutter) ليشير للخادم الجديد
في `02_flutter_app/lib/util/app_constants.dart` بدّل الـ baseUrl إلى
`https://api.YOURDOMAIN.com`، ثم أعِد بناء APK عبر Codemagic.

---

## قبل فتح الخدمة للجمهور

- تحقق من تعطيل حسابات العرض الموجودة بعد مراجعة مالك النظام.
- اختبر استعادة النسخة الخارجية في بيئة معزولة وفق [دليل الاستعادة](docs/BACKUP_RESTORE_RUNBOOK.md).
- تحقق من وصول التنبيه التجريبي للمناوب ومن تفعيل حساب اختبار واسترداده وفق [دليل إصدار الرسائل](docs/AMIAL_SMS_RELEASE_GATE.md).
- تحقق من تفعيل المصادقة الثنائية لحساب الإدارة.
