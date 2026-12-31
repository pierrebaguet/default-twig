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

namespace BackOfficeDefaultTwigBundle\Tests\Support\Menu;

use Thelia\Core\Event\Hook\HookRenderBlockEvent;
use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Hook\BaseHook;

/**
 * Adds to the side menu what modules add to it: two links under Tools, and a section of its own.
 */
final class MenuProbeHook extends BaseHook
{
    public function __construct(private readonly bool $drawsItsSection = true)
    {
        parent::__construct();

        $this->module = new MenuProbe();
    }

    public function addLinks(HookRenderBlockEvent $event): void
    {
        $event->add(['id' => 'menu-probe-reviews', 'class' => '', 'url' => '/admin/module/MenuProbe/reviews', 'title' => 'Probe reviews']);
        $event->add(['id' => '', 'class' => '', 'url' => '/admin/module/MenuProbe/sync', 'title' => 'Probe sync']);
    }

    public function drawSection(HookRenderEvent $event): void
    {
        if (!$this->drawsItsSection) {
            return;
        }

        $event->add('<li class="nav-item" data-testid="menu-probe-section"><a class="nav-link" href="/admin/module/MenuProbe">Probe section</a></li>');
    }
}
