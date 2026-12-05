<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;

final class SemaphoreMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu';

    public function authorize(User $user): bool
    {
        return SemaphoreServiceProvider::isEnabled()
            && SemaphoreServiceProvider::isConfigured();
    }

    public function data(): array
    {
        return [];
    }
}
