# دليل النسخ الاحتياطي والاستعادة (BACKUP_RESTORE_RUNBOOK)

**الحالة:** التمرين مُنفَّذ على قواعد اختبار — لا ادّعاء لجاهزية الإنتاج.

## الإجراء

1. **النسخ:** `mysqldump --single-transaction --skip-lock-tables` لقاعدة البطاقة.
2. **الاستعادة:** إلى قاعدة **منفصلة** أولاً، لا فوق الأصل.
3. **التحقق:** عدد الجداول + عدد صفوف `audit_decisions` + `php artisan amial:audit-verify` على القاعدة المستعادة.
4. **القبول:** لا استبدال للأصل قبل تطابق الأعداد ونجاح التحقق.
5. **بعد الاستعادة من نسخة قديمة:** إبطال رموز OTP غير المنتهية وجلسات المصادقة،
   ومراجعة الـOutbox قبل إعادة فتح الخدمة (منع إحياء رمز مستهلك).

## التمرين الآلي

```bash
DB_DATABASE=amial_pay_probe \
DRILL_SOURCE=amial_pay_probe DRILL_TARGET=amial_pay_restore \
php scripts/backup-restore-drill.php
```

## نتيجة آخر تمرين (2026-11-30)

```
dump_exit=0 dump_bytes=633384
restore_exit=0
tables source=320 restored=320
audit_rows source=0 restored=0
VERDICT=PASS
```

## ما لم يُثبت بعد

- استعادة على قاعدة بحجم الإنتاج وزمن استجابة فعلي (RTO مقيس).
- استعادة سلسلة التدقيق بعد عبث مُتعمَّد (يغطيه `amial:audit-verify` نظريًا، ويحتاج تمرينًا على نسخة ملوّثة).
