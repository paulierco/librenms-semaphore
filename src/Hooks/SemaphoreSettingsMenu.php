<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;

/**
 * Adds "Semaphore Settings" directly under Overview -> Plugins for LibreNMS admins.
 */
final class SemaphoreSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-settings';

    public function authorize(User $user): bool
    {
        return SemaphoreServiceProvider::isEnabled()
            && Gate::forUser($user)->allows('plugin.admin');
    }

    /** @return array<string,mixed> */
    public function data(): array
    {
        return [];
    }
}
