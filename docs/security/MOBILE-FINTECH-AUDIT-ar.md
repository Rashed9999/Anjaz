# تدقيق أميال باي قبل الإطلاق

3 ديسمبر 2026. النطاق هو تطبيق العميل Android وخادم Laravel وملفات بنائهما. مستوى الخطورة تقدير للأثر قبل المعالجة أو للملاحظة المفتوحة. الرمز — يعني أن الصف توثيق لتغطية فحص أو اختبار ولم تُسند إليه ثغرة مؤكدة.

| البند | الخطورة | الملف والسطر | نتيجة الفحص والإصلاح وحالة الإثبات |
|---|---|---|---|
| م1 | High | [02_flutter_app/lib/data/api/secure_storage_helper.dart:40](../../02_flutter_app/lib/data/api/secure_storage_helper.dart#L40) | نقلت ملف العميل وبيانات آخر دخول إلى التخزين الآمن مع ترحيل البيانات القديمة. يلزم اختبار الترقية على جهاز يحوي جلسة سابقة. |
| م2 | — | [02_flutter_app/android/app/src/main/AndroidManifest.xml:92](../../02_flutter_app/android/app/src/main/AndroidManifest.xml#L92) | لم يظهر مفتاح خادم خاص في ملفات التطبيق المفحوصة. نتيجة البحث بالأنماط لا تشمل أسراراً بلا صيغة معروفة. |
| م3 | Medium | [02_flutter_app/lib/helper/notification_helper.dart:39](../../02_flutter_app/lib/helper/notification_helper.dart#L39) | أزيل تسجيل محتوى الإشعارات ورسائل WebView وعناوينها. يبقى اختبار Logcat على إصدار موقّع. |
| م4 | High | [02_flutter_app/android/app/src/main/kotlin/amialpay/com/MainActivity.kt:17](../../02_flutter_app/android/app/src/main/kotlin/amialpay/com/MainActivity.kt#L17) | فُرض منع الالتقاط على نافذة التطبيق كاملة، وعُطل تصوير التطبيقات الحديثة على Android 13 فأعلى. يلزم اختبار جهاز فعلي. |
| م5 | Medium | [02_flutter_app/android/app/src/main/AndroidManifest.xml:97](../../02_flutter_app/android/app/src/main/AndroidManifest.xml#L97) | الاتصال الصريح ممنوع. أزيل تنفيذ تثبيت شهادة غير فعال. التثبيت الفعلي ينتظر بصمتي المفتاح الحالي والاحتياطي وخطة تدوير. |
| م6 | Medium | [02_flutter_app/lib/data/api/api_client.dart:248](../../02_flutter_app/lib/data/api/api_client.dart#L248) | حُمي معرّف إعادة المحاولة ببصمة HMAC بمفتاح عشوائي في الذاكرة عوض تخزين جسم الدفع. عُطلت اقتراحات الحقول السرية ومُسحت متحكمات PIN المعنية. إدارة ذاكرة Dart لا تضمن محواً مادياً. |
| م7 | Medium | [.github/workflows/ci.yml:575](../../.github/workflows/ci.yml#L575) | فُعل تعتيم APK وAAB وتقسيم الرموز. تصغير الكود والموارد موجود في إعداد release. يلزم إثبات بناء النسخة النهائية. |
| م8 | Medium | [02_flutter_app/pubspec.yaml:9](../../02_flutter_app/pubspec.yaml#L9) | حُذفت حزمة flutter_fgbg غير المستخدمة وقُلصت أذونات الموقع والوسائط والرسائل والبلوتوث. يلزم فحص البيان المدمج للنسخة المرفوعة. |
| 1 | High | [01_backend/app/Services/LedgerService.php:122](../../01_backend/app/Services/LedgerService.php#L122) | يوجد قفل حسابات داخل معاملة في دفتر الأستاذ. رُبطت نتيجة منع التكرار بالكتابة في المسارات المالية المحددة. يلزم إثبات التزامن لكل مسار نشط على MySQL. |
| 2 | High | [01_backend/app/Http/Middleware/EnforceIdempotency.php:68](../../01_backend/app/Http/Middleware/EnforceIdempotency.php#L68) | فُرض المفتاح على التحويل وطلب السحب وإيداع الوكيل. المسارات الأخرى التي تولّد مفتاح توافق ما زالت تحتاج مراجعة عميل بعميل. |
| 3 | High | [01_backend/app/Http/Requests/CustomerWithdrawalRequest.php:19](../../01_backend/app/Http/Requests/CustomerWithdrawalRequest.php#L19) | قُيّد السحب بعدد صحيح حتى 16 خانة و4 كسور وبحد أدنى 0.01 وفق DECIMAL(20,4). رُفض الصفر والسالب أيضاً في عمليات الحجز. ما زال MoneyService يقبل float في بعض واجهاته. |
| 4 | — | [01_backend/app/Services/LedgerService.php:665](../../01_backend/app/Services/LedgerService.php#L665) | وجد تحقق التوازن ومسار القيود العكسية. الحظر من نموذج Eloquent وحده لا يثبت منع الكتابة المباشرة بصلاحيات قاعدة الإنتاج. |
| 5 | High | [01_backend/app/Http/Middleware/VerifyMuwathaqSignature.php:80](../../01_backend/app/Http/Middleware/VerifyMuwathaqSignature.php#L80) | أصبح استخدام توقيع موثّق القديم للكتابة أحادياً بذريّة المخزن. v2 يوقع الطريقة والهدف والوقت والـnonce والجسم. يلزم مخزن مشترك بين النسخ والتحقق من كل مسار QR مالي. |
| 6 | — | [01_backend/app/Services/CustomerWithdrawService.php:112](../../01_backend/app/Services/CustomerWithdrawService.php#L112) | يحسب الخادم المبلغ المحجوز من المبلغ والرسم. لم يثبت الفحص تغطية كل منتج أو كل خصم. |
| 7 | Medium | [01_backend/config/sanctum.php:47](../../01_backend/config/sanctum.php#L47) | حُددت مهلة Sanctum بيوم. Passport الشخصي مضبوط على 30 يوماً. يوجد تحقق PIN في مسار السحب للحساب المزوّد برمز. يلزم فحص الحسابات القديمة بلا PIN. |
| 8 | — | [01_backend/app/Services/Otp/PhoneVerificationCode.php:63](../../01_backend/app/Services/Otp/PhoneVerificationCode.php#L63) | OTP الجديد مجزّأ. ما زالت الخدمة تقرأ السجلات النصية القديمة للتوافق. يلزم قياس وجودها في الإنتاج دون استخراج القيم. |
| 9 | High | [01_backend/tests/Feature/MeAndWithdrawApiTest.php:119](../../01_backend/tests/Feature/MeAndWithdrawApiTest.php#L119) | أُضيف اختبار منع إلغاء سحب عميل آخر. فحص الملكية قائم في خدمة السحب. لا يعمم هذا الاختبار على بقية المعرفات. |
| 10 | — | [01_backend/app/Http/Middleware/AgentPortalMiddleware.php:29](../../01_backend/app/Http/Middleware/AgentPortalMiddleware.php#L29) | توجد طبقات مخصصة للوكيل والإدارة. يلزم تحقق تكاملي من مصفوفة الأدوار والتجميد على المسارات المنشورة. |
| 11 | — | [01_backend/app/Http/Middleware/PerUserRateLimit.php:36](../../01_backend/app/Http/Middleware/PerUserRateLimit.php#L36) | يوجد تحديد للطلبات حسب المستخدم. خُفض حد تحديات OTP المركزية إلى ثلاث محاولات. تغطية فحص QR وتعدد النسخ لم تُحسم. |
| 12 | — | [01_backend/app/Models/User.php:100](../../01_backend/app/Models/User.php#L100) | قائمة مسموحة لنموذج المستخدم. يلزم تتبع كل نموذج قابل للكتابة من الطلب إلى قاعدة البيانات. |
| 13 | — | [01_backend/app/Services/CustomerWithdrawService.php:172](../../01_backend/app/Services/CustomerWithdrawService.php#L172) | استعلامات السحب المفحوصة تستخدم ORM. لا توجد نتيجة شاملة لكل استخدامات SQL الخام في المشروع. |
| 14 | High | [01_backend/app/Services/Otp/PasswordResetGuard.php:39](../../01_backend/app/Services/Otp/PasswordResetGuard.php#L39) | وُحّد عداد الاستعادة والتحقق تحت القفل، وخُفضت مدة الاستعادة إلى خمس دقائق وعدد المحاولات إلى ثلاث. مسارات مرآة الهاتف القديمة تحتاج إغلاقاً مستقلاً. |
| 15 | Medium | [01_backend/app/Http/Requests/CustomerWithdrawalRequest.php:16](../../01_backend/app/Http/Requests/CustomerWithdrawalRequest.php#L16) | أصبح طلب السحب يستخدم FormRequest مع استجابة 422 المتوافقة مع العميل. لم تُنقل جميع المتحكمات إلى FormRequest. |
| 16 | — | [01_backend/config/session.php:221](../../01_backend/config/session.php#L221) | حماية CSRF مستخدمة في نموذج الحذف، وأضيف nonce للسكربت في التخطيط العام. يلزم فحص عينات من الكوكيز المنتجة ومراجعة مخرجات Blade الخام ببقية اللوحات. |
| 17 | Medium | [01_backend/config/cors.php:24](../../01_backend/config/cors.php#L24) | رُفض أصل النجمة عند قراءة إعداد الأصول. تطابق قائمة النطاقات الفعلية مسؤولية إعداد الإنتاج. |
| 18 | — | [01_backend/app/Http/Middleware/SecurityHeaders.php:14](../../01_backend/app/Http/Middleware/SecurityHeaders.php#L14) | توجد ترويسات الإطار والنوع وCSP وHSTS. يلزم التحقق من وصولها للعميل بعد الوكيل العكسي. |
| 19 | High | [01_backend/app/Services/EncryptedFileStorage.php:56](../../01_backend/app/Services/EncryptedFileStorage.php#L56) | حُوّل تخزين المستندات الجديدة إلى AES-GCM مع ربط الملف بمساره ورفض المحتوى المعدل. أضيف اختبار التغيير واختبار قراءة الملفات القديمة. يتطلب المخزون القديم CTR ترحيلاً موثوقاً ومراجعة صلاحيات التنزيل. |
| 20 | Medium | [01_backend/app/Http/Controllers/Api/V1/Amial/CustomerWithdrawController.php:85](../../01_backend/app/Http/Controllers/Api/V1/Amial/CustomerWithdrawController.php#L85) | حُجبت تفاصيل استثناء قاعدة البيانات في استجابات السحب. يتضمن مدخل الإنتاج ضابطاً لوضع التصحيح. لم تُفحص بيئة الخادم الحية. |
| 21 | Medium | [01_backend/app/Services/AuditService.php:68](../../01_backend/app/Services/AuditService.php#L68) | أضيف رمز صرف العملية إلى حقول التنقيح. توجد سلسلة تجزئة للتدقيق. منع التعديل بصلاحيات قاعدة الإنتاج أو الحفظ المنفصل غير مُثبت. |
| 22 | — | [01_backend/docker/nginx.prod.conf:60](../../01_backend/docker/nginx.prod.conf#L60) | تحجب إعدادات Nginx ملفات البيئة والمستودع ونسخ SQL والسجلات. فحص تاريخ Git موضح أدناه. |
| 23 | — | [01_backend/docker-compose.prod.yml:27](../../01_backend/docker-compose.prod.yml#L27) | ملف الإنتاج لا ينشر منفذ MySQL للمضيف. سياسة دوال PHP الفعلية وتطابق حاوية التشغيل مع المستودع لم يُثبتا. |
| 24 | High | [01_backend/composer.lock:7072](../../01_backend/composer.lock#L7072) | أبلغ Composer عن 63 تنبيهاً في 11 حزمة في التشغيل الأخير قبل التحديث. حُدثت 13 حزمة، ثم أفاد تدقيق المرشح بصفر تنبيهات معروفة في تبعيات الإنتاج. فحص القفل مستقل في CI. |
| 25 | — | [01_backend/tests/Feature/MeAndWithdrawApiTest.php:129](../../01_backend/tests/Feature/MeAndWithdrawApiTest.php#L129) | أُضيف اختبار إعادة الطلب وعدم كفاية الرصيد واختبار ملكية الإلغاء. الاختبار المتتابع لا يثبت وحده سلامة طلبين متزامنين. |
| 26 | — | [docs/GOOGLE-PLAY-ar.md:1](../../docs/GOOGLE-PLAY-ar.md#L1) | يغطي هذا التقرير البنود المطلوبة مع مواضعها وحدود الإثبات. يشمل دليل المتجر ظروف النشر وحذف الحساب. |

## حدود إصدار القرار

فُحص تاريخ Git المتاح وقت المسح، وشمل 3462 التزاماً و11969 كائناً بحجم لا يتجاوز 3 ميغابايت باستخدام أنماط للمفاتيح الخاصة ورموز GitHub وStripe ومفاتيح AWS. لم تظهر مطابقة بهذه الأنماط. لا يشمل ذلك أسراراً عشوائية غير معروفة الصيغة أو محتوى لقطات الشاشة خارج المستودع.

مسار حذف الحساب يستقبل طلباً داخل التطبيق ومن الويب ويفتح تذكرة. يبقى إثبات الحذف الفعلي بعد التحقق من الهوية وتسوية الرصيد وتحديد السجلات اللازمة لدى أميال وموثّق. يلزم تحديد الجهة الناشرة الفعلية وسياسة الاحتفاظ ووسيلة اتصال مجرّبة واستكمال إقرارات المتجر، والتحقق من صلاحية تقديم الخدمة في السوق المستهدف.

نتائج التشغيل مرتبطة بالالتزام الذي اختُبر. نجاح الاختبارات لا يثبت أن الخادم منشور أو أن Google Play قبل التطبيق. [فحوص طلب الدمج](https://github.com/Rashed9999/Anjaz/pull/89/checks).
