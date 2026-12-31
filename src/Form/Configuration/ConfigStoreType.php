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

use BackOfficeDefaultTwigBundle\Service\Configuration\OneStopShopContext;
use BackOfficeDefaultTwigBundle\Service\Configuration\VisitorCountryContext;
use BackOfficeDefaultTwigBundle\Service\Dashboard\DashboardStatsProvider;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\SharedCache\SharedCacheMode;
use Thelia\Core\SharedCache\SharedCachePolicy;
use Thelia\Domain\Catalog\Stock\StockReservationScope;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Checkout\Enum\GuestCheckoutMode;
use Thelia\Domain\Legal\CompanyIdentifier;
use Thelia\Domain\Localization\Service\EuropeanUnionCountries;
use Thelia\Domain\Localization\VisitorCountry\VisitorCountryMode;
use Thelia\Domain\Localization\VisitorCountry\VisitorCountrySource;
use Thelia\Domain\Media\Video\VideoProvider;
use Thelia\Domain\Pricing\PriceVisibility\PriceDisplayMode;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopThreshold;
use Thelia\Model\CountryQuery;

final class ConfigStoreType extends AbstractType
{
    /**
     * Image types accepted as the store logo or banner. An SVG is stripped of its
     * active content before it is stored (see ConfigStoreController).
     */
    public const STORE_IMAGE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml'];

    /**
     * Characters stripped from each company identifier before it is validated and stored,
     * so that a number copied from an official document is accepted as typed.
     *
     * @var array<string, string>
     */
    private const IDENTIFIER_SEPARATORS = [
        'store_siret' => '/[\s.]/',
        'store_vat_intracom' => '/\s/',
        'store_ape_code' => '/[\s.-]/',
        'store_eori' => '/\s/',
    ];

    private const UPPERCASED_IDENTIFIERS = [
        'store_vat_intracom',
        'store_ape_code',
        'store_eori',
    ];

