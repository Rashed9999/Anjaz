<?php

namespace App\Services\Messaging\Outbox;

/** ناقلُ الإرسال الفعلي: يُستبدل في الاختبارات بناقلٍ مزيّف. */
interface OutboxTransport
{
    /** @return bool نجاحٌ بدليل من المزوّد، لا مجرّد قبولٍ في الطابور. */
    public function send(object $row): bool;

    /** اسم الطابور بحسب الأولوية (P0–P3). */
    public function queueFor(int $priority): string;
}
