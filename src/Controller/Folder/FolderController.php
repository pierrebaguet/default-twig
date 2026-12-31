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

namespace BackOfficeDefaultTwigBundle\Controller\Folder;

use BackOfficeDefaultTwigBundle\Form\Content\ContentType;
use BackOfficeDefaultTwigBundle\Form\Folder\FolderSeoType;
use BackOfficeDefaultTwigBundle\Form\Folder\FolderType;
use BackOfficeDefaultTwigBundle\Repository\ContentRepository;
use BackOfficeDefaultTwigBundle\Repository\FolderRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormAction;
use BackOfficeDefaultTwigBundle\Service\I18n\EditLocaleResolver;
use BackOfficeDefaultTwigBundle\Service\Listing\FolderListQuery;
use BackOfficeDefaultTwigBundle\Service\Listing\ListingThumbnailPresenter;
use BackOfficeDefaultTwigBundle\Service\Publication\ContentPublicationSupport;
use BackOfficeDefaultTwigBundle\Service\Publication\PublicationGestureAction;
use BackOfficeDefaultTwigBundle\Service\Publication\PublicationPanelBuilder;
use BackOfficeDefaultTwigBundle\Service\Publication\PublicationStateFilter;
use BackOfficeDefaultTwigBundle\Service\Publication\PublicationStatePresenter;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Psr\Clock\ClockInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Event\Folder\FolderCreateEvent;
use Thelia\Core\Event\Folder\FolderDeleteEvent;
use Thelia\Core\Event\Folder\FolderToggleVisibilityEvent;
use Thelia\Core\Event\Folder\FolderUpdateEvent;
use Thelia\Core\Event\Folder\FolderUpdatePublicationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Event\UpdatePositionEvent;
use Thelia\Core\Event\UpdateSeoEvent;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\CMS\Publication\PublicationRequest;
use Thelia\Model\Content;
use Thelia\Model\Folder;
use Thelia\Model\FolderQuery;
use Thelia\Model\LangQuery;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

#[Route('/admin/folders', name: 'admin.folders.')]
final class FolderController
{
    private const RESOURCE = AdminResources::FOLDER;
    private const LIST_ROUTE = 'admin.folders.default';
    private const EDIT_ROUTE = 'admin.folders.update';
    private const LIST_TEMPLATE = '@BackOfficeDefaultTwig/folder/list.html.twig';
    private const EDIT_TEMPLATE = '@BackOfficeDefaultTwig/folder/edit.html.twig';

    public function __construct(
        private readonly AdminFormAction $action,
        private readonly AdminAccessChecker $access,
        private readonly Environment $twig,
        private readonly FormFactoryInterface $formFactory,
        private readonly UrlGeneratorInterface $urls,
        private readonly TokenProvider $tokens,
        private readonly TranslatorInterface $translator,
        private readonly EditLocaleResolver $editLocale,
        private readonly FolderRepository $folderRepository,
        private readonly ContentRepository $contentRepository,
        private readonly ListingThumbnailPresenter $thumbnails,
        private readonly ContentPublicationSupport $publicationSupport,
        private readonly PublicationPanelBuilder $publicationPanels,
        private readonly PublicationGestureAction $publicationGesture,
        private readonly PublicationStatePresenter $publicationStates,
        private readonly ClockInterface $clock,
    ) {
    }

    private const CONTENT_PAGE_SIZE = 20;

    #[Route('', name: 'default', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $parentId = (int) $request->query->get('folder_id', 0);

        return new Response($this->twig->render(self::LIST_TEMPLATE, $this->buildListContext($parentId, $request)));
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        // With the publication of the core, a new folder starts as a draft: the online
        // checkbox is gone from the creation form.
        $form = $this->formFactory->createNamed('thelia_folder_creation', FolderType::class, [
            'locale' => $this->editLocale->resolveFromRequest($request)->getLocale() ?? $this->defaultLocale(),
            'visible' => true,
        ], ['include_visible' => !$this->publicationSupport->isAvailable()]);

