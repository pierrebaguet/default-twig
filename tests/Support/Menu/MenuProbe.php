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

use Thelia\Module\BaseModule;

/**
 * A module that is in no database: enough for a hook to say whose it is.
 */
final class MenuProbe extends BaseModule
{
}
