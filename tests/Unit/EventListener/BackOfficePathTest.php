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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\EventListener;

use BackOfficeDefaultTwigBundle\EventListener\AdminContextRequestListener;
use BackOfficeDefaultTwigBundle\EventListener\AdminLocaleListener;
use BackOfficeDefaultTwigBundle\EventListener\CsrfTokenExceptionListener;
use BackOfficeDefaultTwigBundle\EventListener\SupplierFilterGuardListener;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Catalog\ProductFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\Exception\TokenAuthenticationException;

/**
 * The listeners of the theme act on the pages of the back office only: "/admin" and what is
 * below it, spelled the way the router reads it. A storefront page whose address merely starts
 * with "admin" is left alone.
 */
final class BackOfficePathTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'the home of the back office' => ['/admin', true];
        yield 'a page of the back office' => ['/admin/catalog/products', true];
        yield 'a page with an encoded letter' => ['/%61dmin/catalog/products', true];
        yield 'a storefront page whose name starts with admin' => ['/administrative-fees.html', false];
        yield 'a storefront folder named admin' => ['/news/admin/tips.html', false];
    }

    #[DataProvider('paths')]
    public function testOnlyABackOfficePageIsStampedAsAdmin(string $path, bool $isBackOffice): void
    {
        $request = Request::create($path);

        (new AdminContextRequestListener())($this->requestEvent($request));

        self::assertSame($isBackOffice, $request->fromAdmin());
    }

    #[DataProvider('paths')]
    public function testOnlyABackOfficePageAnswersAFailedTokenWithA403(string $path, bool $isBackOffice): void
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            new TokenAuthenticationException('stale'),
        );

        (new CsrfTokenExceptionListener())($event);

        self::assertSame($isBackOffice ? 403 : null, $event->getResponse()?->getStatusCode());
    }

    #[DataProvider('paths')]
    public function testOnlyABackOfficePageDropsTheSupplierFilterOfAnAdminWithoutTheRight(string $path, bool $isBackOffice): void
    {
        $access = $this->createStub(AdminAccessChecker::class);
        $access->method('can')->willReturn(false);
        $request = Request::create($path, parameters: [ProductFilters::KEY_SUPPLIER => '3']);

        (new SupplierFilterGuardListener($access))($this->requestEvent($request));

        self::assertSame(!$isBackOffice, $request->query->has(ProductFilters::KEY_SUPPLIER));
    }

    public function testAStorefrontPageKeepsItsOwnLanguage(): void
    {
        $request = Request::create('/administrative-fees.html');
        $request->setLocale('de_DE');
        $request->setSessionFactory(static fn () => self::fail('The session is not read for a storefront page.'));

        (new AdminLocaleListener())->onKernelRequest($this->requestEvent($request));

        self::assertSame('de_DE', $request->getLocale());
    }

    private function requestEvent(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
