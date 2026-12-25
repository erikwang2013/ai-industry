<?php

namespace App\Providers;

use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Migrations and tests need the core schema first; create it before Laravel creates its migration table.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            if (! $this->app->runningInConsole() || $event->connection->getDriverName() !== 'pgsql') {
                return;
            }

            $searchPath = (string) $event->connection->getConfig('search_path');

            if (trim(explode(',', $searchPath)[0]) !== 'core') {
                return;
            }

            $exists = $event->connection->selectOne("select 1 from pg_namespace where nspname = 'core'");

            if ($exists === null) {
                $event->connection->statement('create schema if not exists "core"');
            }
        });
    }
}
