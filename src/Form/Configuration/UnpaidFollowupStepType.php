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

namespace BackOfficeDefaultTwigBundle\Form\Configuration;

use BackOfficeDefaultTwigBundle\Service\Configuration\UnpaidFollowupRows;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One reminder of the follow-up of unpaid orders.
 */
final class UnpaidFollowupStepType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('message', ChoiceType::class, [
                'required' => false,
                'label' => $this->translator->trans('E-mail'),
                'placeholder' => $this->translator->trans('Choose an e-mail'),
                'choices' => $options['message_choices'],
            ])
            // Text, so that a delay that cannot be read stays on screen until it is corrected.
            ->add('delay', TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Delay'),
                'attr' => ['inputmode' => 'numeric'],
            ])
            ->add('unit', ChoiceType::class, [
                'label' => $this->translator->trans('Unit'),
                'choices' => [
                    $this->translator->trans('days') => UnpaidFollowupRows::DAYS,
                    $this->translator->trans('hours') => UnpaidFollowupRows::HOURS,
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired(['message_choices'])
            ->setAllowedTypes('message_choices', 'array');
    }
}
