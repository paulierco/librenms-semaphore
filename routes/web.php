<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreDeviceController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreGlobalController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreInventoryController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreTaskController;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/device/{device}/semaphore', SemaphoreDeviceController::class)
        ->whereNumber('device')
        ->name('device.semaphore');

    Route::get('/plugin/semaphore', SemaphoreGlobalController::class)
        ->name('semaphore.global');

    Route::post('/plugin/semaphore/device/{device}/run', [SemaphoreTaskController::class, 'runDevice'])
        ->whereNumber('device')
        ->name('semaphore.device.run');

    Route::post('/plugin/semaphore/device/{device}/rediscover', [SemaphoreTaskController::class, 'rediscover'])
        ->whereNumber('device')
        ->name('semaphore.device.rediscover');

    Route::post('/plugin/semaphore/group/{group}/run', [SemaphoreTaskController::class, 'runGroup'])
        ->whereNumber('group')
        ->name('semaphore.group.run');

    Route::post('/plugin/semaphore/adhoc/run', [SemaphoreTaskController::class, 'runAdhoc'])
        ->name('semaphore.adhoc.run');

    Route::get('/plugin/semaphore/tasks/{task}', [SemaphoreTaskController::class, 'show'])
        ->whereNumber('task')
        ->name('semaphore.tasks.show');

    Route::get('/plugin/semaphore/tasks/{task}/download', [SemaphoreTaskController::class, 'download'])
        ->whereNumber('task')
        ->name('semaphore.tasks.download');

    Route::post('/plugin/semaphore/tasks/{task}/stop', [SemaphoreTaskController::class, 'stop'])
        ->whereNumber('task')
        ->name('semaphore.tasks.stop');

    Route::get('/plugin/semaphore/history', [SemaphoreTaskController::class, 'history'])
        ->name('semaphore.history');

    Route::get('/plugin/semaphore/templates/{template}/tasks', [SemaphoreTaskController::class, 'templateTasks'])
        ->whereNumber('template')
        ->name('semaphore.templates.tasks');

    Route::get('/plugin/semaphore/backup', [SemaphoreTaskController::class, 'projectBackup'])
        ->name('semaphore.backup');

    Route::post('/plugin/semaphore/schedules', [SemaphoreTaskController::class, 'storeSchedule'])
        ->name('semaphore.schedules.store');

    Route::post('/plugin/semaphore/schedules/{schedule}/toggle', [SemaphoreTaskController::class, 'toggleSchedule'])
        ->whereNumber('schedule')
        ->name('semaphore.schedules.toggle');

    Route::delete('/plugin/semaphore/schedules/{schedule}', [SemaphoreTaskController::class, 'destroySchedule'])
        ->whereNumber('schedule')
        ->name('semaphore.schedules.destroy');
});

// Opt-in dynamic Ansible inventory feed using LibreNMS's API middleware (auth:sanctum).
// Applies per-device view authorization to every emitted host and group.
Route::middleware(['api'])
    ->get('/plugin/semaphore/inventory', SemaphoreInventoryController::class)
    ->name('semaphore.inventory');
