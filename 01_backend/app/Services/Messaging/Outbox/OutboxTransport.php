<?php

namespace App\Services\Messaging\Outbox;

/** ناقلُ الإرسال الفعلي: يُستبدل في الاختبارات بناقلٍ مزيّف. */
interface OutboxTransport
{
    /** @return bool true: provider acknowledged; false: definitely not attempted; throw on ambiguous outcome. */
    public function send(object $row): bool;

    /** اسم الطابور بحسب الأولوية (P0–P3). */
    public function queueFor(int $priority): string;
}
