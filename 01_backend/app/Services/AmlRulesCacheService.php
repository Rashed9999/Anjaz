<?php

namespace App\Services;

/**
 * AMIAL-SCALE-001 (v1.5) / V2
 *
 * AmlRulesCacheService — caching للـ rules النشطة مع إبطال فوري يعمل على
 * جميع محركات الكاش (Redis / Database / File / Array) عبر عداد جيل (generation)
 * بدلاً من الاعتماد الحصري على Redis KEYS.
 */
class AmlRulesCacheService
{
    private const VERSION_KEY = 'aml.rules.version';

    public function __construct(
        private readonly CacheService $cache,
    ) {}

    private function generation(): int
    {
        return max(1, (int) $this->cache->get(self::VERSION_KEY, 1));
    }

    /**
     * Get all active rules (cached).
     */
    private function getActiveRules()
    {
        $gen = $this->generation();

        return $this->cache->remember("aml.rules.v{$gen}.active", CacheService::TTL_HOT, function () {
            return \App\Models\Aml\AmlRule::active()
                ->orderBy('priority')
                ->get();
        });
    }

    /**
     * Get rules applicable to transaction type.
     */
    public function getRulesForType(string $transactionType)
    {
        $gen = $this->generation();
        $cacheKey = "aml.rules.v{$gen}.active.{$transactionType}";

        return $this->cache->remember($cacheKey, CacheService::TTL_HOT, function () use ($transactionType) {
            return $this->getActiveRules()->filter(
                fn ($rule) => $rule->appliesToType($transactionType),
            );
        });
    }

    /**
     * Invalidate cache across all cache drivers immediately.
     */
    public function invalidate(): void
    {
        $next = $this->generation() + 1;
        $this->cache->put(self::VERSION_KEY, $next, CacheService::TTL_DAILY);
        $this->cache->forget('aml.rules.active');
    }
}
