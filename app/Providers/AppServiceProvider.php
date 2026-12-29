<?php

namespace App\Providers;

use App\Services\Cloudways\CloudwaysSftpClient;
use App\Services\Cloudways\PhpseclibCloudwaysSftpClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CloudwaysSftpClient::class, PhpseclibCloudwaysSftpClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
