<?php

declare(strict_types=1);

use App\Erp\ProductImported;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // Generate the local fallback secret once when Symfony compiles the container.
    $container->parameters()->set('env(APP_SECRET)', bin2hex(random_bytes(32)));
    $container->extension('framework', [
        'secret' => '%env(APP_SECRET)%',
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'router' => ['utf8' => true],
        'validation' => ['enabled' => true, 'enable_attributes' => true],
        'http_client' => ['scoped_clients' => [
            'erp.client' => [
                'base_uri' => 'http://erp:8090/',
                'timeout' => 4,
                'max_duration' => 8,
                'max_redirects' => 0,
                'no_proxy' => 'erp',
            ],
        ]],
        'messenger' => [
            'transports' => [
                'catalogue' => [
                    'dsn' => 'relais-kafka://relais-products',
                    'options' => ['group_id' => 'relais-erp'],
                    // PostgreSQL schedules ERP retries. Enabling Messenger retries too would
                    // multiply attempts.
                    'retry_strategy' => ['max_retries' => 0],
                ],
            ],
            'routing' => [ProductImported::class => ['senders' => ['catalogue']]],
        ],
    ]);
};
