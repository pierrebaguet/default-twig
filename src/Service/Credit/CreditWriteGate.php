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

namespace BackOfficeDefaultTwigBundle\Service\Credit;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormToken;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Admin\RefusedSubmission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Credit\Exception\CreditException;

/**
 * Runs one write of the credit screens (trade terms, account, settlements): the right on the
 * credit resource first, the verb of the write included (reading is not enough to write), then the
 * anti-replay token, then the write itself. A refusal of the rules is shown to the administrator, a
 * failure is logged and shown as an internal error, and either way the administrator lands back on
 * the screen. A write that went through is entered in the administration log with its author.
 */
final readonly class CreditWriteGate
{
    public const RESOURCE = AdminResources::CUSTOMER_CREDIT;
    public const GENERIC_FAILURE = 'The change could not be saved. Please try again.';

    public function __construct(
        private AdminAccessChecker $access,
        private AdminFormToken $token,
        private AdminFormErrorRenderer $errorRenderer,
        private AdminLogger $adminLogger,
        private AdminFlash $flash,
        private TranslatorInterface $translator,
        private CreditRefusal $refusal,
        private RefusedSubmission $refusedSubmission,
    ) {
    }

    /**
     * @param bool $keepInput on a refusal, shows the screen again with what was typed and a 422 instead of redirecting to it
     * @param callable(): (string|array{0: string, 1: string}) $write returns the line of the admin log, with the address to land on when it is not the screen the action came from
     */
    public function run(Request $request, string $access, string $actionLabel, string $redirectUrl, ?int $resourceId, string $successMessage, callable $write, bool $keepInput = false): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], $access)) {
            return $denied;
        }

        $redirect = new RedirectResponse($redirectUrl);
        if (!$this->token->isValid($request)) {
            return $redirect;
        }

        try {
            $written = $write();
        } catch (CreditRefusedException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $refusal->getMessage());

            return null === $refusal->redirectUrl ? $this->refused($request, $redirectUrl, $keepInput) : new RedirectResponse($refusal->redirectUrl);
        } catch (CreditException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->refusal->messageOf($refusal));

            return $this->refused($request, $redirectUrl, $keepInput);
        } catch (\Throwable $failure) {
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->translator->trans(self::GENERIC_FAILURE), null, $failure);

            return $this->refused($request, $redirectUrl, $keepInput);
        }

        [$logLine, $landing] = \is_array($written) ? $written : [$written, null];
        $this->adminLogger->log(self::RESOURCE, $access, $logLine, $resourceId);
        $this->flash->add($request, 'success', $this->translator->trans($successMessage));

        return null === $landing ? $redirect : new RedirectResponse($landing);
    }

    private function refused(Request $request, string $redirectUrl, bool $keepInput): Response
    {
        return $keepInput ? $this->refusedSubmission->redisplay($request, $redirectUrl) : new RedirectResponse($redirectUrl);
    }
}
