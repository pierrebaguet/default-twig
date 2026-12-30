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

namespace BackOfficeDefaultTwigBundle\Tests\Support\Coupon;

use Thelia\Condition\Implementation\ConditionAbstract;

final class NoteCondition extends ConditionAbstract
{
    public const string SERVICE_ID = 'module.condition.note';

    public const string FIELD = 'note';

    public function getServiceId(): string
    {
        return self::SERVICE_ID;
    }

    public function setValidatorsFromForm(array $operators, array $values): static
    {
        $this->operators = $operators;
        $this->values = $values;

        return $this;
    }

    public function isMatching(): bool
    {
        return true;
    }

    public function getName(): string
    {
        return 'Note of a module';
    }

    public function getToolTip(): string
    {
        return '';
    }

    public function getSummary(): string
    {
        return 'Note: '.($this->values[self::FIELD] ?? '');
    }

    public function drawBackOfficeInputs(): string
    {
        return '';
    }

    protected function generateInputs(): array
    {
        return [self::FIELD => ['availableOperators' => ['=='], 'value' => '']];
    }
}
