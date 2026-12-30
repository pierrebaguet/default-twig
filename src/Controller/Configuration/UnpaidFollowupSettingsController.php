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

namespace BackOfficeDefaultTwigBundle\Controller\Configuration;

use BackOfficeDefaultTwigBundle\Form\Configuration\UnpaidFollowupSettingsType;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormValidator;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Configuration\UnpaidFollowupChoices;
use BackOfficeDefaultTwigBundle\Service\Configuration\UnpaidFollowupOverview;
use BackOfficeDefaultTwigBundle\Service\Configuration\UnpaidFollowupRows;
use Propel\Runtime\Propel;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;
use Thelia\Model\ConfigQuery;
use Twig\Environment;

#[Route('/admin/configuration/unpaid-followup', name: 'admin.unpaid-followup-settings.')]
final class UnpaidFollowupSettingsController
{
    private const RESOURCE = AdminResources::CONFIG;
    private const FORM_NAME = 'thelia_unpaid_followup_settings';
    private const TEMPLATE = '@BackOfficeDefaultTwig/configuration/unpaid-followup/index.html.twig';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminFormValidator $validator,
        private readonly AdminFormErrorRenderer $errorRenderer,
        private readonly AdminLogger $adminLogger,
        private readonly AdminFlash $flash,
        private readonly FormFactoryInterface $formFactory,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly UnpaidFollowupSettings $settings,
        private readonly UnpaidFollowupRows $rows,
        private readonly UnpaidFollowupChoices $choices,
        private readonly UnpaidFollowupOverview $overview,
        private readonly Environment $twig,
    ) {
    }

    #[Route('', name: 'default', methods: ['GET'])]
    public function show(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        return $this->render($this->createForm($request));
    }

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $form = $this->createForm($request);

        try {
            $data = $this->validator->validate($form)->getData();
            $schedule = $this->rows->toJson($data[UnpaidFollowupSettingsType::FIELD_REMINDERS], $this->cancellation($data));
            $this->settings->parse($schedule);

            Propel::getConnection()->transaction(static function () use ($schedule, $data): void {
                ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, $schedule, false);
                ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, implode(',', $data[UnpaidFollowupSettingsType::FIELD_EXCLUDED_MODULES]), false);
            });
        } catch (\Throwable $exception) {
            ConfigQuery::resetCache();

            // The page lists the refusals of the form itself.
            if (!$form->isSubmitted() || $form->isValid()) {
                $this->errorRenderer->fail($this->translator->trans('Unpaid order follow-up settings failed.'), $exception);
            }

            return $this->render($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, 'Unpaid order follow-up settings changed', null);
        $this->flash->add($request, 'success', $this->translator->trans('' === $schedule
            ? 'Configuration saved. No step is set: unpaid orders are not followed up.'
            : 'Configuration saved successfully.'));

        return new RedirectResponse($this->urls->generate('admin.unpaid-followup-settings.default'));
    }

    private function render(FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        $stored = $this->storedSchedule();
        $errors = [];

        foreach ($form->isSubmitted() ? $form->getErrors() : [] as $error) {
            $errors[] = $error->getMessage();
        }

        $data = $form->getData();

        return new Response($this->twig->render(self::TEMPLATE, [
            'form' => $form->createView(),
            'errors' => $errors,
            'stored' => $stored,
            'overview' => $this->overview->of($stored),
            'timeline' => $this->rows->timeline($data[UnpaidFollowupSettingsType::FIELD_REMINDERS], $this->cancellation($data)),
        ]), $status);
    }

    private function createForm(Request $request): FormInterface
    {
        ['reminders' => $reminders, 'cancellation' => $cancellation] = $this->rows->fromStored($this->storedSchedule());
        $excluded = array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) ConfigQuery::read(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, '')),
        )));

        return $this->formFactory->createNamed(
            self::FORM_NAME,
            UnpaidFollowupSettingsType::class,
            [
                UnpaidFollowupSettingsType::FIELD_REMINDERS => $reminders,
                UnpaidFollowupSettingsType::FIELD_CANCEL_ENABLED => $cancellation['enabled'],
                UnpaidFollowupSettingsType::FIELD_CANCEL_DELAY => $cancellation['delay'],
                UnpaidFollowupSettingsType::FIELD_CANCEL_UNIT => $cancellation['unit'],
                UnpaidFollowupSettingsType::FIELD_EXCLUDED_MODULES => $excluded,
            ],
            [
                'message_codes' => $this->choices->messageCodes(),
                'message_choices' => $this->choices->messages($request->getLocale(), array_column($reminders, 'message')),
                'module_choices' => $this->choices->paymentModules($request->getLocale(), $excluded),
            ],
        );
    }

    /**
     * @param array<string, mixed> $data of the form
     *
     * @return array{enabled: bool, delay: ?string, unit: ?string}
     */
    private function cancellation(array $data): array
    {
        return [
            'enabled' => (bool) $data[UnpaidFollowupSettingsType::FIELD_CANCEL_ENABLED],
            'delay' => $data[UnpaidFollowupSettingsType::FIELD_CANCEL_DELAY],
            'unit' => $data[UnpaidFollowupSettingsType::FIELD_CANCEL_UNIT],
        ];
    }

    private function storedSchedule(): string
    {
        return (string) ConfigQuery::read(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '');
    }
}
