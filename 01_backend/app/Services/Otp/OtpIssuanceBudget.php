<?php

namespace App\Services\Otp;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shared SMS/email challenge budget; caller must insert the challenge in the
 * same transaction. Stable account and identifier locks serialize first sends
 * and prevent parallel requests or channel changes from bypassing the budget.
 * Failed, pending, consumed and superseded challenges all count.
 */
final class OtpIssuanceBudget
{
    public const TTL_SECONDS = 300;
    public const RESEND_SECONDS = 60;
    public const MAX_ATTEMPTS = 3;
    public const BURST_LIMIT = 3;
    public const BURST_MINUTES = 15;
    public const BLOCK_MINUTES = 30;
    public const DAILY_LIMIT = 10;

    /**
     * يتحقّق من الميزانية **ويعيد دالّة تحرير القفل**. على المستدعي أن
     * يناديها بعد انتهاء معاملته (commit أو rollback) — فالتحرير قبل
     * الالتزام يفتح نافذةً يتجاوز فيها طلبٌ آخر الحدّ، وتركُه بعد rollback
     * يحبس المُعرِّف على اتصالٍ حيّ إلى الأبد.
     *
     * @return callable():void
     */
    public function check(string $identifier, string $purpose, ?int $userId): callable
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('OTP_BUDGET_REQUIRES_TRANSACTION');
        }
        $now = now();
        $keys = [hash('sha256', 'otp-budget:identifier:'.$identifier)];
        if ($userId !== null) {
            $keys[] = hash('sha256', 'otp-budget:user:'.$userId);
        }
        sort($keys, SORT_STRING);

        // ══════════════════════════════════════════════════════════════
        // **قفلٌ استشاريٌّ مرتَّب بدل قفل الصفوف — لأن الصفوف تُجمِد.**
        //
        // القياسُ المتزامن (١٢ عمليّة) كشف `1213 Deadlock` على
        // `otp_issuance_locks`: `insertOrIgnore` ثم `FOR UPDATE` على صفٍّ
        // غير موجود يضع أقفالَ فجواتٍ متعارضة، فتُقتل العمليّات ويقلّ عدد
        // الرموز المسموح بها عن الحدّ نفسه.
        //
        // `GET_LOCK` قفلُ جلسةٍ لا صفّ: يُؤخذ بترتيبٍ ثابت (فلا دورة
        // انتظار ⇒ لا جمود)، ويُحرَّر صراحةً أو بموت الاتصال.
        // ══════════════════════════════════════════════════════════════
        $driver = DB::connection()->getDriverName();
        $advisory = in_array($driver, ['mysql', 'mariadb'], true);
        $held = [];

        $release = function () use (&$held): void {
            // Release in reverse order, attempting every acquired lock even
            // if the connection fails while releasing one of them.
            $firstError = null;
            foreach (array_reverse($held) as $name) {
                try {
                    DB::select('SELECT RELEASE_LOCK(?)', [$name]);
                } catch (\Throwable $e) {
                    $firstError ??= $e;
                }
            }
            $held = [];
            if ($firstError !== null) {
                throw $firstError;
            }
        };

        try {
            if ($advisory) {
                foreach ($keys as $key) {
                    $name = 'otp_budget_' . substr($key, 0, 48);
                    $got = (int) (DB::selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$name])->acquired ?? 0);
                    if ($got !== 1) {
                        throw new RuntimeException('OTP_BUDGET_BUSY');
                    }
                    $held[] = $name;
                }
            } else {
                foreach ($keys as $key) {
                    DB::table('otp_issuance_locks')->insertOrIgnore([
                        'key' => $key, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    DB::table('otp_issuance_locks')->where('key', $key)->lockForUpdate()->first();
                }
            }

            $this->assertWithinBudget($identifier, $purpose, $userId, $now);
        } catch (\Throwable $e) {
            // In particular, failure to acquire the second lock must not
            // strand the first on a long-lived database connection.
            $release();
            throw $e;
        }

        // يُحرَّر بعد انتهاء معاملة المستدعي — لا قبله (نافذة تجاوز) ولا
        // أبداً (حبسٌ دائم على اتصالٍ معادٍ).
        return $release;
    }

    private function assertWithinBudget(string $identifier, string $purpose, ?int $userId, $now): void
    {
        $recent = DB::table('otp_challenges')
            ->where(function ($q) use ($identifier, $userId): void {
                    $q->where('identifier', $identifier);
                    if ($userId !== null) {
                        $q->orWhere('user_id', $userId);
                    }
                })
                ->where('created_at', '>', $now->copy()->subDay())
                ->orderByDesc('created_at')->orderByDesc('id')
                ->get(['created_at', 'purpose', 'resend_available_at']);

        $latest = $recent->firstWhere('purpose', $purpose);
        if ($latest) {
            $available = Carbon::parse($latest->created_at)->addSeconds(self::RESEND_SECONDS);
            if ($latest->resend_available_at && Carbon::parse($latest->resend_available_at)->gt($available)) {
                $available = Carbon::parse($latest->resend_available_at);
            }
            if ($available->gt($now)) {
                throw new RuntimeException('RESEND_TOO_SOON:'.max(1, (int) ceil($now->diffInSeconds($available))));
            }
        }
        if ($recent->count() >= self::DAILY_LIMIT) {
            $available = Carbon::parse($recent[self::DAILY_LIMIT - 1]->created_at)->addDay();
            throw new RuntimeException('OTP_DAILY_LIMIT_EXCEEDED:'.max(1, (int) ceil($now->diffInSeconds($available))));
        }
        if ($recent->count() >= self::BURST_LIMIT) {
            $newest = Carbon::parse($recent[0]->created_at);
            $oldest = Carbon::parse($recent[self::BURST_LIMIT - 1]->created_at);
            $available = $newest->copy()->addMinutes(self::BLOCK_MINUTES);
            if ($oldest->gte($newest->copy()->subMinutes(self::BURST_MINUTES)) && $available->gt($now)) {
                throw new RuntimeException('OTP_TEMPORARY_BLOCK:'.max(1, (int) ceil($now->diffInSeconds($available))));
            }
        }
    }
}
