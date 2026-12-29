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

namespace BackOfficeDefaultTwigBundle\Form\Extension;

use BackOfficeDefaultTwigBundle\Service\Admin\RefusedSubmission;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Fills the view of a form with what was typed in it, when its screen is shown again after a
 * refusal. Passwords, files and tokens are never written back.
 */
final class RefusedInputExtension extends AbstractTypeExtension
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (null !== $view->parent) {
            return;
        }

        $typed = $this->requestStack->getMainRequest()?->attributes->get(RefusedSubmission::ATTRIBUTE)['input'][$form->getName()] ?? null;

        if (\is_array($typed)) {
            $this->fill($view, $typed);
        }
    }

    private function fill(FormView $view, mixed $typed): void
    {
        $blockPrefixes = $view->vars['block_prefixes'] ?? [];

        if (($view->vars['disabled'] ?? false) || '_token' === $view->vars['name'] || \in_array('password', $blockPrefixes, true) || \in_array('file', $blockPrefixes, true)) {
            return;
        }

        if (isset($view->vars['checked'])) {
            $view->vars['checked'] = null !== $typed;

            return;
        }

        if (isset($view->vars['choices'])) {
            $multiple = (bool) ($view->vars['multiple'] ?? false);
            $chosen = $multiple ? array_values(array_filter((array) $typed, \is_scalar(...))) : (\is_scalar($typed) ? (string) $typed : '');
            $view->vars['value'] = $chosen;

            // The boxes or radio buttons of an expanded choice are its children.
            foreach ($view->children as $child) {
                if (isset($child->vars['checked'])) {
                    $child->vars['checked'] = \in_array($child->vars['value'], (array) $chosen, true);
                }
            }

            return;
        }

        if ([] !== $view->children) {
            foreach ($view->children as $name => $child) {
                $posted = \is_array($typed) && \array_key_exists($name, $typed);

                // A box left unticked and a list where nothing is chosen are not posted; any other field absent from the request keeps its value.
                if ($posted || isset($child->vars['checked']) || (isset($child->vars['choices']) && ($child->vars['multiple'] ?? false))) {
                    $this->fill($child, $posted ? $typed[$name] : null);
                }
            }

            return;
        }

        if (\is_scalar($typed)) {
            $view->vars['value'] = (string) $typed;
        }
    }
}
