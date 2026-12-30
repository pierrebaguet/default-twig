<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BackOfficeDefaultTwigBundle\Tests\Support\Kernel;

use App\Kernel;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\ModuleAmountCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\ModuleConditionFragment;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\NoteCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\PlainAmountCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\TwoFieldsCouponType;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\TwoFieldsTypeFragment;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The application with the services of a module that brings a coupon type, conditions and their
 * fields, declared the way a module declares them: nothing tags them by hand.
 *
 * It compiles into a cache directory of its own, so they never reach the container the other tests
 * run against.
 */
final class CouponModuleKernel extends Kernel
{
    /**
     * Symfony looks for the project from the file of the running kernel class,
     * which sits inside this template, next to its own composer.json: point it
     * back at the shop the application kernel belongs to.
     */
    public function getProjectDir(): string
    {
        return \dirname(self::applicationKernelFile(), 2);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir().\DIRECTORY_SEPARATOR.'coupon_module_kernel';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container->withPath(self::applicationKernelFile()));

        $container->extension('twig', ['paths' => [\dirname(__DIR__).'/Coupon/templates' => 'CouponTestModule']]);

        $services = $container->services()->defaults()->autowire()->autoconfigure()->public();
        $services->set(TwoFieldsCouponType::SERVICE_ID, TwoFieldsCouponType::class);
        $services->set(NoteCondition::SERVICE_ID, NoteCondition::class);
        $services->set(ModuleAmountCondition::SERVICE_ID, ModuleAmountCondition::class);
        $services->set(PlainAmountCondition::SERVICE_ID, PlainAmountCondition::class);
        $services->set(TwoFieldsTypeFragment::class);
        $services->set(ModuleConditionFragment::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        parent::configureRoutes($routes->withPath(self::applicationKernelFile()));
    }

    /**
     * The application kernel imports the configuration of the shop by paths
     * relative to its own file, which a configurator resolves against the file
     * of the running kernel class: handing it that file keeps them pointing at
     * the shop.
     */
    private static function applicationKernelFile(): string
    {
        return (string) (new \ReflectionClass(Kernel::class))->getFileName();
    }
}
