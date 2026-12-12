<?php

use App\Http\Controllers\Admin\ReportingCenterController;
use App\Http\Controllers\Admin\ReportOperationsController;
use Illuminate\Support\Facades\Route;

/** AMIAL-REPORTING-CENTER — كل قراءة محمية بصلاحية تقارير مستقلة. */
Route::middleware(['web', 'admin', 'amial.force-pin-change'])
    ->prefix('admin/amial/reporting-center')
    ->name('admin.amial.reporting-center.')
    ->group(function (): void {
        Route::get('/', [ReportingCenterController::class, 'index'])
            ->middleware('platform:platform.reports.view')->name('index');

        Route::middleware('platform:platform.reports.view')->group(function (): void {
            Route::post('/reviews', [ReportOperationsController::class, 'review'])
                ->middleware(['platform:platform.settings.update', 'throttle:30,1'])->name('reviews');
            Route::post('/match-now', [ReportOperationsController::class, 'matchNow'])
                ->middleware(['platform:platform.ops.retry', 'platform:platform.audit.view', 'throttle:2,1'])->name('match-now');
            Route::post('/digest', [ReportOperationsController::class, 'digest'])
                ->middleware(['platform:platform.reports.export', 'throttle:12,1'])->name('digest');
            Route::post('/liquidity-watch', [ReportOperationsController::class, 'watch'])
                ->middleware(['platform:platform.settings.update', 'throttle:10,1'])->name('watch');
            foreach (['csv', 'pdf', 'xlsx'] as $format) {
                Route::get('/digest.'.$format, [ReportOperationsController::class, 'download'])
                    ->middleware(['platform:platform.reports.export', 'throttle:10,1'])->name('digest.'.$format);
            }
        });

        foreach ([
            'trial-balance' => 'trialBalance',
            'income-statement' => 'incomeStatement',
            'balance-sheet' => 'balanceSheet',
            'cash-flow' => 'cashFlow',
            'liquidity' => 'liquidity',
            'safeguarded-funds' => 'safeguardedFunds',
            'transaction-volume' => 'transactionVolume',
            'transaction-exceptions' => 'transactionExceptions',
            'general-ledger' => 'generalLedger',
            'fees-commissions' => 'feesCommissions',
            'reconciliation' => 'reconciliation',
            'merchant-portfolio' => 'merchantPortfolio',
            'inventory-control' => 'inventoryControl',
            'credit-control' => 'creditControl',
            'vertical-performance' => 'verticalPerformance',
            'kyc-pipeline' => 'kycPipeline',
            'agent-liquidity' => 'agentLiquidity',
            'audit-sensitive-actions' => 'auditSensitiveActions',
            'rbac-changes' => 'rbacChanges',
            'subscriptions' => 'subscriptions',
            'customer-activity' => 'customerActivity',
            'support-operations' => 'supportOperations',
            'system-health-history' => 'healthHistory',
            'queue-operations' => 'queueOperations',
            'email-otp' => 'emailOtp',
            'auth-security' => 'authSecurity',
            'aml-regulatory' => 'amlRegulatory',
        ] as $uri => $method) {
            Route::get('/' . $uri, [ReportingCenterController::class, $method])
                ->middleware('platform:platform.reports.view')->name($uri);
        }
    });
