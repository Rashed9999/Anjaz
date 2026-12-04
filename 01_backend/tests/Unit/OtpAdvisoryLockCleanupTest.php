<?php

namespace Tests\Unit;

use App\Services\Otp\OtpIssuanceBudget;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class OtpAdvisoryLockCleanupTest extends TestCase
{
    public function test_partial_acquisition_is_released_after_timeout(): void
    {
        $this->assertPartialAcquisitionReleased(false);
    }

    public function test_partial_acquisition_is_released_after_driver_exception(): void
    {
        $this->assertPartialAcquisitionReleased(true);
    }

    private function assertPartialAcquisitionReleased(bool $driverThrows): void
    {
        $identifier = '+967700000000';
        $userId = 42;
        $keys = [
            hash('sha256', 'otp-budget:identifier:'.$identifier),
            hash('sha256', 'otp-budget:user:'.$userId),
        ];
        sort($keys, SORT_STRING);
        [$first, $second] = array_map(fn ($key) => 'otp_budget_'.substr($key, 0, 48), $keys);

        $connection = Mockery::mock(\Illuminate\Database\Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        DB::shouldReceive('transactionLevel')->once()->andReturn(1);
        DB::shouldReceive('connection')->once()->andReturn($connection);
        DB::shouldReceive('selectOne')->once()->with('SELECT GET_LOCK(?, 10) AS acquired', [$first])
            ->andReturn((object) ['acquired' => 1]);
        $secondCall = DB::shouldReceive('selectOne')->once()
            ->with('SELECT GET_LOCK(?, 10) AS acquired', [$second]);
        if ($driverThrows) {
            $secondCall->andThrow(new RuntimeException('driver failure'));
        } else {
            $secondCall->andReturn((object) ['acquired' => 0]);
        }
        DB::shouldReceive('select')->once()->with('SELECT RELEASE_LOCK(?)', [$first])
            ->andReturn([(object) ['released' => 1]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($driverThrows ? 'driver failure' : 'OTP_BUDGET_BUSY');
        (new OtpIssuanceBudget())->check($identifier, 'opening_phone', $userId);
    }
}
