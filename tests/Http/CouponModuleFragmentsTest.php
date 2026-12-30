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

namespace BackOfficeDefaultTwigBundle\Tests\Http;

use BackOfficeDefaultTwigBundle\Service\Coupon\CouponConditionsRenderer;
use BackOfficeDefaultTwigBundle\Service\Coupon\CouponInputsRenderer;
use BackOfficeDefaultTwigBundle\Service\Coupon\Extension\CouponConditionFragmentInterface;
use BackOfficeDefaultTwigBundle\Service\Coupon\Extension\CouponTypeFragmentInterface;
use Thelia\Condition\Implementation\ConditionInterface;
use Thelia\Condition\Implementation\MatchForXArticles;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Test\WebIntegrationTestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

/**
 * A module draws the fields of its own coupon type and condition through a tagged service: the
 * fragments of the core keep their place, and the fixed amount field and the "not supported" notice
 * stay what the screen shows when no module speaks for a type or a condition.
 */
final class CouponModuleFragmentsTest extends WebIntegrationTestCase
{
    private const TYPE_ID = 'module.coupon.two_fields';

    public function testAModuleTypeIsDrawnByItsOwnTemplateWithItsOwnVariables(): void
    {
        $manager = null;
        $posted = [];
        $fragment = new class implements CouponTypeFragmentInterface {
            public ?CouponInterface $seenManager = null;
            /** @var array<string, mixed> */
            public array $seenPosted = [];

            public function supports(string $serviceId): bool
            {
                return $serviceId === 'module.coupon.two_fields';
            }

            public function template(): string
            {
                return 'module-coupon-type.html.twig';
            }

            public function parameters(?CouponInterface $manager, array $postedEffects): array
            {
                $this->seenManager = $manager;
                $this->seenPosted = $postedEffects;

                return ['module_value' => (string) ($postedEffects['label'] ?? 'stored')];
            }
        };

        $html = $this->inputsRenderer([$fragment])->renderForServiceId(self::TYPE_ID, null, ['label' => 'typed']);

        self::assertSame('<input name="coupon_specific[label]" value="typed">'.self::TYPE_ID, $html);
        self::assertStringNotContainsString('coupon_specific[amount]', $html, 'The fixed amount field is the fallback, not what a module type gets.');
        self::assertSame(['label' => 'typed'], $fragment->seenPosted, 'The module sees what a refused save posted.');
        self::assertNull($manager);
        self::assertNull($fragment->seenManager);
    }

    public function testATypeNoModuleSpeaksForKeepsTheFixedAmountField(): void
    {
        $fragment = new class implements CouponTypeFragmentInterface {
            public function supports(string $serviceId): bool
            {
                return false;
            }

            public function template(): string
            {
                throw new \LogicException('Not asked: it supports nothing.');
            }

            public function parameters(?CouponInterface $manager, array $postedEffects): array
            {
                return [];
            }
        };

        $html = $this->inputsRenderer([$fragment], realTwig: true)->renderForServiceId('some.unknown.type', null);

        self::assertStringContainsString('coupon_specific[amount]', $html);
    }

    public function testACoreTypeIsNeverAskedToTheModules(): void
    {
        $asked = [];
        $fragment = new class($asked) implements CouponTypeFragmentInterface {
            /** @param list<string> $asked */
            public function __construct(public array &$asked)
            {
            }

            public function supports(string $serviceId): bool
            {
                $this->asked[] = $serviceId;

                return true;
            }

            public function template(): string
            {
                throw new \LogicException('The core type has its own template.');
            }

            public function parameters(?CouponInterface $manager, array $postedEffects): array
            {
                return [];
            }
        };

        $html = $this->inputsRenderer([$fragment], realTwig: true)->renderForServiceId('thelia.coupon.type.remove_x_percent', null);

        self::assertStringContainsString('coupon_specific[percentage]', $html);
        self::assertSame([], $asked);
    }

