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

use BackOfficeDefaultTwigBundle\Service\Listing\LinkCell;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\TradeTerms\PaymentDelayStart;

final readonly class TradeTermsListPresenter
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private CreditMoney $money,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $sets the rows of TradeTermsRepository::search()
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $sets, string $locale): array
    {
        $rows = [];
        foreach ($sets as $set) {
            $id = (int) $set['id'];
            $rows[] = [
                'id' => $id,
                'code' => (string) $set['code'],
                'code_html' => LinkCell::html($this->urls->generate('admin.trade_terms.view', ['trade_terms_id' => $id]), (string) $set['code']),
                'title' => '' === $set['title'] ? '-' : (string) $set['title'],
                'delay' => $this->translator->trans('%days% days', ['%days%' => (int) $set['delay']]),
                'start' => PaymentDelayStart::EndOfMonth->value === $set['start'] ? $this->translator->trans('End of month') : $this->translator->trans('Invoice date'),
                'limit' => null === $set['limit'] ? $this->translator->trans('No credit') : $this->money->format((string) $set['limit'], $locale),
                'priority' => (int) $set['priority'],
                'assignments' => (int) $set['assignments'],
                'active' => $set['active'] ? 'active' : 'inactive',
                'active_label' => $set['active'] ? $this->translator->trans('Active') : $this->translator->trans('Inactive'),
                '_actions' => [
                    new RowAction(
                        kind: 'edit',
                        label: $this->translator->trans('Edit'),
                        href: $this->urls->generate('admin.trade_terms.view', ['trade_terms_id' => $id]),
                        grantedAttribute: AccessManager::VIEW,
                        grantedSubject: CreditWriteGate::RESOURCE,
                    ),
                    new RowAction(
                        kind: 'delete',
                        label: $this->translator->trans('Delete'),
                        modalTarget: '#trade-terms-delete-modal',
                        grantedAttribute: AccessManager::DELETE,
                        grantedSubject: CreditWriteGate::RESOURCE,
                        dataAttributes: ['trade-terms-id' => $id, 'trade-terms-label' => (string) $set['code']],
                    ),
                ],
            ];
        }

        return $rows;
    }
}
