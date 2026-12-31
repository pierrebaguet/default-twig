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

namespace BackOfficeDefaultTwigBundle\Twig;

use Symfony\Component\Asset\Packages;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\MappedAsset;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Renders the importmap of the back-office pages.
 *
 * The application importmap.php belongs to the front-office theme, so the
 * back-office cannot register entries in it. This extension renders a
 * page-local <script type="importmap"> instead, built from the asset map:
 * the bare module names the theme JavaScript imports, plus every relative
 * import of the module graph keyed by its undigested public path — the same
 * entries importmap() would emit — so the digested files produced by
 * asset-map:compile stay resolvable in production.
 *
 * Every address goes through the asset packages, as asset() does for the entry
 * script: a browser resolves a relative import against the address of the file that
 * holds it, so the map must name the domain (or the subdirectory) that file came from.
 */
final class ImportMapExtension extends AbstractExtension
{
    private const ENTRYPOINT = 'backoffice/app.js';

    /**
     * Bare import name => logical path in the asset map.
     */
    private const BARE_IMPORTS = [
        '@hotwired/stimulus' => 'backoffice/vendor/stimulus.js',
        'bootstrap' => 'backoffice-bootstrap/bootstrap.esm.min.js',
        '@popperjs/core' => 'backoffice/vendor/popper.js',
        'htmx.org' => 'backoffice/vendor/htmx.esm.js',
        'chart.js' => 'backoffice/vendor/chart.js',
        '@kurkle/color' => 'backoffice/vendor/color.esm.js',
        'qrcode-generator' => 'backoffice/vendor/qrcode.mjs',
    ];

    /**
     * Relative imports the AssetMapper compiler fails to detect, mapped by hand.
     * chart.js imports its helpers chunk with a named-import list containing "$",
     * which Symfony's import parser does not match, so the chunk never reaches
     * the import graph walked below. The entry keys itself by its undigested
     * public path, exactly as a detected relative import would.
     *
     * Logical path of the imported file => logical path of the file importing it.
     */
    private const UNDETECTED_RELATIVE_IMPORTS = [
        'backoffice/vendor/chunks/helpers.dataset.js' => 'backoffice/vendor/chart.js',
    ];

    public function __construct(
        private readonly AssetMapperInterface $assetMapper,
        private readonly ?Packages $assetPackages = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('bo_importmap', $this->render(...), ['is_safe' => ['html']]),
        ];
    }

    public function render(): string
    {
        $imports = [];
        $preloads = [];
        $seen = [];

        $entrypoint = $this->requireAsset(self::ENTRYPOINT, 'the back-office entrypoint');
        $preloads[] = $this->url($entrypoint);
        $this->collectRelativeImports($entrypoint, $imports, $preloads, $seen);

        foreach (self::BARE_IMPORTS as $name => $logicalPath) {
            $asset = $this->requireAsset($logicalPath, \sprintf('the "%s"', $name));
            $imports[$name] = $this->url($asset);
            $this->collectRelativeImports($asset, $imports, $preloads, $seen);
        }

        foreach (self::UNDETECTED_RELATIVE_IMPORTS as $logicalPath => $importerLogicalPath) {
            $asset = $this->requireAsset($logicalPath, \sprintf('the "%s"', $logicalPath));
            $importer = $this->requireAsset($importerLogicalPath, \sprintf('the "%s"', $importerLogicalPath));
            $imports[$this->baseUrl($importer).$asset->publicPathWithoutDigest] = $this->url($asset);
            $this->collectRelativeImports($asset, $imports, $preloads, $seen);
        }

        $json = json_encode(
            ['imports' => $imports],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_PRETTY_PRINT,
        );

        $html = '<script type="importmap">'.$json.'</script>'.\PHP_EOL;
        foreach ($preloads as $path) {
            $html .= \sprintf('<link rel="modulepreload" href="%s">', htmlspecialchars($path, \ENT_QUOTES)).\PHP_EOL;
        }

        return $html;
    }

    /**
     * Walks the JavaScript import graph of an asset and maps every relative
     * import (rewritten by AssetMapper to an undigested public path) to the
     * digested public path of its target.
     *
     * @param array<string, string>   $imports
     * @param list<string>            $preloads
     * @param array<string, bool>     $seen
     */
    private function collectRelativeImports(MappedAsset $asset, array &$imports, array &$preloads, array &$seen): void
    {
        if (isset($seen[$asset->logicalPath])) {
            return;
        }
        $seen[$asset->logicalPath] = true;

        foreach ($asset->getJavaScriptImports() as $import) {
            // Bare imports are pinned explicitly in BARE_IMPORTS.
            if (!$import->addImplicitlyToImportMap) {
                continue;
            }

            $imported = $this->assetMapper->getAsset($import->assetLogicalPath);
            if (!$imported instanceof MappedAsset) {
                continue;
            }

            $importName = $this->baseUrl($asset).$import->importName;
            if (!isset($imports[$importName])) {
                $url = $this->url($imported);
                $imports[$importName] = $url;

                if (!$import->isLazy && !\in_array($url, $preloads, true)) {
                    $preloads[] = $url;
                }
            }

            $this->collectRelativeImports($imported, $imports, $preloads, $seen);
        }
    }

    private function url(MappedAsset $asset): string
    {
        // The leading slash is taken off so that the package can put its own base first.
        return $this->assetPackages?->getUrl(ltrim($asset->publicPath, '/')) ?? $asset->publicPath;
    }

    /**
     * What the asset packages put before the public path of a file: the domain that serves
     * it, or the subdirectory of the shop, or nothing. The relative imports of the file
     * resolve under it. With several base URLs, each file has its own.
     */
    private function baseUrl(MappedAsset $asset): string
    {
        // A version may follow as a query, which a browser drops when it resolves an import.
        $url = explode('?', $this->url($asset), 2)[0];

        return str_ends_with($url, $asset->publicPath) ? substr($url, 0, -\strlen($asset->publicPath)) : '';
    }

    private function requireAsset(string $logicalPath, string $description): MappedAsset
    {
        $asset = $this->assetMapper->getAsset($logicalPath);

        if (!$asset instanceof MappedAsset) {
            throw new \RuntimeException(\sprintf('For the back-office importmap, %s vendor asset is missing from the asset map (logical path "%s"): install the theme Composer dependencies and clear the cache.', $description, $logicalPath));
        }

        return $asset;
    }
}
