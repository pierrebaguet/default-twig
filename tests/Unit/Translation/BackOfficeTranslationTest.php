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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Translation;

use BackOfficeDefaultTwigBundle\Controller\Company\CompanyBuyerController;
use BackOfficeDefaultTwigBundle\Controller\Company\CompanyController;
use BackOfficeDefaultTwigBundle\Controller\Company\CompanyRoleController;
use BackOfficeDefaultTwigBundle\Controller\Configuration\CustomerGroupController;
use BackOfficeDefaultTwigBundle\Controller\Credit\CustomerAccountController;
use BackOfficeDefaultTwigBundle\Controller\Credit\SettlementController;
use BackOfficeDefaultTwigBundle\Controller\Credit\TradeTermsAssignmentController;
use BackOfficeDefaultTwigBundle\Controller\Credit\TradeTermsController;
use BackOfficeDefaultTwigBundle\Controller\OrderApproval\OrderApprovalController;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFailureMessage;
use BackOfficeDefaultTwigBundle\Service\Company\CompanyWriteGate;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditWriteGate;
use BackOfficeDefaultTwigBundle\Service\OrderApproval\OrderApprovalDecisionGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\DataTransfer\Export\ExportPeriod;

/**
 * Every text the back office translates is in its catalogues: one missing reads in
 * English. English is the text of the source itself. French is complete; the other
 * catalogues are still being translated, so each may only lack fewer texts than it did.
 */
final class BackOfficeTranslationTest extends TestCase
{
    /** The files of the background jobs, exports and imports screens, under the theme. */
    private const JOB_SCREENS = [
        '#^(export|import|configuration/background-jobs)/.+\\.html\\.twig$#',
        '#^fragments/_job_status\\.html\\.twig$#',
        '#^src/(Controller|Service/Admin)/(.+/)?[^/]*(Export|Import|DataTransfer|BackgroundJobs)[^/]*\\.php$#',
        '#^src/(Controller|Service/Admin)/(.+/)?(DataTransfer|BackgroundJobs)/.+\\.php$#',
    ];

    /** The texts each catalogue lacks, as measured when it was last changed. */
    private const KNOWN_GAPS = [
        'ar_SA' => 3234,
        'cs_CZ' => 3079,
        'de_DE' => 2955,
        'el_GR' => 3234,
        'es_ES' => 3007,
        'fa_IR' => 3234,
        'he_IL' => 3234,
        'hu_HU' => 3234,
        'id_ID' => 3234,
        'it_IT' => 3007,
        'nl_NL' => 3078,
        'pl_PL' => 3234,
        'pt_BR' => 3233,
        'pt_PT' => 3233,
        'ru_RU' => 3079,
        'sk_SK' => 3234,
        'tr_TR' => 3234,
        'uk_UA' => 3234,
        'zh_CN' => 3234,
    ];

    #[DataProvider('catalogues')]
    public function testEachCatalogueLacksTheTextsItIsKnownToLack(string $locale): void
    {
        $missing = self::missingFrom($locale, self::texts());
        $known = self::KNOWN_GAPS[$locale] ?? 0;

        self::assertLessThanOrEqual($known, \count($missing), 'Missing from backoffice.'.$locale.'.php:'."\n".implode("\n", $missing));
        // A catalogue that got more complete keeps its gain: the count goes down with it.
        self::assertGreaterThanOrEqual($known, \count($missing), \sprintf('backoffice.%s.php now lacks %d texts: lower KNOWN_GAPS[\'%s\'] to it.', $locale, \count($missing), $locale));
    }

    /**
     * A catalogue is a PHP array: a text written twice keeps its last translation without a
     * word, so one screen shows the translation meant for another. Two meanings need two texts.
     */
    public function testNoCatalogueTranslatesATextTwice(): void
    {
        $twice = [];

        foreach (glob(self::root().'/translations/backoffice.*.php') ?: [] as $catalogue) {
            preg_match_all("/^\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*=>/m", (string) file_get_contents($catalogue), $matches);

            foreach (array_keys(array_filter(array_count_values($matches[1]), static fn (int $count): bool => $count > 1)) as $text) {
                $twice[] = basename($catalogue).': '.$text;
            }
        }

        self::assertSame([], $twice, 'Written twice, the first translation is lost.');
    }

    /**
     * The screens of the background jobs, the exports and the imports are complete in
     * the languages the back office is translated into, whatever the rest lacks.
     */
    #[DataProvider('translatedCatalogues')]
    public function testTheScreensOfTheJobsAreTranslated(string $locale): void
    {
        $texts = self::texts(self::JOB_SCREENS);

        self::assertNotEmpty($texts);
        self::assertSame([], self::missingFrom($locale, $texts), 'Missing from backoffice.'.$locale.'.php');
    }