    private const BOOLEAN_FIELDS = [
        'store_vat_exempt',
        'store_registration_exempt',
        'admin_two_factor_required',
        'order_shipped_email_enabled',
        StockSettings::RESERVATION_ENABLED,
    ];

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('store_name', TextType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Store name'),
                'attr' => ['placeholder' => $this->translator->trans('Used in your store front')],
            ])
            ->add('store_description', TextareaType::class, [
                'required' => false,
                'label' => $this->translator->trans('Store description'),
            ])
            ->add('store_siret', TextType::class, [
                'required' => false,
                'constraints' => [new Callback($this->checkSiret(...))],
                'label' => $this->translator->trans('SIRET number'),
                'help' => $this->translator->trans('14 digits, including the 9 digits of the SIREN number.'),
            ])
            ->add('store_vat_intracom', TextType::class, [
                'required' => false,
                'constraints' => [new Regex(
                    pattern: '/^[A-Z]{2}[0-9A-Z]{2,13}$/',
                    message: $this->translator->trans('The intra-community VAT number must start with a two letter country code followed by 2 to 13 alphanumeric characters.'),
                )],
                'label' => $this->translator->trans('Intra-community VAT number'),
                'help' => $this->translator->trans('Country code followed by the national number, without spaces.'),
            ])
            ->add('store_ape_code', TextType::class, [
                'required' => false,
                'constraints' => [new Regex(
                    pattern: '/^[0-9]{4}[A-Z]$/',
                    message: $this->translator->trans('The APE code must contain 4 digits followed by one letter.'),
                )],
                'label' => $this->translator->trans('APE / NAF code'),
                'help' => $this->translator->trans('Business activity code, 4 digits and one letter.'),
            ])
            ->add('store_eori', TextType::class, [
                'required' => false,
                'constraints' => [new Regex(
                    pattern: '/^[A-Z]{2}[0-9A-Z]{1,15}$/',
                    message: $this->translator->trans('The EORI number must start with a two letter country code followed by up to 15 alphanumeric characters.'),
                )],
                'label' => $this->translator->trans('EORI number'),
                'help' => $this->translator->trans('Required only for customs operations outside the European Union.'),
            ])
            ->add('store_vat_exempt', CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('VAT exemption (article 293 B of the French tax code)'),
                'help' => $this->translator->trans('Prints the VAT exemption notice on invoices and disables the intra-community VAT number.'),
            ])
            ->add('vat_exemption_mode', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Intra-community VAT exemption'),
                'help' => $this->translator->trans('Requires a verification module: without one no address is ever verified, so no order is ever exempted.'),
                'choices' => [
                    $this->translator->trans('Disabled — every order is taxed') => VatExemptionMode::DISABLED->value,
                    $this->translator->trans('Exempt an order billed to a verified VAT number in another member state') => VatExemptionMode::VERIFIED_VAT_NUMBER->value,
                ],
                'placeholder' => false,
            ])
            ->add('store_registration_exempt', CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Exempt from trade register registration (RCS and RM)'),
                'help' => $this->translator->trans('Prints the registration exemption notice on invoices.'),
            ])
            ->add('admin_two_factor_required', CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Require two-step verification for every administrator'),
                'help' => $this->translator->trans('An administrator without it is sent to its activation right after signing in, and the admin API gives such an account no token.'),
            ])
            ->add('store_legal_mentions', TextareaType::class, [
                'required' => false,
                'constraints' => [new Length(max: 500)],
                'label' => $this->translator->trans('Additional legal notice'),
                'help' => $this->translator->trans('Printed as is at the bottom of invoices and delivery notes.'),
            ])
            ->add('store_email', TextType::class, [
                'constraints' => [new NotBlank(), new Email()],
                'label' => $this->translator->trans('Store email address'),
                'help' => $this->translator->trans('This is the contact email address, and the sender email of all e-mails sent by your store.'),
            ])
            ->add('store_notification_emails', TextType::class, [
                'constraints' => [new NotBlank(), new Callback($this->checkEmailList(...))],
                'label' => $this->translator->trans('Email addresses of notification recipients'),
                'help' => $this->translator->trans('A comma separated list of email addresses.'),
            ])
            ->add('order_shipped_email_enabled', CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Send the customer an email when their order is shipped'),
                'help' => $this->translator->trans('Sent when an order enters the "Sent" status, with the carrier, the tracking number and the tracking link. Turn it off when the customer is notified another way.'),
            ])
            ->add('store_phone', TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Phone'),
            ])
            ->add('store_fax', TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Fax'),
            ])
            ->add('store_address1', TextType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Street Address'),
            ])
            ->add('store_address2', TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Additional address line'),
            ])
            ->add('store_address3', TextType::class, [
                'required' => false,
                'label' => $this->translator->trans('Additional address line'),
            ])
            ->add('store_zipcode', TextType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Zip code'),
            ])
            ->add('store_city', TextType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('City'),
            ])
            ->add('store_country', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Country'),
                'choices' => $options['country_choices'],
                // An empty choice: without a saved country, the first of the list would be selected silently and saved with the page.
                'placeholder' => $this->translator->trans('Choose a country'),
            ])
            ->add('guest_checkout_mode', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Guest checkout'),
                'help' => $this->translator->trans('How far a visitor can go without creating an account.'),
                'choices' => [
                    $this->translator->trans('Disabled — an account is always required to order') => GuestCheckoutMode::Disabled->value,
                    $this->translator->trans('Enabled — any cart may be ordered without an account') => GuestCheckoutMode::Enabled->value,
                    $this->translator->trans('Enabled, except for products that require an account') => GuestCheckoutMode::EnabledUnlessProductForbids->value,
                ],
                'placeholder' => false,
            ])
            ->add('price_display_mode', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Display of the prices'),
                'help' => $this->translator->trans('The default of the shop: a product can override it on its own sheet. A shop that hides its prices to visitors should also review its shared cache.'),
                'choices' => [
                    $this->translator->trans('Visible — every visitor sees the prices and may buy') => PriceDisplayMode::Visible->value,
                    $this->translator->trans('Identified customers only — a visitor sees no price and is asked to sign in') => PriceDisplayMode::LoggedIn->value,
                    $this->translator->trans('On request — nobody sees a price, a price request is offered instead') => PriceDisplayMode::OnRequest->value,
                ],
                'placeholder' => false,
            ])
            ->add('shared_cache_mode', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Shared cache of the public pages'),
                'help' => $this->translator->trans('Lets a proxy in front of the shop keep the pages of anonymous visitors. It needs a proxy configured to purge on catalogue changes.'),
                'choices' => [
                    $this->translator->trans('Disabled — no page is announced as shareable') => SharedCacheMode::DISABLED->value,
                    $this->translator->trans('Announce — pages state how long a shared cache may keep them, cookies untouched') => SharedCacheMode::ANNOUNCE->value,
                    $this->translator->trans('Enabled — also remove the cookies of an anonymous page so a proxy can keep it') => SharedCacheMode::ENABLED->value,
                ],
                'placeholder' => false,
            ])
            ->add('shared_cache_ttl', IntegerType::class, [
                'constraints' => [new NotBlank(), new Range(min: 1, max: SharedCachePolicy::MAX_TTL)],
                'label' => $this->translator->trans('Shared cache lifetime (seconds)'),
                'help' => $this->translator->trans('How long a shared cache may keep a public page. An invalid value falls back to 300 seconds.'),
            ])
            ->add(StockSettings::RESERVATION_ENABLED, CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Reserve the stock of a cart'),
                'help' => $this->translator->trans('The quantity a customer is about to order is held for them, so that nobody else can take the last items meanwhile.'),
            ])
            ->add(StockSettings::RESERVATION_SCOPE, ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('The reservation starts'),
                'choices' => [
                    $this->translator->trans('When the customer enters the checkout') => StockReservationScope::Checkout->value,
                    $this->translator->trans('As soon as an item is added to the cart') => StockReservationScope::Cart->value,
                ],
                'placeholder' => false,
            ])
            ->add(StockSettings::RESERVATION_DURATION, IntegerType::class, [
                'constraints' => [new NotBlank(), new Range(min: 1, max: 100000)],
                'label' => $this->translator->trans('Reservation duration (minutes)'),
                'help' => $this->translator->trans('Extended at each step of the checkout. A reservation that has run out is never counted.'),
            ])
            ->add(StockSettings::LOW_STOCK_THRESHOLD, NumberType::class, [
                'constraints' => [new NotBlank(), new Range(min: 0, max: 1000000)],
                'html5' => true,
                'label' => $this->translator->trans('Low stock threshold'),
                'help' => $this->translator->trans('A product whose stock falls to this quantity or below is reported as low. A combination can set its own threshold.'),
            ])
            ->add(DashboardStatsProvider::LOW_STOCK_LIMIT_VARIABLE, IntegerType::class, [
                'constraints' => [new NotBlank(), new Range(min: 0, max: DashboardStatsProvider::MAX_LOW_STOCK_LIMIT)],
                'label' => $this->translator->trans('Rows of the low stock panel'),
                'help' => $this->translator->trans('How many products the low stock panel of the dashboard lists, from 0 to 100.'),
            ])
            ->add('video_providers', ChoiceType::class, [
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'label' => $this->translator->trans('Video platforms'),
                'help' => $this->translator->trans('The platforms a product video address may come from. An address from a platform left unticked is refused.'),
                'choices' => self::videoProviderChoices(),
            ])
            ->add('favicon_file', FileType::class, [
                'required' => false,
                'constraints' => [new Image(mimeTypes: ['image/png', 'image/x-icon', 'image/vnd.microsoft.icon'])],
                'label' => $this->translator->trans('Favicon image'),
                'help' => $this->translator->trans('Icon of the website. Only PNG and ICO files are allowed.'),
            ])
            ->add('logo_file', FileType::class, [
                'required' => false,
                'constraints' => [new Image(mimeTypes: self::STORE_IMAGE_MIME_TYPES)],
                'label' => $this->translator->trans('Store logo'),
            ])
            ->add('banner_file', FileType::class, [
                'required' => false,
                'constraints' => [new Image(mimeTypes: self::STORE_IMAGE_MIME_TYPES)],
                'label' => $this->translator->trans('Banner'),
                'help' => $this->translator->trans('Banner of the website. Used in e-mails sent to customers.'),
            ]);

        if (VisitorCountryContext::coreHasVisitorCountry()) {
            $this->addVisitorCountryFields($builder);
        }

        if (OneStopShopContext::coreHasOneStopShop()) {
            $builder
                ->add(VatRegime::CONFIG_KEY, ChoiceType::class, [
                    'constraints' => [new NotBlank()],
                    'label' => $this->translator->trans('VAT regime for consumers of other member states'),
                    'help' => $this->translator->trans('Choose the regime you declared to your tax office. Thelia declares nothing for you: this choice only changes the VAT of the next orders. Under the one-stop shop, give each member state a tax in your tax rules.'),
                    'choices' => [
                        $this->translator->trans('Per country tax rules — the taxes of the delivery country in your tax rules') => VatRegime::PER_COUNTRY_RULES->value,
                        $this->translator->trans('National — the VAT of the shop country, below the yearly threshold') => VatRegime::NATIONAL->value,
                        $this->translator->trans('One-stop shop (OSS) — the VAT of the consumer country') => VatRegime::ONE_STOP_SHOP->value,
                    ],
                    'placeholder' => false,
                ])
                ->add(OneStopShopThreshold::CONFIG_KEY, NumberType::class, [
                    'constraints' => [new NotBlank(), new Range(min: 1)],
                    'label' => $this->translator->trans('Yearly threshold of the sales to consumers of other member states, excluding VAT'),
                    'help' => $this->translator->trans('The one-stop shop screen warns when the sales of the year approach it and when they cross it. Crossing it changes no VAT by itself.'),
                    'scale' => 2,
                    'html5' => true,
                ]);
        }

        // The model data of every company identifier is the string stored in the config table:
        // normalizing here, and not in the controller, lets the constraints above run on the
        // normalized value, so that "fr 40 303 265 045" is accepted and stored as "FR40303265045".
        foreach (self::IDENTIFIER_SEPARATORS as $field => $separators) {
            $uppercase = \in_array($field, self::UPPERCASED_IDENTIFIERS, true);

            $builder->get($field)->addModelTransformer(new CallbackTransformer(
                static fn (mixed $value): string => \is_string($value) ? $value : '',
                static fn (mixed $value): string => self::normalizeIdentifier($value, $separators, $uppercase),
            ));
        }

        // The platform list is stored as the CSV the resolver reads; the transformer
        // keeps the form working on the list of codes the checkboxes produce.
        $builder->get('video_providers')->addModelTransformer(new CallbackTransformer(
            static fn (mixed $value): array => self::splitProviders($value),
            static fn (mixed $value): string => \is_array($value) ? implode(',', $value) : '',
        ));

        // Without this, an unchecked box would reach ConfigQuery::write() as an empty string.
        foreach (self::BOOLEAN_FIELDS as $field) {
            $builder->get($field)->addModelTransformer(new CallbackTransformer(
                static fn (mixed $value): bool => '1' === $value,
                static fn (mixed $value): string => true === $value ? '1' : '0',
            ));
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired('country_choices')
            ->setAllowedTypes('country_choices', 'array')
            ->setDefaults([
                'csrf_token_id' => 'admin.config-store',
                'constraints' => [
                    new Callback($this->checkVatExemption(...)),
                    new Callback($this->checkVatRegime(...)),
                    new Callback($this->checkVisitorCountry(...)),
                ],
            ]);
    }

    /**
     * Only called on a core that carries the visitor country detection.
     */
    private function addVisitorCountryFields(FormBuilderInterface $builder): void
    {
        $builder
            ->add('visitor_country_mode', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Visitor country detection'),
                'help' => $this->translator->trans('Detects the country of an anonymous visitor to suggest or apply it. A signed-in customer keeps the country of their address.'),
                'choices' => [
                    $this->translator->trans('Off: every visitor sees the shop\'s default country') => VisitorCountryMode::Off->value,
                    $this->translator->trans('Suggest: offer the detected country in a banner') => VisitorCountryMode::Suggest->value,
                    $this->translator->trans('Apply: show prices in the detected country') => VisitorCountryMode::Apply->value,
                ],
                'placeholder' => false,
            ])
            ->add('visitor_country_source', ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Detection source'),
                'choices' => [
                    $this->translator->trans('Header set by the CDN or the proxy') => VisitorCountrySource::Header->value,
                    $this->translator->trans('IP database (MaxMind .mmdb file)') => VisitorCountrySource::IpDatabase->value,
                ],
                'placeholder' => false,
            ])
            ->add('visitor_country_header', TextType::class, [
                'required' => false,
                'constraints' => [
                    new Length(max: 64),
                    new Regex(
                        pattern: '/^[A-Za-z0-9-]{1,64}$/',
                        message: $this->translator->trans('A header name only contains letters, digits and hyphens.'),
                    ),
                ],
                'label' => $this->translator->trans('Country header'),
                'help' => $this->translator->trans('The proxy must rewrite this header on every request, otherwise a visitor can send it himself. It only drives what is displayed, never an order.'),
                'attr' => ['list' => VisitorCountryContext::HEADER_DATALIST_ID, 'autocomplete' => 'off'],
            ])
            ->add('visitor_country_database', TextType::class, [
                'required' => false,
                'constraints' => [
                    new Length(max: 128),
                    new Regex(
                        pattern: '/^[A-Za-z0-9._-]{1,128}$/',
                        message: $this->translator->trans('A file name only contains letters, digits, dots, hyphens and underscores.'),
                    ),
                    new Callback($this->checkDatabaseFileName(...)),
                ],
                'label' => $this->translator->trans('IP database file'),
                'help' => $this->translator->trans('Name of a country-level .mmdb file put in the local/geoip directory. It needs the maxmind-db/reader library, and keeping the file up to date is up to the merchant.'),
            ]);
    }

    public function checkDatabaseFileName(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_string($value) || !str_contains($value, '..')) {
            return;
        }

        $context
            ->buildViolation($this->translator->trans('A file name cannot contain two consecutive dots.'))
            ->addViolation();
    }

    public function checkVisitorCountry(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value) || !\array_key_exists('visitor_country_mode', $value)) {
            return;
        }

        $source = $value['visitor_country_source'] ?? null;

        if (
            VisitorCountrySource::Header->value === $source
            && VisitorCountryMode::Off->value !== ($value['visitor_country_mode'] ?? null)
            && '' === trim((string) ($value['visitor_country_header'] ?? ''))
        ) {
            $context
                ->buildViolation($this->translator->trans('Give the name of the header that carries the country.'))
                ->atPath('children[visitor_country_header]')
                ->addViolation();
        }

        if (
            VisitorCountrySource::IpDatabase->value === $source
            && VisitorCountryMode::Off->value !== ($value['visitor_country_mode'] ?? null)
            && '' === trim((string) ($value['visitor_country_database'] ?? ''))
        ) {
            $context
                ->buildViolation($this->translator->trans('Give the name of the IP database file.'))
                ->atPath('children[visitor_country_database]')
                ->addViolation();
        }
    }

    public function checkEmailList(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_string($value) || $value === '') {
            return;
        }

        $emailValidator = new Email();
        foreach (preg_split('/[,;]/', $value) ?: [] as $email) {
            $context->getValidator()->validate(trim($email), $emailValidator);
        }
    }

    public function checkSiret(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_string($value) || $value === '' || CompanyIdentifier::isValidFrenchSiret($value)) {
            return;
        }

        $context
            ->buildViolation($this->translator->trans('The SIRET number must contain 14 digits and its checksum must be valid.'))
            ->addViolation();
    }

    /**
     * The national regime and the one-stop shop are rules of the European Union: a shop
     * established elsewhere has neither.
     */
    public function checkVatRegime(mixed $value, ExecutionContextInterface $context): void
    {
        if (!OneStopShopContext::coreHasOneStopShop() || !\is_array($value) || VatRegime::PER_COUNTRY_RULES->value === ($value[VatRegime::CONFIG_KEY] ?? VatRegime::PER_COUNTRY_RULES->value)) {
            return;
        }

        $country = CountryQuery::create()->findPk((int) ($value['store_country'] ?? 0));

        if (null !== $country && (new EuropeanUnionCountries())->isMember((string) $country->getIsoalpha2())) {
            return;
        }

        $context
            ->buildViolation($this->translator->trans('The national regime and the one-stop shop are for a shop established in the European Union.'))
            ->atPath('['.VatRegime::CONFIG_KEY.']')
            ->addViolation();
    }

    public function checkVatExemption(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value)) {
            return;
        }

        if (($value['store_vat_exempt'] ?? '0') !== '1') {
            return;
        }

        if (($value['store_vat_intracom'] ?? '') !== '') {
            $context
                ->buildViolation($this->translator->trans('A store under VAT exemption cannot declare an intra-community VAT number.'))
                ->atPath('children[store_vat_intracom]')
                ->addViolation();
        }

        if (($value['vat_exemption_mode'] ?? VatExemptionMode::DISABLED->value) === VatExemptionMode::VERIFIED_VAT_NUMBER->value) {
            $context
                ->buildViolation($this->translator->trans('A store that charges no VAT has none to reverse onto its buyers.'))
                ->atPath('children[vat_exemption_mode]')
                ->addViolation();
        }
    }

    /**
     * @return array<string, string>
     */
    private static function videoProviderChoices(): array
    {
        $choices = [];

        foreach (VideoProvider::cases() as $provider) {
            // `file` is not a platform: a hosted video is uploaded, never pasted.
            if (VideoProvider::File === $provider) {
                continue;
            }

            $choices[$provider->label()] = $provider->value;
        }

        return $choices;
    }

    /**
     * @return list<string>
     */
    private static function splitProviders(mixed $value): array
    {
        if (!\is_string($value) || '' === trim($value)) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $value))));
    }

    private static function normalizeIdentifier(mixed $value, string $separators, bool $uppercase): string
    {
        if (!\is_string($value)) {
            return '';
        }

        $normalized = (string) preg_replace($separators, '', $value);

        return $uppercase ? strtoupper($normalized) : $normalized;
    }
}
