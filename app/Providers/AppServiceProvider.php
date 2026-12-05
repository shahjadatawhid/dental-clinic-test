<?php

namespace App\Providers;

use App\Listeners\AuthActivitySubscriber;
use App\Settings\Settings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Settings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::subscribe(AuthActivitySubscriber::class);

        // P2-b: on a clinic's server, passwords need 10+ characters with letters and numbers.
        // Locally and in tests the demo accounts keep their simple "password".
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->numbers()
            : Password::min(8));

        // In migrations: $table->userstamps();  → created_by, updated_by (FK users, never cascade-deleted)
        Blueprint::macro('userstamps', function () {
            /** @var Blueprint $this */
            $this->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $this->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }
}