    /**
     * Texts named by a constant, which the reading of the sources does not see: the
     * message a server error reads as, and the refusals of the core the back office
     * translates where it shows them.
     */
    #[DataProvider('translatedCatalogues')]
    public function testTheTextsNamedByConstantsAreTranslated(string $locale): void
    {
        self::assertSame([], self::missingFrom($locale, [AdminFailureMessage::SERVER_ERROR, ExportPeriod::INVALID_DATES]));
    }

    /**
     * The customer groups screen: the texts its controller names by constant, and the ones
     * its template hands to the dialogs as plain strings, which the dialogs translate.
     * French is complete; the other catalogues are counted by KNOWN_GAPS, as for every text.
     */
    public function testTheTextsOfTheCustomerGroupScreenNamedApartAreInFrench(): void
    {
        self::assertSame([], self::missingFrom('fr_FR', [
            CustomerGroupController::REORDER_LABEL,
            CustomerGroupController::DELETION_LABEL,
            CustomerGroupController::GENERIC_FAILURE,
            'Create a new customer group',
            'Delete customer group',
            'Do you really want to delete this customer group? Its customers move to the default group. The default group cannot be deleted.',
        ]));
    }

    /**
     * The company screens: the names of the actions their controllers pass to the gate, the
     * messages the gate shows once an action went through, and the labels of the permissions,
     * which the templates translate from a variable. French is complete; the other catalogues
     * are counted by KNOWN_GAPS, as for every text.
     */
    public function testTheTextsOfTheCompanyScreensNamedApartAreInFrench(): void
    {
        self::assertSame([], self::missingFrom('fr_FR', [
            CompanyWriteGate::GENERIC_FAILURE,
            CompanyController::CREATION_LABEL,
            CompanyController::UPDATE_LABEL,
            CompanyController::DELETION_LABEL,
            CompanyController::SUSPENSION_LABEL,
            CompanyBuyerController::ATTACH_LABEL,
            CompanyBuyerController::CREATION_LABEL,
            CompanyBuyerController::CHANGE_LABEL,
            CompanyBuyerController::DETACH_LABEL,
            CompanyBuyerController::ROLE_LABEL,
            CompanyRoleController::ROLE_LABEL,
            'Company created.',
            'Company saved.',
            'Company suspended.',
            'Company reactivated.',
            'Company deleted.',
            'Buyer attached.',
            'Buyer created.',
            'Buyer saved.',
            'Buyer detached.',
            'Role saved.',
            'Role deleted.',
            ...array_values(CompanyPermission::labels()),
        ]));
    }

    /**
     * The credit screens (trade terms, customer account, settlements, due payments): the names of the
     * actions their controllers pass to the gate, the messages the gate shows once an action went
     * through, and the refusals worded from a variable, which the reading of the sources does not see.
     * French is complete; the other catalogues are counted by KNOWN_GAPS, as for every text.
     */
    public function testTheTextsOfTheCreditScreensNamedApartAreInFrench(): void
    {
        self::assertSame([], self::missingFrom('fr_FR', [
            CreditWriteGate::GENERIC_FAILURE,
            TradeTermsController::CREATION_LABEL,
            TradeTermsController::UPDATE_LABEL,
            TradeTermsController::DELETION_LABEL,
            TradeTermsAssignmentController::GROUPS_LABEL,
            TradeTermsAssignmentController::CUSTOMER_LABEL,
            TradeTermsAssignmentController::COMPANY_LABEL,
            TradeTermsAssignmentController::REMOVAL_LABEL,
            CustomerAccountController::BLOCK_LABEL,
            CustomerAccountController::UNBLOCK_LABEL,
            CustomerAccountController::OVERRIDE_LABEL,
            CustomerAccountController::REVOKE_LABEL,
            'Account blocked.',
            'Account unblocked.',
            'One-off overrun allowed.',
            'One-off overrun revoked.',
            SettlementController::RECORD_LABEL,
            SettlementController::CANCEL_LABEL,
            SettlementController::CHANGE_LABEL,
            'Settlement entered.',
            'Settlement cancelled.',
            'Settlement changed.',
            'Trade terms created.',
            'Trade terms saved.',
            'Trade terms deleted.',
            'Company added.',
            'The credit limit is an amount, zero or more.',
            'The free delivery threshold is an amount, zero or more.',
        ]));
    }