        return $this->action->submit(
            resource: self::RESOURCE,
            access: AccessManager::CREATE,
            form: $form,
            eventName: TheliaEvents::FOLDER_CREATE,
            eventFactory: $this->createEvent(...),
            actionLabel: 'Folder creation',
            successRoute: self::EDIT_ROUTE,
            successParametersResolver: static fn (FolderCreateEvent $event): array => ['folder_id' => (int) $event->getFolder()?->getId()],
            renderError: fn (): RedirectResponse => new RedirectResponse($this->urls->generate(self::LIST_ROUTE)),
        );
    }

    #[Route('/update/{folder_id}', name: 'update', methods: ['GET'], requirements: ['folder_id' => '\d+'])]
    public function updateView(int $folder_id, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $folder = FolderQuery::create()->findPk($folder_id);
        if ($folder === null) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        $editLang = $this->editLocale->resolveFromRequest($request);
        $locale = $editLang->getLocale() ?? 'en_US';
        $folder->setLocale($locale);

        $uiLocale = $request->getLocale();

        return new Response($this->twig->render(self::EDIT_TEMPLATE, [
            'folder' => $folder,
            'breadcrumb_path' => $this->folderRepository->buildBreadcrumbPath($this->folderRepository->find((int) $folder->getParent(), $uiLocale), $uiLocale),
            'preview_url' => $folder->getUrl($locale),
            'preview_link' => $this->publicationPanels->previewLink($folder, $locale),
            'publication' => $this->publicationPanels->build($folder),
            'children' => $this->childRows($folder, $uiLocale),
            'publication_enabled' => $this->publicationSupport->isAvailable(),
            'publication_badge_variants' => PublicationStatePresenter::BADGE_VARIANTS,
            'parent_choices' => $this->folderRepository->parentChoices((int) $folder->getId(), $uiLocale),
            'form' => $this->buildUpdateForm($folder, $locale)->createView(),
            'seo_form' => $this->buildSeoForm($folder, $locale)->createView(),
            'current_tab' => (string) $request->query->get('current_tab', 'general'),
            'edit_language_id' => (int) $editLang->getId(),
        ]));
    }

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function processUpdate(Request $request): Response
    {
        $form = $this->formFactory->createNamed('thelia_folder_modification', FolderType::class, null, [
            'include_id' => true,
            'include_description' => true,
            'include_visible' => !$this->publicationSupport->isAvailable(),
        ]);

        $folderId = (int) $request->request->get('folder_id', 0);
        $closeAfterSave = $request->request->get('save_mode') === 'close';

        return $this->action->submit(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            form: $form,
            eventName: TheliaEvents::FOLDER_UPDATE,
            eventFactory: $this->updateEvent(...),
            actionLabel: 'Folder update',
            successRoute: $closeAfterSave ? self::LIST_ROUTE : self::EDIT_ROUTE,
            successParameters: $closeAfterSave ? [] : ['folder_id' => $folderId],
            renderError: fn (): RedirectResponse => new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['folder_id' => $folderId])),
            successParametersResolver: $closeAfterSave ? static fn (FolderUpdateEvent $event): array => ['folder_id' => (int) $event->getParent()] : null,
        );
    }

    /**
     * The gesture of the publication block of the sheet: publish, schedule, cancel,
     * unpublish, schedule the withdrawal. 404 on a core without the publication.
     */
    #[Route('/publication/{folder_id}', name: 'publication', methods: ['POST'], requirements: ['folder_id' => '\d+'])]
    public function publication(int $folder_id): Response
    {
        if (!$this->publicationSupport->isAvailable()) {
            throw new NotFoundHttpException();
        }

        // The right first: an admin who may not make the gesture learns nothing of the row,
        // not even whether it exists.
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $folder = FolderQuery::create()->findPk($folder_id);
        $form = $folder === null ? null : $this->publicationPanels->form($folder);
        if ($folder === null || $form === null) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        return $this->publicationGesture->apply(
            self::RESOURCE,
            $folder,
            $form,
            $this->urls->generate(self::EDIT_ROUTE, ['folder_id' => $folder_id]),
        );
    }

    #[Route('/seo/save', name: 'seo.save', methods: ['POST'])]
    public function processSeo(Request $request): Response
    {
        $form = $this->formFactory->createNamed('thelia_folder_seo', FolderSeoType::class, null, [
        ]);

        $folderId = (int) $request->request->get('folder_id', $request->request->get('id', 0));
        if ($folderId === 0 && $request->request->has('thelia_folder_seo')) {
            $raw = (array) $request->request->all('thelia_folder_seo');
            $folderId = (int) ($raw['id'] ?? 0);
        }

        return $this->action->submit(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            form: $form,
            eventName: TheliaEvents::FOLDER_UPDATE_SEO,
            eventFactory: $this->seoEvent(...),
            actionLabel: 'Folder SEO update',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['folder_id' => $folderId, 'current_tab' => 'seo'],
            renderError: fn (): RedirectResponse => new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['folder_id' => $folderId, 'current_tab' => 'seo'])),
        );
    }

    #[Route('/toggle-online', name: 'toggle-online', methods: ['POST'])]
    public function toggleOnline(Request $request): Response
    {
        $folder = FolderQuery::create()->findPk((int) ($request->query->get('folder_id') ?? $request->request->get('folder_id', 0)));
        if ($folder === null) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        // With the publication of the core, the toggle publishes or unpublishes now through
        // the publication event, like the block of the sheet.
        $publication = $this->publicationSupport->isAvailable();

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $publication
                ? new FolderUpdatePublicationEvent($folder, $folder->getVisible() ? PublicationRequest::unpublish() : PublicationRequest::publish())
                : new FolderToggleVisibilityEvent($folder),
            eventName: $publication ? TheliaEvents::FOLDER_UPDATE_PUBLICATION : TheliaEvents::FOLDER_TOGGLE_VISIBILITY,
            actionLabel: 'Folder visibility',
            successRoute: self::LIST_ROUTE,
            successParameters: FolderListQuery::fromRequest($request)->toListParams((int) $folder->getParent()),
        );
    }

    #[Route('/update-position', name: 'update-position', methods: ['POST'])]
    public function updatePosition(Request $request): Response
    {
        $event = new UpdatePositionEvent(
            (int) ($request->query->get('folder_id') ?? $request->request->get('folder_id', 0)),
            (int) ($request->query->get('mode') ?? $request->request->get('mode', UpdatePositionEvent::POSITION_ABSOLUTE)),
            (int) ($request->query->get('position') ?? $request->request->get('position', 0)),
        );

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::FOLDER_UPDATE_POSITION,
            actionLabel: 'Folder reorder',
            successRoute: self::LIST_ROUTE,
        );
    }

    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        $folderId = (int) ($request->query->get('folder_id') ?? $request->request->get('folder_id', 0));
        $parentId = (int) FolderQuery::create()->findPk($folderId)?->getParent();

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::DELETE,
            request: $request,
            event: new FolderDeleteEvent($folderId),
            eventName: TheliaEvents::FOLDER_DELETE,
            actionLabel: 'Folder deletion',
            successRoute: self::LIST_ROUTE,
            successParameters: FolderListQuery::fromRequest($request)->toListParams($parentId),
        );
    }

    private function createEvent(FormInterface $validated): FolderCreateEvent
    {
        $data = $validated->getData() ?? [];
        $event = new FolderCreateEvent();
        $event->setLocale((string) ($data['locale'] ?? $this->defaultLocale()))
            ->setTitle((string) ($data['title'] ?? ''))
            ->setParent((int) ($data['parent'] ?? 0))
            ->setVisible($validated->has('visible') && (bool) ($data['visible'] ?? false));

        return $event;
    }

    private function updateEvent(FormInterface $validated): FolderUpdateEvent
    {
        $data = $validated->getData() ?? [];
        $event = new FolderUpdateEvent((int) ($data['id'] ?? 0));
        $event->setLocale((string) ($data['locale'] ?? $this->defaultLocale()))
            ->setTitle((string) ($data['title'] ?? ''))
            ->setParent((int) ($data['parent'] ?? 0))
            // The update event writes the flag it carries, whatever it is: without the checkbox
            // (the publication block owns the state) it carries the one the folder has.
            ->setVisible($validated->has('visible')
                ? (bool) ($data['visible'] ?? false)
                : 1 === (int) FolderQuery::create()->findPk((int) ($data['id'] ?? 0))?->getVisible())
            ->setChapo($this->stringOrNull($data['chapo'] ?? null))
            ->setDescription($this->stringOrNull($data['description'] ?? null))
            ->setPostscriptum($this->stringOrNull($data['postscriptum'] ?? null));

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildListContext(int $parentId, ?Request $request = null): array
    {
        $locale = $this->defaultLocale();
        // The rows are a list: they read in the language of the interface. The creation forms create in the edit language.
        $listLocale = $request?->getLocale() ?? $locale;
        $createLocale = null !== $request ? ($this->editLocale->resolveFromRequest($request)->getLocale() ?? $locale) : $locale;
        $publication = $this->publicationSupport->isAvailable();
        $listQuery = $request !== null
            ? FolderListQuery::fromRequest($request)
            : new FolderListQuery(new ListSort(FolderListQuery::DEFAULT_SORT, 'asc'), 1);
        if (!$publication) {
            $listQuery = $listQuery->withoutPublicationState();
        }
        $sort = $listQuery->sort;
        $rows = [];
        foreach ($this->folderRepository->findChildrenSorted($parentId, $listLocale, $sort->field, $sort->direction, $listQuery->publicationState, $this->clock->now()) as $folder) {
            $rows[] = $this->folderToRow($folder, $listQuery, $listLocale);
        }

        $createForm = $this->formFactory->createNamed('thelia_folder_creation', FolderType::class, [
            'locale' => $createLocale,
            'parent' => $parentId,
        ], ['include_visible' => !$publication]);

        $contentCreateForm = $this->formFactory->createNamed('thelia_content_creation', ContentType::class, [
            'locale' => $createLocale,
            'default_folder' => $parentId,
            'visible' => true,
        ], ['include_visible' => !$publication]);

        return [
            'rows' => $rows,
            'parent_id' => $parentId,
            'breadcrumb_path' => $this->folderRepository->buildBreadcrumbPath($this->folderRepository->find($parentId, $listLocale), $listLocale),
            'create_form' => $createForm->createView(),
            'content_create_form' => $contentCreateForm->createView(),
            'content_update_position_url' => $this->urls->generate('admin.content.update-position', ['folder_id' => $parentId]),
            'content_update_position_token' => $this->tokens->assignToken(),
            'update_position_url' => $this->urls->generate('admin.folders.update-position'),
            'update_position_token' => $this->tokens->assignToken(),
            'sort_field' => $sort->field,
            'sort_direction' => $sort->direction,
            'list_query_params' => $listQuery->toQueryParams(),
            'publication_enabled' => $publication,
            'publication_state' => $listQuery->publicationState?->value,
            'publication_state_choices' => $publication ? $this->publicationStateChoices() : [],
            'publication_badge_variants' => PublicationStatePresenter::BADGE_VARIANTS,
        ] + $this->buildContentSection($parentId, $listQuery, $listLocale);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function publicationStateChoices(): array
    {
        $choices = [['value' => '', 'label' => $this->translator->trans('All publication states')]];
        foreach (PublicationStateFilter::cases() as $state) {
            $choices[] = ['value' => $state->value, 'label' => $this->translator->trans($state->label())];
        }

        return $choices;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContentSection(int $folderId, FolderListQuery $listQuery, string $locale): array
    {
        $page = $listQuery->contentPage;
        $now = $this->clock->now();
        $total = $folderId > 0 ? $this->contentRepository->countInFolder($folderId, $listQuery->publicationState, $now) : 0;
        if ($total === 0) {
            return ['content_rows' => [], 'content_total' => 0, 'content_pages' => 0, 'content_current_page' => 1];
        }

        $pages = max(1, (int) ceil($total / self::CONTENT_PAGE_SIZE));
        $page = max(1, min($page, $pages));

        $rows = [];
        foreach ($this->contentRepository->findInFolderPage($folderId, $locale, ($page - 1) * self::CONTENT_PAGE_SIZE, self::CONTENT_PAGE_SIZE, $listQuery->publicationState, $now) as $content) {
            $rows[] = $this->contentToRow($content, $folderId, $listQuery, $locale);
        }

        return ['content_rows' => $rows, 'content_total' => $total, 'content_pages' => $pages, 'content_current_page' => $page];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentToRow(Content $content, int $folderId, FolderListQuery $listQuery, string $locale): array
    {
        $id = (int) $content->getId();
        $title = $this->lookupTitle($content, $locale);
        $editUrl = $this->urls->generate('admin.content.update', ['content_id' => $id]);

        return $this->withPublicationBadge($content, [
            'id' => $id,
            'thumbnail_html' => $this->thumbnails->forContent($id),
            'title' => $title,
            'title_html' => \sprintf(
                '<a href="%s" class="text-decoration-none fw-medium">%s</a>',
                htmlspecialchars($editUrl, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($title, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
            ),
            'visible' => (bool) $content->getVisible(),
            'position' => $content->hasVirtualColumn(ContentRepository::FOLDER_POSITION_COLUMN)
                ? (int) $content->getVirtualColumn(ContentRepository::FOLDER_POSITION_COLUMN)
                : (int) $content->getPosition(),
            'toggle_visible_url' => $this->urls->generate('admin.content.toggle-online', ['content_id' => $id] + $listQuery->toListParams($folderId)),
            '_actions' => [
                new RowAction(kind: 'edit', label: $this->translator->trans('Edit'), href: $editUrl, grantedAttribute: AccessManager::UPDATE, grantedSubject: AdminResources::CONTENT),
                new RowAction(kind: 'delete', label: $this->translator->trans('Delete'), modalTarget: '#content-delete-modal', grantedAttribute: AccessManager::DELETE, grantedSubject: AdminResources::CONTENT, dataAttributes: ['content-id' => $id, 'content-label' => $title]),
            ],
        ]);
    }

    /**
     * The publication badge of a row: its variant key, its label with the date the state
     * waits for, and the state on the row for a test or a script to find it.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withPublicationBadge(Content|Folder $model, array $row): array
    {
        $badge = $this->publicationStates->badge($model);
        if ($badge === null) {
            return $row;
        }

        return $row + [
            'publication_badge' => $badge['badge'],
            'publication_label' => $badge['label'],
            '_attrs' => ['data-publication-state' => $badge['state']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function folderToRow(Folder $folder, FolderListQuery $listQuery, string $locale): array
    {
        $id = (int) $folder->getId();
        $title = $this->lookupTitle($folder, $locale);
        $actions = [
            new RowAction(kind: 'edit', label: $this->translator->trans('Edit'), href: $this->urls->generate(self::EDIT_ROUTE, ['folder_id' => $id]), grantedAttribute: AccessManager::UPDATE, grantedSubject: self::RESOURCE),
            new RowAction(kind: 'delete', label: $this->translator->trans('Delete'), modalTarget: '#folder-delete-modal', grantedAttribute: AccessManager::DELETE, grantedSubject: self::RESOURCE, dataAttributes: ['folder-id' => $id, 'folder-label' => $title]),
        ];

        $browseUrl = $this->urls->generate(self::LIST_ROUTE, ['folder_id' => $id]);

        return $this->withPublicationBadge($folder, [
            'id' => $id,
            'thumbnail_html' => $this->thumbnails->forFolder($id),
            'title' => $title,
            'title_html' => \sprintf(
                '<a href="%s" class="text-decoration-none fw-medium">%s</a>',
                htmlspecialchars($browseUrl, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($title, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
            ),
            'visible' => (bool) $folder->getVisible(),
            'position' => (int) $folder->getPosition(),
            'children_url' => $browseUrl,
            'toggle_visible_url' => $this->urls->generate('admin.folders.toggle-online', ['folder_id' => $id] + $listQuery->toQueryParams()),
            '_actions' => $actions,
        ]);
    }

    /**
     * The subfolders of the sheet, in their order, each with its publication badge on a
     * core with the publication.
     *
     * @return list<array<string, mixed>>
     */
    private function childRows(Folder $folder, string $locale): array
    {
        $rows = [];
        foreach ($this->folderRepository->findChildrenSorted((int) $folder->getId(), $locale, 'position', 'asc') as $child) {
            $rows[] = $this->withPublicationBadge($child, [
                'id' => (int) $child->getId(),
                'title' => $this->lookupTitle($child, $locale),
                'visible' => (bool) $child->getVisible(),
                'position' => (int) $child->getPosition(),
                'edit_url' => $this->urls->generate(self::EDIT_ROUTE, ['folder_id' => (int) $child->getId()]),
            ]);
        }

        return $rows;
    }

    private function buildUpdateForm(Folder $folder, string $locale): FormInterface
    {
        return $this->formFactory->createNamed('thelia_folder_modification', FolderType::class, [
            'id' => $folder->getId(),
            'locale' => $locale,
            'title' => $folder->getTitle(),
            'parent' => $folder->getParent(),
            'visible' => (bool) $folder->getVisible(),
            'chapo' => $folder->getChapo(),
            'description' => $folder->getDescription(),
            'postscriptum' => $folder->getPostscriptum(),
        ], [
            'include_id' => true,
            'include_description' => true,
            'include_visible' => !$this->publicationSupport->isAvailable(),
        ]);
    }

    private function buildSeoForm(Folder $folder, string $locale): FormInterface
    {
        return $this->formFactory->createNamed('thelia_folder_seo', FolderSeoType::class, [
            'id' => $folder->getId(),
            'locale' => $locale,
            'url' => $folder->getRewrittenUrl($locale),
            'meta_title' => $folder->getMetaTitle(),
            'meta_description' => $folder->getMetaDescription(),
            'meta_keywords' => $folder->getMetaKeywords(),
        ], [
        ]);
    }

    private function seoEvent(FormInterface $validated): UpdateSeoEvent
    {
        $data = $validated->getData() ?? [];

        return new UpdateSeoEvent(
            (int) ($data['id'] ?? 0),
            (string) ($data['locale'] ?? $this->defaultLocale()),
            $this->stringOrNull($data['url'] ?? null),
            $this->stringOrNull($data['meta_title'] ?? null),
            $this->stringOrNull($data['meta_description'] ?? null),
            $this->stringOrNull($data['meta_keywords'] ?? null),
        );
    }

    /**
     * The title of a row in the language asked for, else in the default language of the shop,
     * else its id: never an empty link.
     */
    private function lookupTitle(Content|Folder $model, string $locale): string
    {
        $title = trim((string) $model->setLocale($locale)->getTitle());
        $default = $this->defaultLocale();
        if ($title === '' && $default !== $locale) {
            $title = trim((string) $model->setLocale($default)->getTitle());
            $model->setLocale($locale);
        }

        return $title !== '' ? $title : '#'.$model->getId();
    }

    private function defaultLocale(): string
    {
        $defaultLang = LangQuery::create()->findOneByByDefault(1);

        return $defaultLang?->getLocale() ?? 'en_US';
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (!\is_scalar($value) && $value !== null) {
            return null;
        }
        $cast = (string) $value;

        return $cast === '' ? null : $cast;
    }
}
