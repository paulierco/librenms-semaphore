<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\NotificationService;
use LibreNMS\Plugins\Semaphore\Services\PostRunValidationService;
use LibreNMS\Plugins\Semaphore\Services\RolloutService;

/**
 * Persistent background deployment & post-run validation controller command (Section 4.10).
 * Scheduled every minute via Laravel's scheduler (`schedule:run`) so rolling
 * deployments advance, soak, validate, and reconcile automatically and completed
 * non-dry-run jobs receive fresh-poll Change impact validation even when no
 * engineer browser session is open.
 */
final class SemaphoreRolloutTickCommand extends Command
{
    protected $signature = 'semaphore:rollout-tick {--dry-run : Report status without modifying rollouts or validations}';

    protected $description = 'Advance active LibreNMS Semaphore rolling deployments and process automatic post-run validations';

    public function handle(RolloutService $rollouts, ?PostRunValidationService $postValidation = null): int
    {
        if (! SemaphoreServiceProvider::isEnabled() || ! SemaphoreServiceProvider::isConfigured()) {
            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry-run mode enabled; no rollout or validation state changes executed.');

            return self::SUCCESS;
        }

        $readOnly = (bool) config('semaphore.read_only_mode', false);
        try {
            Cache::put('semaphore.last_rollout_tick_at', gmdate('c'), 86400);
        } catch (\Throwable) {
        }

        if ((bool) config('semaphore.background_rollouts', true)) {
            if ($readOnly) {
                $this->info('Semaphore plugin is in read-only mode; skipping rollout progression.');
            } else {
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
            }
        }

        if ((bool) config('semaphore.auto_validation', true)) {
            $valSvc = $postValidation ?? app(PostRunValidationService::class);
            $valRes = $valSvc->tick();
            $this->info(sprintf(
                'Semaphore post-run validation tick: reconciled=%d apiCalls=%d pending=%d validated=%d inconclusive=%d stillPending=%d errors=%d',
                $valRes['reconciled'],
                $valRes['apiCalls'],
                $valRes['checkedPending'],
                $valRes['validated'],
                $valRes['inconclusive'],
                $valRes['stillPending'],
                count($valRes['errors'])
            ));
            foreach ($valRes['errors'] as $err) {
                $this->warn($err);
            }
        }

        $notifSvc = app(NotificationService::class);
        $notifRes = $notifSvc->deliverPending(20);
        $pruned = $notifSvc->pruneOldDeliveries();
        if ($notifRes['checked'] > 0 || $pruned > 0) {
            $this->info(sprintf(
                'Semaphore notifications tick: checked=%d sent=%d retried=%d failed=%d pruned=%d',
                $notifRes['checked'],
                $notifRes['sent'],
                $notifRes['retried'],
                $notifRes['failed'],
                $pruned
            ));
            foreach ($notifRes['errors'] as $err) {
                $this->warn($err);
            }
        }

        return self::SUCCESS;
    }
}