    public function testAModuleConditionIsDrawnByItsOwnTemplateAndAnUnknownOneIsStillNoticed(): void
    {
        $condition = $this->getService(MatchForXArticles::class);
        self::assertInstanceOf(ConditionInterface::class, $condition);

        $moduleCondition = new class($condition) implements CouponConditionFragmentInterface {
            public function __construct(private readonly ConditionInterface $condition)
            {
            }

            public function supports(ConditionInterface $condition): bool
            {
                return $condition === $this->condition;
            }

            public function template(): string
            {
                return 'module-condition.html.twig';
            }

            public function parameters(ConditionInterface $condition): array
            {
                return ['module_note' => 'from the module'];
            }
        };

        // MatchForXArticles is a core condition: asked of the modules only when the core cannot draw it.
        $core = $this->conditionsRenderer([$moduleCondition])->renderExistingInputs($condition, 0);
        self::assertStringContainsString('name="quantity[operator]"', $core, 'A condition of the core keeps its own fragment.');
        self::assertStringNotContainsString('from the module', $core);

        $unknown = new class($this->getService('thelia.facade')) extends \Thelia\Condition\Implementation\ConditionAbstract {
            public function getServiceId(): string
            {
                return 'module.condition.unknown';
            }

            public function setValidatorsFromForm(array $operators, array $values): static
            {
                return $this;
            }

            public function isMatching(): bool
            {
                return true;
            }

            public function getName(): string
            {
                return 'Unknown';
            }

            public function getToolTip(): string
            {
                return '';
            }

            public function getSummary(): string
            {
                return '';
            }

            public function drawBackOfficeInputs(): string
            {
                return '';
            }

            protected function generateInputs(): array
            {
                return [];
            }
        };

        $notice = $this->conditionsRenderer([$moduleCondition])->renderExistingInputs($unknown, 0);
        self::assertStringContainsString('does not support this condition type', strip_tags($notice), 'No module speaks for it: the notice stays.');

        $drawn = $this->conditionsRenderer([new class implements CouponConditionFragmentInterface {
            public function supports(ConditionInterface $condition): bool
            {
                return $condition->getServiceId() === 'module.condition.unknown';
            }

            public function template(): string
            {
                return 'module-condition.html.twig';
            }

            public function parameters(ConditionInterface $condition): array
            {
                return ['module_note' => 'from the module'];
            }
        }])->renderExistingInputs($unknown, 3);

        self::assertStringContainsString('<input name="module" value="from the module">', $drawn);
        self::assertStringContainsString('name="conditionIndex" type="hidden" value="3"', $drawn, 'The index of the condition rides along, so an edit replaces it instead of adding a doublon.');
        self::assertStringContainsString('value="module.condition.unknown"', $drawn);
    }

    public function testNoCoreConditionIsHandedToAModuleThatClaimsThemAll(): void
    {
        $greedy = new class implements CouponConditionFragmentInterface {
            public function supports(ConditionInterface $condition): bool
            {
                return true;
            }

            public function template(): string
            {
                return 'module-condition.html.twig';
            }

            public function parameters(ConditionInterface $condition): array
            {
                return ['module_note' => 'from the module'];
            }
        };
        $renderer = $this->conditionsRenderer([$greedy]);

        foreach ([
            'cart_contains_categories',
            'cart_contains_products',
            'for_some_customer_groups',
            'for_some_customers',
            'match_billing_countries',
            'match_delivery_countries',
            'match_delivery_modules',
            'match_for_everyone',
            'match_for_total_amount',
            'match_for_x_articles',
            'match_for_x_articles_include_quantity',
            'start_date',
        ] as $code) {
            $condition = $this->getService('thelia.condition.'.$code);
            self::assertInstanceOf(ConditionInterface::class, $condition);

            self::assertStringNotContainsString('from the module', $renderer->renderExistingInputs($condition, 0), $code);
        }
    }

    /** @param list<CouponTypeFragmentInterface> $fragments */
    private function inputsRenderer(array $fragments, bool $realTwig = false): CouponInputsRenderer
    {
        return $this->build(CouponInputsRenderer::class, $fragments, $realTwig);
    }

    /** @param list<CouponConditionFragmentInterface> $fragments */
    private function conditionsRenderer(array $fragments): CouponConditionsRenderer
    {
        return $this->build(CouponConditionsRenderer::class, $fragments, true);
    }

    /**
     * The renderer wired like the container does, with the fragments handed in, to look at one choice
     * at a time. CouponModuleWiringTest covers the fragments the container collects.
     *
     * @param class-string $class
     * @param list<object> $fragments
     */
    private function build(string $class, array $fragments, bool $realTwig): object
    {
        $twig = $this->getService(Environment::class);
        if (!$realTwig) {
            $twig = new Environment(new ArrayLoader([
                'module-coupon-type.html.twig' => '<input name="coupon_specific[label]" value="{{ module_value }}">{{ service_id }}',
            ]));
        } else {
            $this->addModuleTemplates($twig);
        }

        $arguments = [];
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            $arguments[] = match (true) {
                $name === Environment::class => $twig,
                $name === 'iterable' => $fragments,
                default => $this->resolve($parameter),
            };
        }

        return new $class(...$arguments);
    }

    private function resolve(\ReflectionParameter $parameter): mixed
    {
        foreach ($parameter->getAttributes(\Symfony\Component\DependencyInjection\Attribute\Autowire::class) as $attribute) {
            $service = $attribute->newInstance()->value;

            return $this->getService($service instanceof \Symfony\Component\DependencyInjection\Reference ? (string) $service : (string) ($attribute->getArguments()['service'] ?? $service));
        }

        return $this->getService($parameter->getType()->getName());
    }

    private function addModuleTemplates(Environment $twig): void
    {
        $loader = $twig->getLoader();
        $templates = new ArrayLoader([
            'module-condition.html.twig' => '<input name="module" value="{{ module_note }}">',
        ]);
        if ($loader instanceof ChainLoader) {
            $loader->addLoader($templates);

            return;
        }

        $twig->setLoader(new ChainLoader([$templates, $loader]));
    }
}
