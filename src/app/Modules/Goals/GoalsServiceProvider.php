<?php

namespace App\Modules\Goals;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class GoalsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Route::middleware('api')
            ->prefix('api/v1/goals')
            ->group(__DIR__.'/routes.php');
    }
}
