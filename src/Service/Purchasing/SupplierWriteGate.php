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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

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
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierAlreadyLinkedException;
use Thelia\Domain\Purchasing\Exception\SupplierHasOrdersException;
use Thelia\Domain\Purchasing\Exception\SupplierLinkNotFoundException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;

/**
 * Runs one write of the supplier screens: the right on the suppliers first, then the token, then
 * the write itself. A value the rules refuse is shown to the administrator, a failure is logged
 * and shown as an internal error, and either way the administrator lands back on the screen.
 */
final readonly class SupplierWriteGate
{
    /** AdminResources::SUPPLIER, spelled out so the theme still boots on a core without the suppliers. */
    public const RESOURCE = 'admin.supplier';

    public const GENERIC_FAILURE = 'The supplier could not be saved. Please try again.';

    public function __construct(
        private AdminAccessChecker $access,
        private AdminFormToken $token,
        private AdminFormErrorRenderer $errorRenderer,
        private AdminLogger $adminLogger,
        private AdminFlash $flash,
        private TranslatorInterface $translator,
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
        } catch (InvalidSupplierDataException|SupplierAlreadyLinkedException|SupplierNotFoundException|SupplierLinkNotFoundException|SupplierHasOrdersException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->refusalMessage($refusal));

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

    public function refusalMessage(\Throwable $refusal): string
    {
        return match (true) {
            $refusal instanceof SupplierNotFoundException => $this->translator->trans('This supplier does not exist.'),
            $refusal instanceof SupplierLinkNotFoundException => $this->translator->trans('This supplier link or combination does not exist.'),
            $refusal instanceof SupplierAlreadyLinkedException => $this->translator->trans('This supplier is already linked to this combination: change its line instead.'),
            $refusal instanceof SupplierHasOrdersException => $this->translator->trans('This supplier has orders and cannot be deleted. Deactivate it instead.'),
            1 === preg_match('/^The value is longer than (\d+) characters\.$/', $refusal->getMessage(), $length) => $this->translator->trans('The value is longer than %count% characters.', ['%count%' => $length[1]]),
            default => $this->translator->trans($refusal->getMessage()),
        };
    }

    private function refused(Request $request, string $redirectUrl, bool $keepInput): Response
    {
        return $keepInput ? $this->refusedSubmission->redisplay($request, $redirectUrl) : new RedirectResponse($redirectUrl);
    }
}
