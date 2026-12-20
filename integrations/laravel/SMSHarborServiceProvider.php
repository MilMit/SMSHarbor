<?php
declare(strict_types=1);

namespace SMSHarbor\Laravel;

use Illuminate\Support\ServiceProvider;
use SMSHarbor\Sdk\Client;

class SMSHarborServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Client::class, function ($app) {
            $cfg = $app['config']->get('services.smsharbor', []);
            return new Client((string) ($cfg['url'] ?? ''), (string) ($cfg['key'] ?? ''));
        });
    }
}
