<?php

namespace App\Providers;

use App\Modules\Attachments\AttachmentSweep;
use App\Modules\Finance\Recurrences\ExtendHorizon;
use App\Support\Scheduling\RecurringTasks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class RecurringTaskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RecurringTasks::class, function ($app) {
            $tasks = new RecurringTasks($app['cache']->store());

            $this->define($tasks);

            return $tasks;
        });
    }

    /** Register business tasks here. Cron expressions are evaluated in UTC. */
    private function define(RecurringTasks $tasks): void
    {
        $tasks->register('extend-recurrences', '20 3 * * *', function (): void {
            app(ExtendHorizon::class)();
        });

        // Files of deleted accounts and of interrupted uploads.
        $tasks->register('sweep-attachments', '40 3 * * *', function (): void {
            app(AttachmentSweep::class)();
        });

        // Failed jobs may hold SQL values: keep them for 7 days at most.
        $tasks->register('prune-failed-jobs', '0 * * * *', function (): void {
            if (Artisan::call('queue:prune-failed', ['--hours' => 168]) !== 0) {
                throw new RuntimeException('queue:prune-failed failed.');
            }
        });
    }
}
