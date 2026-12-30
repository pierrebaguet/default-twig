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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderNotSentException;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;

/**
 * Runs one write of the supplier order screens: the right on the supplier orders first, then the
 * token, then the write itself. A refusal of the rules is shown to the administrator, a failure
 * is logged and shown as an internal error, and either way the administrator lands back on the
 * screen. A request that asks for JSON (the live edits of the sheet) gets JSON back.
 */
final readonly class SupplierOrderWriteGate
{
    /** AdminResources::SUPPLIER_ORDER, spelled out so the theme still boots on a core without the supplier orders. */
    public const RESOURCE = 'admin.supplier-order';

    public const GENERIC_FAILURE = 'The supplier order could not be saved. Please try again.';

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
     * @param callable(): (string|array{0: string, 1: string}|array{0: string, 1: null, 2: array<string, mixed>}) $write returns the line of the admin log, with the address to land on when it is not the screen the action came from, and the data a JSON request gets back
     */
    public function run(Request $request, string $access, string $actionLabel, string $redirectUrl, ?int $resourceId, string $successMessage, callable $write, bool $keepInput = false): Response
    {
        $json = $this->wantsJson($request);

        if ($denied = $this->access->check(self::RESOURCE, [], $access)) {
            return $json ? new JsonResponse(['error' => $this->translator->trans("Sorry, you're not allowed to perform this action")], Response::HTTP_FORBIDDEN) : $denied;
        }

        $redirect = new RedirectResponse($redirectUrl);

        if (!$this->token->isValid($request)) {
            return $json ? new JsonResponse(['error' => $this->translator->trans('The form has expired, please try again.')], Response::HTTP_BAD_REQUEST) : $redirect;
        }

        try {
            $written = $write();
        } catch (SupplierOrderRefusedException|SupplierOrderNotSentException|InvalidSupplierOrderInputException $refusal) {
            if ($json) {
                return new JsonResponse(['error' => $this->refusalMessage($refusal)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->refusalMessage($refusal));

            // Goods received meanwhile: the quantities typed for the former state are not offered again.
            $stale = $refusal instanceof SupplierOrderRefusedException && SupplierOrderRefusedException::RECEPTION_CHANGED === $refusal->getReason();

            return $keepInput && !$stale ? $this->refusedSubmission->redisplay($request, $redirectUrl) : $redirect;
        } catch (\Throwable $failure) {
            if ($json) {
                $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->translator->trans(self::GENERIC_FAILURE), null, $failure);

                return new JsonResponse(['error' => $this->translator->trans(self::GENERIC_FAILURE)], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
            $this->errorRenderer->refuse($this->translator->trans($actionLabel), $this->translator->trans(self::GENERIC_FAILURE), null, $failure);

            return $keepInput ? $this->refusedSubmission->redisplay($request, $redirectUrl) : $redirect;
        }

        $logLine = \is_array($written) ? $written[0] : $written;
        $landing = \is_array($written) ? ($written[1] ?? null) : null;
        $data = \is_array($written) ? ($written[2] ?? []) : [];

        $this->adminLogger->log(self::RESOURCE, $access, $logLine, $resourceId);

        if ($json) {
            return new JsonResponse(['ok' => true] + $data);
        }

        $this->flash->add($request, 'success', $this->translator->trans($successMessage));

        return null === $landing ? $redirect : new RedirectResponse($landing);
    }

    public function wantsJson(Request $request): bool
    {
        return \in_array('application/json', $request->getAcceptableContentTypes(), true);
    }

    public function refusalMessage(\Throwable $refusal): string
    {
        if ($refusal instanceof SupplierOrderNotSentException) {
            return match ($refusal->getReason()) {
                SupplierOrderNotSentException::NO_ADDRESS => $this->translator->trans('The supplier has no order e-mail address. Fill it in on its sheet, or mark the order as sent.'),
                SupplierOrderNotSentException::NO_SHOP_ADDRESS => $this->translator->trans('The shop has no e-mail address to send from. Fill it in the shop settings.'),
                SupplierOrderNotSentException::INVALID_ADDRESS => $this->translator->trans('The order e-mail address of the supplier is not valid.'),
                SupplierOrderNotSentException::DOCUMENT_NOT_RENDERED => $this->translator->trans('The purchase order could not be produced. Nothing was sent.'),
                default => $this->translator->trans('The e-mail could not be sent. The order was not changed: try again, or mark it as sent.'),
            };
        }

        if ($refusal instanceof InvalidSupplierOrderInputException) {
            return match ($refusal->getReason()) {
                InvalidSupplierOrderInputException::RECEPTION_NOT_LAST => $this->translator->trans('This reception is no longer the last one: reload the page.'),
                InvalidSupplierOrderInputException::INVALID_DATE => $this->translator->trans('This is not a valid date.'),
                InvalidSupplierOrderInputException::INVALID_NUMBER => $this->translator->trans('This is not a valid number.'),
                InvalidSupplierOrderInputException::EXPECTED_DATE_REMOVAL => $this->translator->trans('The expected date cannot be removed: enter another one.'),
                default => $this->translator->trans($refusal->getMessage()),
            };
        }

        if ($refusal instanceof SupplierOrderRefusedException) {
            return match ($refusal->getReason()) {
                SupplierOrderRefusedException::NOT_FOUND => $this->translator->trans('This supplier order does not exist.'),
                SupplierOrderRefusedException::SUPPLIER_NOT_FOUND => $this->translator->trans('This supplier does not exist.'),
                SupplierOrderRefusedException::TRANSITION_REFUSED => $this->translator->trans('The order cannot go to this state from where it stands.'),
                SupplierOrderRefusedException::NOT_EDITABLE => $this->translator->trans('The order can no longer be changed in this state.'),
                SupplierOrderRefusedException::LINE_NOT_FOUND => $this->translator->trans('This line does not belong to the order.'),
                SupplierOrderRefusedException::SALE_ELEMENT_NOT_FOUND => $this->translator->trans('This article does not exist.'),
                SupplierOrderRefusedException::INVALID_QUANTITY => $this->translator->trans('The quantity must be a number above zero.'),
                SupplierOrderRefusedException::INVALID_PRICE => $this->translator->trans('The price must be a positive number.'),
                SupplierOrderRefusedException::LINE_RECEIVED => $this->translator->trans('Goods of this line were already received: it cannot go under what came in or be removed.'),
                SupplierOrderRefusedException::NOTHING_TO_RECEIVE => $this->translator->trans('Nothing to receive: fill in at least one quantity.'),
                SupplierOrderRefusedException::SALE_ELEMENT_DELETED => $this->translator->trans('The article of this line was deleted: it cannot be received, close the order instead.'),
                SupplierOrderRefusedException::NO_RECEPTION => $this->translator->trans('There is no reception to cancel.'),
                SupplierOrderRefusedException::EMPTY_ORDER => $this->translator->trans('The order has no line yet.'),
                SupplierOrderRefusedException::RECEPTION_CHANGED => $this->translator->trans('Goods of this order were received meanwhile: nothing was received. Check what is still expected and enter it again.'),
                SupplierOrderRefusedException::ALREADY_SENT => $this->translator->trans('This order was already sent and has not changed since: it was not sent again.'),
                SupplierOrderRefusedException::NOT_ORDERED_FROM => $this->translator->trans('This article cannot be ordered from this supplier.'),
                SupplierOrderRefusedException::BUNDLE_NOT_ORDERED => $this->translator->trans('A bundle is not ordered from a supplier: order its components.'),
                default => $this->translator->trans($refusal->getMessage()),
            };
        }

        return $this->translator->trans($refusal->getMessage());
    }
}
