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
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The follow-up of unpaid orders: its reminders, its cancellation, and the payment modules
 * it leaves alone.
 */
final class UnpaidFollowupSettingsType extends AbstractType
{
    public const FIELD_REMINDERS = 'reminders';
    public const FIELD_CANCEL_ENABLED = 'cancel_enabled';
    public const FIELD_CANCEL_DELAY = 'cancel_delay';
    public const FIELD_CANCEL_UNIT = 'cancel_unit';
    public const FIELD_EXCLUDED_MODULES = 'excluded_modules';
    public const ERROR_ID_PREFIX = 'unpaid-followup-error-';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UnpaidFollowupRows $rows,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $messageCodes = $options['message_codes'];
        $messageChoices = $options['message_choices'];

        $builder
            ->add(self::FIELD_REMINDERS, CollectionType::class, [
                'label' => false,
                'entry_type' => UnpaidFollowupStepType::class,
                'entry_options' => ['label' => false, 'message_choices' => $messageChoices],
                'allow_add' => true,
                'allow_delete' => true,
                'prototype_data' => ['message' => null, 'delay' => '', 'unit' => UnpaidFollowupRows::DAYS],
            ])
            ->add(self::FIELD_CANCEL_ENABLED, CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Cancel the order if it stays unpaid'),
                'help' => $this->translator->trans('Stock and promo codes are given back.'),
            ])
            ->add(self::FIELD_CANCEL_DELAY, TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Delay'),
                'attr' => ['inputmode' => 'numeric'],
            ])
            ->add(self::FIELD_CANCEL_UNIT, ChoiceType::class, [
                'label' => $this->translator->trans('Unit'),
                'choices' => [
                    $this->translator->trans('days') => UnpaidFollowupRows::DAYS,
                    $this->translator->trans('hours') => UnpaidFollowupRows::HOURS,
                ],
            ])
            ->add(self::FIELD_EXCLUDED_MODULES, ChoiceType::class, [
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choices' => $options['module_choices'],
                'label' => $this->translator->trans('Never follow up these means of payment'),
                'help' => $this->translator->trans('For payments that arrive days later, such as a cheque or a bank transfer.'),
            ])
            ->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($messageCodes): void {
                $this->refuse($event->getForm(), $messageCodes);
            });
    }

    /**
     * Ties each refused field to its refusal, which the page lists with the matching id.
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $position = 0;

        foreach ($form->getErrors() as $error) {
            $id = self::ERROR_ID_PREFIX.$position++;
            $path = $error instanceof FormError ? $error->getCause() : null;

            if (!\is_array($path)) {
                continue;
            }

            $field = array_reduce($path, static fn (FormView $parent, int|string $name): FormView => $parent[$name], $view);
            $described = $field->vars['attr']['aria-describedby'] ?? null;
            $field->vars['attr']['aria-invalid'] = 'true';
            $field->vars['attr']['aria-describedby'] = null === $described ? $id : $described.' '.$id;
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults(['csrf_token_id' => 'admin.unpaid-followup-settings'])
            ->setRequired(['message_codes', 'message_choices', 'module_choices'])
            ->setAllowedTypes('message_codes', 'array')
            ->setAllowedTypes('message_choices', 'array')
            ->setAllowedTypes('module_choices', 'array');
    }

    /**
     * The fields are read one by one: one that failed to transform keeps its former value in
     * the data of the form. It is read as '', which no field accepts, never as left empty.
     *
     * @param list<string> $messageCodes
     */
    private function refuse(FormInterface $form, array $messageCodes): void
    {
        $read = static fn (FormInterface $field): mixed => $field->isSynchronized() ? $field->getData() : '';
        $reminders = [];
        $names = [];

        foreach ($form->get(self::FIELD_REMINDERS) as $name => $reminder) {
            $names[] = $name;
            $reminders[] = [
                'message' => $read($reminder->get('message')),
                'delay' => $read($reminder->get('delay')),
                'unit' => $read($reminder->get('unit')),
            ];
        }

        $cancellation = [
            'enabled' => (bool) $read($form->get(self::FIELD_CANCEL_ENABLED)),
            'delay' => $read($form->get(self::FIELD_CANCEL_DELAY)),
            'unit' => $read($form->get(self::FIELD_CANCEL_UNIT)),
        ];

        foreach ($this->rows->refusals($reminders, $cancellation, $messageCodes) as $refusal) {
            $path = null === $refusal['reminder']
                ? ['cancel_'.$refusal['field']]
                : [self::FIELD_REMINDERS, $names[$refusal['reminder']], $refusal['field']];

            $form->addError(new FormError($refusal['message'], cause: $path));
        }
    }
}
