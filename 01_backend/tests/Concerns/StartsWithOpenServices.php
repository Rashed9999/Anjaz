<?php

namespace Tests\Concerns;

use Database\Seeders\FeatureFlagsSeeder;
use Illuminate\Support\Facades\DB;

trait StartsWithOpenServices
{
    // DatabaseTruncation in earlier suites removes migration-inserted policies.
    protected function openServicesForTest(string ...$keys): void
    {
        $this->seed(FeatureFlagsSeeder::class);
        DB::table('feature_flags')->whereIn('key', $keys)->update(['enabled' => true]);
        foreach ($keys as $key) {
            DB::table('control_center_policies')->updateOrInsert(
                ['feature_key' => $key],
                ['mode' => 'RUNNING', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
