<?php

/**
 * AMIAL-MSG-OUTBOX-004 — تسميةُ طوابير الرسائل.
 *
 * الطابورُ ليس مجرّد اسمٍ في الكود: العامل يشترك فيه بالاسم نفسه. توحيدُه
 * هنا يمنع أن يرسل المنتج إلى `p0` بينما يستمع العامل إلى `priority_0`.
 */
return [
    'queues' => [
        0 => 'p0', // رموز تحقق وتنبيهات أمنية
        1 => 'p1', // إشعارات مالية
        2 => 'p2', // إشعارات تشغيلية
        3 => 'p3', // إشعارات عامة
    ],

    'private_sms' => [
        'journal_enabled' => (bool) env('AMIAL_SMS_JOURNAL_ENABLED', false),
        'monitor_enabled' => (bool) env('AMIAL_SMS_MONITOR_ENABLED', false),
        'heartbeat_max_age_seconds' => 300,
    ],

    'outbox' => [
        'max_attempts' => 5,
        'max_backoff_minutes' => 60,
    ],
];
