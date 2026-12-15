<?php

namespace App\Console\Commands;

use App\Services\LegalTermsService;
use Illuminate\Console\Command;

class AmialPublishRecoveryPolicy extends Command
{
    protected $signature = 'amial:publish-recovery-policy';
    protected $description = 'Publish the bundled recovery policy once using existing legal terms versioning';

    public function handle(LegalTermsService $service): int
    {
        $versions = $service->publishRecoveryRelease();
        $this->info($versions ? 'Published: '.implode(', ', $versions) : 'Recovery policy already published');
        return self::SUCCESS;
    }
}