    /**
     * The order approval screens: the names of the actions their controller passes to the gate,
     * and the messages the gate shows once an action went through. French is complete; the other
     * catalogues are counted by KNOWN_GAPS, as for every text.
     */
    public function testTheTextsOfTheOrderApprovalScreensNamedApartAreInFrench(): void
    {
        self::assertSame([], self::missingFrom('fr_FR', [
            OrderApprovalDecisionGate::GENERIC_FAILURE,
            OrderApprovalController::ACCEPT_LABEL,
            OrderApprovalController::REJECT_LABEL,
            OrderApprovalController::EXTEND_LABEL,
            OrderApprovalController::CLOSE_LABEL,
            'Approval request accepted.',
            'Approval request rejected.',
            'Approval request extended.',
            'Approval request closed.',
        ]));
    }

    /**
     * The texts that fell back to English because they reach the catalogue by another way than a
     * literal text: handed to a dialog as a plain string, read from a map, or named by a variable.
     */
    public function testTheTextsHandedToDialogsAndMapsAreInFrench(): void
    {
        self::assertSame([], self::missingFrom('fr_FR', [
            'Delete customer tag',
            'Deleting a tag takes it off every customer carrying it. The customer count of each tag is shown in the list above. This cannot be undone.',
            'Set as default address',
            'Set this address as the default address for this customer?',
            'Delete address',
            'Delete company',
            'Do you really want to delete this company? Its buyers are released and the addresses it shared become personal ones. A company with orders cannot be deleted: suspend it instead.',
            'Delete trade terms',
            'Do you really want to delete these trade terms? A set assigned to groups, customers or companies is deleted only once confirmed on its own sheet.',
            // The access codes of the rights columns of a profile.
            'VIEW',
            'CREATE',
            'UPDATE',
            'DELETE',
            // The name of the field in the length message of the customer titles.
            'short',
            'long',
        ]));
    }

    /**
     * The French values that read wrong in their screen, and the texts split in two because one
     * word served two meanings. A value read from the catalogue itself, so that one is not
     * changed back without a word.
     */
    #[DataProvider('reviewedFrenchTexts')]
    public function testTheReviewedFrenchTextsAreRight(string $text, string $french): void
    {
        $catalogue = require self::root().'/translations/backoffice.fr_FR.php';

        self::assertSame($french, $catalogue[$text] ?? null);
    }

