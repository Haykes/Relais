<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Share Messenger configuration between the HTTP application and console workers. The ERP
 * simulator runs in a separate process.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Load framework settings before binding the application ports to local adapters. */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import(__DIR__ . '/../config/framework.php');
        $container->import(__DIR__ . '/../config/services.php');
    }

    /** Mount controller attributes under the API prefix used by the editor. */
    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__ . '/Controller/', 'attribute')->prefix('/api');
    }
}
