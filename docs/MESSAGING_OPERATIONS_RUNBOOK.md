# دليل تشغيل الرسائل (MESSAGING_OPERATIONS_RUNBOOK)

## الفحص اليومي

```bash
php artisan amial:messaging:health --json
```
يُراقَب: `providers.*.enabled` · `outbox.pending` · `outbox.dead` ·
`outbox.oldest_pending_at` · `otp.last_hour` · `queue_backlog`.

## تشغيل الـOutbox

```bash
php artisan amial:outbox:drain --limit=100
```
- يطبع `sent` و`failed` وتوزيع الطوابير.
- الرسالة التي تفشل تُعاد بتباعد أسّي (1، 2، 4، 8… دقيقة) ثم `dead` بعد ٥.
- الرسالة العالقة `dispatched` تُعاد عبر `reclaimStale()` بعد ١٠ دقائق.

## أعطال شائعة

| العرض | الفحص | الإجراء |
| --- | --- | --- |
| OTP لا يصل | `providers.sms.enabled` + `smsgate /devices` lastSeen | إعادة توصيل الهاتف؛ لا تفعيل قناة أضعف أمنيًا |
| طابور متزايد | `outbox.pending` + عمر أقدم رسالة | تشغيل عامل إضافي؛ التحقق من المزوّد |
| رسائل `dead` | `last_error` | إصلاح السبب ثم إعادة الجدولة يدويًا بعد المراجعة |
| كسر سلسلة التدقيق | `php artisan amial:audit-verify` | SEV-1: إيقاف العمليات الحرجة والتحقيق |

## قواعد

- لا تُحذف صفوف Outbox يدويًا قبل المراجعة.
- لا تُعاد رسالة `sent`.
- لا يُفعَّل مزوّد جديد في الإنتاج قبل اختبار حقيقي مرخّص.
- لا تُدرَج أسرار في السجلات: الحالة والأسماء فقط.
