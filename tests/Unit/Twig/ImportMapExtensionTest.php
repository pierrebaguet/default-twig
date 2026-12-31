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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Twig;

use BackOfficeDefaultTwigBundle\Twig\ImportMapExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\PackageInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\UrlPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\ImportMap\JavaScriptImport;
use Symfony\Component\AssetMapper\MappedAsset;

/**
 * A browser resolves a relative import against the address of the script that holds it: the map
 * must answer to that address, wherever the assets are served from.
 */
final class ImportMapExtensionTest extends TestCase
{
    private const BOOTSTRAP = 'backoffice/bootstrap.js';
    private const CHART_HELPERS = 'backoffice/vendor/chunks/helpers.dataset.js';

    /**
     * @return iterable<string, array{PackageInterface, string}>
     */
    public static function packages(): iterable
    {
        yield 'the shop itself' => [new PathPackage('/', new EmptyVersionStrategy()), ''];
        yield 'a shop in a subdirectory' => [new PathPackage('/shop', new EmptyVersionStrategy()), '/shop'];
        yield 'another domain' => [new UrlPackage('https://cdn.example.com', new EmptyVersionStrategy()), 'https://cdn.example.com'];
        yield 'another domain, under a path' => [new UrlPackage('https://cdn.example.com/shop', new EmptyVersionStrategy()), 'https://cdn.example.com/shop'];
        yield 'a version in the query' => [new PathPackage('/', new StaticVersionStrategy('v1')), ''];
        yield 'a version in the path' => [new PathPackage('/', new StaticVersionStrategy('v1', '%2$s/%1$s')), '/v1'];
    }

    #[DataProvider('packages')]
    public function testTheRelativeImportsResolveWhereTheScriptComesFrom(PackageInterface $package, string $base): void
    {
        $packages = new Packages($package);
        $html = (new ImportMapExtension($this->mapper(), $packages))->render();
        $imports = $this->imports($html);

        foreach ([self::BOOTSTRAP, self::CHART_HELPERS] as $script) {
            self::assertArrayHasKey($base.'/assets/'.$script, $imports);
            self::assertSame($packages->getUrl('assets/'.$this->digested($script)), $imports[$base.'/assets/'.$script]);
        }
        self::assertSame($packages->getUrl('assets/'.$this->digested('backoffice/vendor/stimulus.js')), $imports['@hotwired/stimulus']);
        self::assertStringContainsString('<link rel="modulepreload" href="'.$packages->getUrl('assets/'.$this->digested(self::BOOTSTRAP)).'">', $html);
        self::assertStringContainsString('<link rel="modulepreload" href="'.$packages->getUrl('assets/'.$this->digested('backoffice/app.js')).'">', $html);
    }

    public function testNothingChangesForAShopThatServesItsOwnAssets(): void
    {
        self::assertSame(
            (new ImportMapExtension($this->mapper()))->render(),
            (new ImportMapExtension($this->mapper(), new Packages(new PathPackage('/', new EmptyVersionStrategy()))))->render(),
        );
    }

    /**
     * Several base URLs share the files out: an import resolves on the domain of its importer,
     * whatever the domain its own file is served from.
     */
    public function testWithSeveralDomainsAnImportIsReadOnTheDomainOfItsImporter(): void
    {
        $packages = new Packages(new UrlPackage(['https://a.example.com', 'https://b.example.com', 'https://c.example.com'], new EmptyVersionStrategy()));
        $imports = $this->imports((new ImportMapExtension($this->mapper(), $packages))->render());

        foreach ([self::BOOTSTRAP => 'backoffice/app.js', self::CHART_HELPERS => 'backoffice/vendor/chart.js'] as $imported => $importer) {
            $importerUrl = $packages->getUrl('assets/'.$this->digested($importer));
            $domain = substr($importerUrl, 0, (int) strpos($importerUrl, '/assets/'));

            self::assertSame($packages->getUrl('assets/'.$this->digested($imported)), $imports[$domain.'/assets/'.$imported] ?? null);
        }
    }

    /**
     * @return array<string, string>
     */
    private function imports(string $html): array
    {
        self::assertSame(1, preg_match('#<script type="importmap">(.+?)</script>#s', $html, $matches));

        return json_decode($matches[1], true, 512, \JSON_THROW_ON_ERROR)['imports'];
    }

    /** Every file exists, and the entry script imports one other. */
    private function mapper(): AssetMapperInterface
    {
        $mapper = $this->createStub(AssetMapperInterface::class);
        $mapper->method('getAsset')->willReturnCallback(fn (string $logicalPath): MappedAsset => new MappedAsset(
            $logicalPath,
            publicPathWithoutDigest: '/assets/'.$logicalPath,
            publicPath: '/assets/'.$this->digested($logicalPath),
            javaScriptImports: 'backoffice/app.js' === $logicalPath
                ? [new JavaScriptImport('/assets/'.self::BOOTSTRAP, self::BOOTSTRAP, self::BOOTSTRAP, addImplicitlyToImportMap: true)]
                : [],
        ));

        return $mapper;
    }

    private function digested(string $logicalPath): string
    {
        return substr($logicalPath, 0, -3).'-abc1234.js';
    }
}
