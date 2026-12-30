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

namespace BackOfficeDefaultTwigBundle\Service\Configuration;

use BackOfficeDefaultTwigBundle\Repository\ModuleRepository;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Model\MessageQuery;
use Thelia\Module\BaseModule;

/**
 * What the follow-up screen offers. A stored code the shop no longer knows stays offered,
 * so that saving the screen never changes it silently.
 */
final readonly class UnpaidFollowupChoices
{
    private const DEFAULT_MESSAGE = 'order_unpaid_reminder';

    public function __construct(
        private ModuleRepository $modules,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<string>
     */
    public function messageCodes(): array
    {
        $codes = [];

        foreach (MessageQuery::create()->orderByName()->find() as $message) {
            $codes[] = (string) $message->getName();
        }

        return $codes;
    }

    /**
     * @param list<?string> $storedCodes
     *
     * @return array<string, string> e-mail code by label, the usual reminder first
     */
    public function messages(string $locale, array $storedCodes): array
    {
        $choices = [];

        foreach (MessageQuery::create()->orderByName()->find() as $message) {
            $code = (string) $message->getName();
            $title = (string) $message->setLocale($locale)->getTitle();
            $label = '' !== $title && $title !== $code ? \sprintf('%s (%s)', $title, $code) : $code;

            $choices = self::DEFAULT_MESSAGE === $code ? [$label => $code] + $choices : $choices + [$label => $code];
        }

        foreach (array_diff(array_filter($storedCodes), $choices) as $code) {
            $choices[$this->translator->trans('%code% (no longer exists)', ['%code%' => $code])] = $code;
        }

        return $choices;
    }

    /**
     * @param list<string> $storedCodes
     *
     * @return array<string, string> payment module code by label, active or not
     */
    public function paymentModules(string $locale, array $storedCodes): array
    {
        $choices = [];

        foreach ($this->modules->findAllByType(BaseModule::PAYMENT_MODULE_TYPE, $locale) as $module) {
            $code = (string) $module->getCode();
            $title = (string) $module->getTitle();
            $choices['' !== $title && $title !== $code ? \sprintf('%s (%s)', $title, $code) : $code] = $code;
        }

        foreach (array_diff($storedCodes, $choices) as $code) {
            $choices[$this->translator->trans('%code% (module not installed)', ['%code%' => $code])] = $code;
        }

        return $choices;
    }
}
