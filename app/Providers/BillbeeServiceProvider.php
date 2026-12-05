<?php

namespace App\Providers;

use App\Settings\BillbeeSettings;
use BillbeeDe\BillbeeAPI\Billbee;
use BillbeeDe\BillbeeAPI\Config;
use Exception;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

class BillbeeServiceProvider extends ServiceProvider implements DeferrableProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->singleton(Billbee::class, function ($app): Billbee {
            $settings = $app->make(BillbeeSettings::class);

            $user = $settings->username ?? config('services.billbee.username');
            $apiPassword = $settings->password ?? config('services.billbee.api_password');
            $apiKey = $settings->key ?? config('services.billbee.api_key');

            if (empty($user) || empty($apiPassword) || empty($apiKey)) {
                throw new Exception('Billbee API credentials are missing.');
            }

            return new Billbee(new Config(
                username: $user,
                apiPassword: $apiPassword,
                apiKey: $apiKey,
                logger: $app->make('log'),
            ));
        });
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [Billbee::class];
    }
}
