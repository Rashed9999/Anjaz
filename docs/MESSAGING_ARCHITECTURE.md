# معمارية الرسائل (MESSAGING_ARCHITECTURE)

## المسار

```
الخدمة → MessageOutbox::enqueue (داخل المعاملة)
       → messaging_outbox (priority 0..3)
       → OutboxDispatcher::claim (قفل معاملة)
       → OutboxTransport (ProviderRegistry)
       → المزوّد → markSent / markFailed (تباعد أسّي → dead بعد 5)
```

## المكوّنات الحالية

| المكوّن | الملف |
| --- | --- |
| سجلّ المزوّدين | `Services/Messaging/ProviderRegistry.php` (يُكتشف بالمسح: Sms/Whatsapp/Email) |
| الـOutbox | `Services/Messaging/Outbox/MessageOutbox.php` |
| الساحب | `OutboxDispatcher` (أولوية + `reclaimStale`) |
| المستهلك | `OutboxConsumer` + `amial:outbox:drain` |
| الناقل | `RegistryOutboxTransport` (يرفض القنوات غير الموحّدة صراحةً) |
| البريد | `Providers/Email/ResendEmailProvider` |
| المراقبة | `MessagingHealthService` + `admin.messaging.health` |

## الأولويات

`p0` رموز وتنبيهات أمنية · `p1` مالية · `p2` تشغيلية · `p3` عامة —
الأسماء في `config/messaging.php`، والعامل يشترك بالاسم نفسه.

## ضمانات

- **لا رسالة قبل الالتزام:** `enqueue` يرفض خارج المعاملة، والاختبار يثبت أن
  عملية تراجعت لا تترك رسالة.
- **لا تكرار:** `claim` داخل معاملة، والرسالة المسحوبة لا تعود لعامل آخر.
- **لا فقدان:** `reclaimStale` تعيد العالق بعد موت العامل.
- **لا نجاح كاذب:** `send()` يعيد `true` فقط بدليل من المزوّد.

## ما لم يُنفَّذ بعد

قنوات Push وIn-App داخل العقد، وقوالب الرسائل، والتشفير داخل الطابور
(الرموز تُجزّأ قبل التخزين أصلًا، لكن رسالة نصية تحمل سرًّا تحتاج تشفيرًا).
