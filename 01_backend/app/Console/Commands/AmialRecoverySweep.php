<?php

namespace App\Console\Commands;

use App\Services\WrongTransferRecoveryService;
use Illuminate\Console\Command;

/** Release expired holds without debiting later wallet deposits. */
class AmialRecoverySweep extends Command
{
    protected $signature = 'amial:recovery-sweep';

    protected $description = 'AMIAL: يُفرج عن حجوز الدعاوى المنتهية؛ التحصيل التلقائي محظور';

    public function handle(WrongTransferRecoveryService $service): int
    {
        $expired = $service->expireStale();
        $collected = $service->collectReceivables();

        // **يُطبَع دائماً وإن كان صفراً.** صمتٌ عند الصفر لا يفرّق بين
        // «لا شيءَ مستحقّ» و«الأمرُ لم يجرِ أصلاً». (القاعدة السابعة.)
        $this->info("أُفرج عن {$expired} حجزاً منتهياً · التحصيل التلقائي محظور · المحصل {$collected}.");

        return self::SUCCESS;
    }
}