    /**
     * With an ordinary space, a line may break right before the sign and start with it.
     */
    public function testNoFrenchTextLetsALineStartWithItsPunctuation(): void
    {
        $catalogue = require self::root().'/translations/backoffice.fr_FR.php';

        self::assertSame([], preg_grep('/[^\s=>{|(] [:;?!»](?:[\s<"\'.,)&]|$)|« |\d %(?!\w)/u', $catalogue));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reviewedFrenchTexts(): iterable
    {
        yield 'Long form, next to the short form' => ['Long form', 'Forme longue'];
        yield 'a status is feminine' => ['Refunded status', 'Remboursée'];
        yield 'an amount is masculine' => ['Refunded', 'Remboursé'];
        yield 'the end of a delivery slot' => ['To', 'À'];
        yield 'a sale unit is masculine' => ['inactive sale unit', 'inactif'];
        yield 'attributes are called variations' => ['Attributes', 'Déclinaisons'];
        yield 'the source text is English' => ['Add an attribute value', 'Ajouter une valeur de déclinaison'];
        yield 'an accent' => ['Edit order address', 'Modifier l\'adresse de commande'];
        yield 'a failed job is a task' => ['Delete this failed job? It can no longer be replayed.', "Supprimer cette tâche en échec\u{00A0}? Elle ne pourra plus être rejouée."];
        yield 'the end of the period of a log filter' => ['Started until', 'Commencé au plus tard le'];
        yield 'a sale is a promotion' => ['Customer groups this sale is reserved for', 'Groupes de clients auxquels cette promotion est réservée'];
        yield 'a free cart line' => ['Offered line', 'Offert'];
        yield 'the kind of relation stays' => ['Offered', 'Proposé'];
        yield 'an export title' => ['Export: %name%', "Export\u{00A0}: %name%"];
        yield 'an import title' => ['Import: %name%', "Import\u{00A0}: %name%"];
        yield 'the verb of a button stays' => ['Export', 'Exporter'];
        yield 'the name column of the exports' => ['Export name', 'Nom de l\'export'];
        yield 'the states are regions too' => ['States', 'États/régions'];
        yield 'a state' => ['This state is online', 'Cet état/région est en ligne'];
        yield 'the promotion badge reads like the product sheet' => ['Promo', 'En promotion'];
        yield 'the combinations of a supplier are combinations, as on the product sheet' => ['Supplier combinations', 'Combinaisons'];
        yield 'combinations on the product sheet' => ['Combinations', 'Combinaisons'];
        yield 'on promotion on the product sheet' => ['On promotion', 'En promotion'];
        yield 'the due payments screen is titled like its menu entry' => ['Due payments', 'Échéances de paiement'];
        yield 'the menu entry of the due payments' => ['Payment due dates', 'Échéances de paiement'];
        yield 'the order approvals screen is titled like its menu entry' => ['Order approvals', 'Commandes à valider'];
        yield 'the menu entry of the order approvals' => ['Orders to approve', 'Commandes à valider'];
        yield 'the loyalty report is titled like its menu entry' => ['Customer loyalty', 'Fidélité clients'];
        yield 'the menu entry of the loyalty report' => ['Loyalty', 'Fidélité clients'];
        yield 'a supplier order is feminine' => ['Fully received', 'Entièrement reçue'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function translatedCatalogues(): iterable
    {
        foreach (['cs_CZ', 'de_DE', 'es_ES', 'fr_FR', 'it_IT', 'nl_NL', 'ru_RU'] as $locale) {
            yield $locale => [$locale];
        }
    }

    /**
     * A source the reading misses would leave every catalogue looking complete.
     */
    public function testTheTextsOfEverySourceAreRead(): void
    {
        $texts = self::texts();

        self::assertContains('Ascending', $texts, 'a template between single quotes');
        self::assertContains("You can't do exports, you don't have any serializer that handles this.", $texts, 'a template between double quotes');
        self::assertContains('Waiting', $texts, 'a label of the job status badge');
        self::assertContains('The file of this export is no longer available. Run the export again.', $texts, 'a class of src/');
        self::assertContains('Top spenders', $texts, 'a label of a filter of src/');
        self::assertGreaterThan(2000, \count($texts));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogues(): iterable
    {
        foreach (glob(self::root().'/translations/backoffice.*.php') ?: [] as $catalogue) {
            $locale = substr(basename($catalogue, '.php'), \strlen('backoffice.'));

            if ('en_US' !== $locale) {
                yield $locale => [$locale];
            }
        }
    }

    /**
     * @param list<string>|null $only patterns of the paths to read, under the theme; all by default
     *
     * @return list<string> the texts the templates pass to |trans, the labels of the job
     *                      status badge, and the literal texts and labels of the classes of src/
     */
    private static function texts(?array $only = null): array
    {
        $root = self::root();
        $texts = [];
        $templates = self::files($only)->name('*.html.twig');
        $badgeRead = false;

        foreach ($templates as $template) {
            // '…'|trans and "…"|trans, with or without arguments.
            preg_match_all('/(\'|")((?:(?!\1)[^\\\\]|\\\\.)+)\1\s*\|\s*trans\b/', $template->getContents(), $matches);
            array_push($texts, ...array_map('stripslashes', $matches[2]));

            // The badge translates a label it picks from a map.
            if ('fragments/_job_status.html.twig' === $template->getRelativePathname()) {
                array_push($texts, ...self::badgeLabels($template->getContents()));
                $badgeRead = true;
            }
        }

        if (null === $only && !$badgeRead) {
            throw new \LogicException('The job status badge was not read: its labels would go unchecked.');
        }

        // The patterns of a Finder add up: the classes are those of src/ unless given.
        foreach (self::files($only ?? ['#^src/#'])->name('*.php') as $class) {
            // A literal text only: one built by concatenation is never in a catalogue.
            preg_match_all('/->trans\(\s*(\'|")((?:(?!\1)[^\\\\]|\\\\.)+)\1\s*[,)]/', $class->getContents(), $matches);
            array_push($texts, ...array_map('stripslashes', $matches[2]));
            // The labels of the forms and of the filters, translated where they are shown.
            preg_match_all("/'label'\\s*=>\\s*'((?:[^'\\\\]|\\\\.)+)'/", $class->getContents(), $matches);
            array_push($texts, ...array_map('stripslashes', $matches[1]));
        }

        return array_values(array_unique($texts));
    }

    /**
     * The files of the theme the reading covers, matched on their path under the theme.
     *
     * @param list<string>|null $only patterns of the paths to keep; all by default
     */
    private static function files(?array $only): Finder
    {
        $files = (new Finder())->files()->in(self::root())->exclude(['vendor', 'node_modules', 'tests', 'var', 'public'])
            // The catalogues, not the templates of the translation screen (configuration/translations/).
            ->notPath('#^translations/#');

        foreach ($only ?? [] as $pattern) {
            $files->path($pattern);
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function badgeLabels(string $template): array
    {
        if (1 !== preg_match('/set labels = \{([^}]*)\}/', $template, $labels)) {
            throw new \LogicException('The labels of the job status badge were not found.');
        }

        preg_match_all("/:\\s*'([^']+)'/", $labels[1], $matches);

        return $matches[1];
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function missingFrom(string $locale, array $texts): array
    {
        $catalogue = require self::root().'/translations/backoffice.'.$locale.'.php';

        return array_values(array_filter($texts, static fn (string $text): bool => !isset($catalogue[$text])));
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }
}
