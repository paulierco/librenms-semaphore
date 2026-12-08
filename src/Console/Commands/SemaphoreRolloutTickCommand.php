<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Console\Commands;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\RolloutService;

/**
 * Persistent background deployment controller command (Section 4.10).
 * Scheduled every minute via Laravel's scheduler (`schedule:run`) so rolling
 * deployments advance, soak, validate, and reconcile automatically even when
 * no engineer browser session is open or after a web server restart.
 */
final class SemaphoreRolloutTickCommand extends Command
{
    protected $signature = 'semaphore:rollout-tick {--dry-run : List active rollouts without advancing them}';

    protected $description = 'Advance active LibreNMS Semaphore rolling deployments and reconcile interrupted waves';

    public function handle(RolloutService $rollouts): int
    {
        if (! SemaphoreServiceProvider::isEnabled() || ! SemaphoreServiceProvider::isConfigured()) {
            return self::SUCCESS;
        }
        if ((bool) config('semaphore.read_only_mode', false)) {
            $this->info('Semaphore plugin is in read-only mode; skipping rollout tick.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry-run mode enabled; no rollout state changes executed.');

            return self::SUCCESS;
        }

        $res = $rollouts->reconcileActiveRollouts('scheduler');
        $this->info(sprintf(
            'Semaphore rollout tick: checked=%d advanced=%d reconciled=%d errors=%d',
            $res['checked'],
            $res['advanced'],
            $res['reconciled'],
            count($res['errors'])
        ));
        foreach ($res['errors'] as $err) {
            $this->warn($err);
        }

        return self::SUCCESS;
    }
}
