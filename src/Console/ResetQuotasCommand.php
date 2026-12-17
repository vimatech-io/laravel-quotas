<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Console;

use Illuminate\Console\Command;
use VimaTech\LaravelQuotas\Exceptions\UsageResetFailedException;
use VimaTech\LaravelQuotas\Quota\UsageResetter;

final class ResetQuotasCommand extends Command
{
    protected $signature = 'quotas:reset {--chunk=500 : How many usage rows to load at a time}';

    protected $description = 'Reset usage counters whose billing period has rolled over';

    public function handle(UsageResetter $resetter): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        try {
            $reset = $resetter->sweep($chunk);
        } catch (UsageResetFailedException $e) {
            report($e);

            foreach ($e->failures as $usageId => $failure) {
                $this->error("Usage counter #{$usageId}: {$failure->getMessage()}");
            }

            $unlisted = $e->failed - count($e->failures);

            if ($unlisted > 0) {
                $this->error("... and {$unlisted} more.");
            }

            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($reset === 0
            ? 'No usage counters needed resetting.'
            : "Reset {$reset} usage counter(s).");

        return self::SUCCESS;
    }
}
