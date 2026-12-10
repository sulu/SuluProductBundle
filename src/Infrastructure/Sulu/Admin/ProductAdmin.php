<?php

declare(strict_types=1);

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Product\Infrastructure\Sulu\Admin;

use Sulu\Bundle\ActivityBundle\Infrastructure\Sulu\Admin\View\ActivityViewBuilderFactoryInterface;
use Sulu\Bundle\AdminBundle\Admin\Admin;
use Sulu\Bundle\AdminBundle\Admin\Navigation\NavigationItem;
use Sulu\Bundle\AdminBundle\Admin\Navigation\NavigationItemCollection;
use Sulu\Bundle\AdminBundle\Admin\View\DropdownToolbarAction;
use Sulu\Bundle\AdminBundle\Admin\View\ListItemAction;
use Sulu\Bundle\AdminBundle\Admin\View\ToolbarAction;
use Sulu\Bundle\AdminBundle\Admin\View\ViewBuilderFactoryInterface;
use Sulu\Bundle\AdminBundle\Admin\View\ViewBuilderInterface;
use Sulu\Bundle\AdminBundle\Admin\View\ViewCollection;
use Sulu\Component\Localization\Manager\LocalizationManagerInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Content\Application\RequestWorkflow\RequestWorkflowResolverInterface;
use Sulu\Content\Infrastructure\Sulu\Admin\ContentViewBuilderFactoryInterface;
use Sulu\Product\Domain\Association\ProductAssociationTypeRegistry;
use Sulu\Product\Domain\Model\ProductInterface;

/**
 * @final
 *
 * @internal
 */
class ProductAdmin extends Admin
{
    public const SECURITY_CONTEXT = 'sulu.product.products';
    public const LIST_VIEW = 'sulu_product.product.list';
    public const ADD_TABS_VIEW = 'sulu_product.product.add_tabs';
    public const EDIT_TABS_VIEW = 'sulu_product.product.edit_tabs';
    public const VARIANT_ADD_TABS_VIEW = 'sulu_product.product_variant.add_tabs';
    public const VARIANT_EDIT_TABS_VIEW = 'sulu_product.product_variant.edit_tabs';

    public function __construct(
        private ViewBuilderFactoryInterface $viewBuilderFactory,
        private SecurityCheckerInterface $securityChecker,
        private LocalizationManagerInterface $localizationManager,
        private ActivityViewBuilderFactoryInterface $activityViewBuilderFactory,
        private ProductAssociationTypeRegistry $associationTypeRegistry,
        private ContentViewBuilderFactoryInterface $contentViewBuilderFactory,
        private RequestWorkflowResolverInterface $requestWorkflowResolver,
    ) {
    }

    public function configureNavigationItems(NavigationItemCollection $navigationItemCollection): void
    {
        $hasProducts = $this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::EDIT);
        $hasAttributes = $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT);
        $hasAttributeGroups = $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT);
        $hasProductFamilies = $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT);

        if (!$hasProducts && !$hasAttributes && !$hasAttributeGroups && !$hasProductFamilies) {
            return;
        }

        $parent = new NavigationItem('sulu_product.products');
        $parent->setPosition(20);
        $parent->setIcon('su-industry');

        if ($hasProducts) {
            $productsChild = new NavigationItem('sulu_product.products');
            $productsChild->setView(static::LIST_VIEW);
            $parent->addChild($productsChild);
        }

        if ($hasAttributes) {
            $attributesChild = new NavigationItem('sulu_product.attributes');
            $attributesChild->setView(AttributeAdmin::LIST_VIEW);
            $parent->addChild($attributesChild);
        }

        if ($hasAttributeGroups) {
            $attributeGroupsItem = new NavigationItem('sulu_product.attribute_groups');
            $attributeGroupsItem->setView(AttributeGroupAdmin::LIST_VIEW);
            $parent->addChild($attributeGroupsItem);
        }

        if ($hasProductFamilies) {
            $productFamiliesItem = new NavigationItem('sulu_product.product_families');
            $productFamiliesItem->setView(ProductFamilyAdmin::LIST_VIEW);
            $parent->addChild($productFamiliesItem);
        }

        $navigationItemCollection->add($parent);
    }

    public function configureViews(ViewCollection $viewCollection): void
    {
        if (!$this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::EDIT)) {
            return;
        }

        $locales = $this->localizationManager->getLocales();

        // List view
        $listToolbarActions = [];
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::ADD)) {
            $listToolbarActions[] = new ToolbarAction('sulu_admin.add');
        }
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::DELETE)) {
            $listToolbarActions[] = new ToolbarAction('sulu_admin.delete');
        }
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::VIEW)) {
            $listToolbarActions[] = new ToolbarAction('sulu_admin.export');
        }

        $viewCollection->add(
            $this->viewBuilderFactory->createListViewBuilder(static::LIST_VIEW, '/:locale/products')
                ->setResourceKey(ProductInterface::RESOURCE_KEY)
                ->setListKey(ProductInterface::LIST_KEY)
                ->addRequestParameters(['excludeVariants' => true])
                ->addMetadataRequestParameters(['excludeVariants' => true])
                ->addListAdapters(['table'])
                ->addLocales($locales)
                ->setDefaultLocale($locales[0] ?? '')
                ->setAddView(static::ADD_TABS_VIEW)
                ->setEditView(static::EDIT_TABS_VIEW)
                ->addToolbarActions($listToolbarActions),
        );

        // Add tab container
        $viewCollection->add(
            $this->viewBuilderFactory->createResourceTabViewBuilder(static::ADD_TABS_VIEW, '/:locale/products/add')
                ->setResourceKey(ProductInterface::RESOURCE_KEY)
                ->addLocales($locales)
                ->setBackView(static::LIST_VIEW),
        );

        // Edit tab container
        $viewCollection->add(
            $this->viewBuilderFactory->createResourceTabViewBuilder(static::EDIT_TABS_VIEW, '/:locale/products/:id')
                ->setResourceKey(ProductInterface::RESOURCE_KEY)
                ->addLocales($locales)
                ->setBackView(static::LIST_VIEW)
                ->setTitleProperty('title'),
        );

        // Products send no `_permissions`, so the factory's default publish condition is always true.
        // Without `live` the publish entries must be hidden here, or Publish answers 403.
        $workflowToolbarActions = $this->contentViewBuilderFactory->getWorkflowTransitionRequestToolbarActions(
            ProductInterface::class,
            publishVisibleCondition: $this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::LIVE)
                ? '(!_permissions || _permissions.live)'
                : 'false',
        );

        // Details form — add mode
        $addToolbarActions = [$workflowToolbarActions['save']];
        $viewCollection->add(
            $this->viewBuilderFactory->createFormViewBuilder(static::ADD_TABS_VIEW . '.details', '/details')
                ->setResourceKey(ProductInterface::RESOURCE_KEY)
                ->setFormKey(ProductInterface::FORM_KEY)
                ->setTabTitle('sulu_admin.details')
                ->setTabOrder(10)
                ->addToolbarActions($addToolbarActions)
                ->setEditView(static::EDIT_TABS_VIEW)
                ->setParent(static::ADD_TABS_VIEW),
        );

        // Details form — edit mode
        $editToolbarActions = [$workflowToolbarActions['save'], $workflowToolbarActions['approval']];
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::DELETE)) {
            $editToolbarActions[] = new ToolbarAction('sulu_admin.delete');
        }
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::LIVE)) {
            $editToolbarActions[] = new DropdownToolbarAction(
                'sulu_admin.edit',
                'su-pen',
                [
                    new ToolbarAction(
                        'sulu_admin.delete_draft',
                        ['visible_condition' => '(!_permissions || _permissions.live)']
                    ),
                    new ToolbarAction(
                        'sulu_admin.set_unpublished',
                        ['visible_condition' => '(!_permissions || _permissions.live)']
                    ),
                ]
            );
        }
        $viewCollection->add(
            $this->viewBuilderFactory->createPreviewFormViewBuilder(static::EDIT_TABS_VIEW . '.details', '/details')
                ->setResourceKey(ProductInterface::RESOURCE_KEY)
                ->setPreviewCondition('workflowPlace != null')
                ->setFormKey(ProductInterface::FORM_KEY)
                ->setTabTitle('sulu_admin.details')
                ->setTabOrder(10)
                // the details schema needs the product to scope itself to its own family
                ->addRouterAttributesToFormMetadata(['id'])
                ->addToolbarActions($editToolbarActions)
                ->setParent(static::EDIT_TABS_VIEW),
        );

        $this->addVariantViews($viewCollection, $locales, $addToolbarActions, $editToolbarActions);

        $viewCollection->add($this->createDocumentsListView(static::EDIT_TABS_VIEW));

        // Associations form — edit mode only
        if ([] !== $this->associationTypeRegistry->getTypes()) {
            $viewCollection->add(
                $this->viewBuilderFactory->createFormViewBuilder(static::EDIT_TABS_VIEW . '.associations', '/associations')
                    ->setResourceKey(ProductInterface::RESOURCE_KEY)
                    ->setFormKey('product_associations')
                    ->setTabTitle('sulu_product.associations')
                    ->setTitleVisible(true)
                    ->setTabOrder(30)
                    ->addRouterAttributesToFormMetadata(['id'])
                    ->addToolbarActions($editToolbarActions)
                    ->setParent(static::EDIT_TABS_VIEW),
            );
        }

        // Activity tab (added by activityViewBuilderFactory if it has permission)
        $insightsViewName = static::EDIT_TABS_VIEW . '.insights';
        if ($viewCollection->has($insightsViewName) && $this->activityViewBuilderFactory->hasActivityListPermission()) {
            $viewCollection->add(
                $this->activityViewBuilderFactory
                    ->createActivityListViewBuilder(
                        $insightsViewName . '.activity',
                        '/activities',
                        ProductInterface::RESOURCE_KEY,
                    )
                    ->setParent($insightsViewName),
            );
        }
    }

    /**
     * The toolbar actions come from the contact bundle, which lists, adds and removes the media of a contact or account
     * the same way. They read the product from the `contactId` list option.
     */
    private function createDocumentsListView(string $parentView): ViewBuilderInterface
    {
        $toolbarActions = [];
        $itemActions = [];

        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::EDIT)) {
            $toolbarActions[] = new ToolbarAction('sulu_contact.add_media');
            $toolbarActions[] = new ToolbarAction('sulu_contact.delete_media');
        }

        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::VIEW)) {
            $itemActions[] = new ListItemAction('link', ['icon' => 'su-download', 'link_property' => 'url']);
        }

        return $this->viewBuilderFactory
            ->createListViewBuilder($parentView . '.documents', '/documents')
            ->setResourceKey('product_media')
            ->setListKey('media')
            ->setUserSettingsKey('product_media')
            ->setTabTitle('sulu_product.documents_tab')
            ->setTabOrder(25)
            ->addListAdapters(['table'])
            ->addRouterAttributesToListRequest(['id' => 'contactId'])
            ->addToolbarActions($toolbarActions)
            ->addItemActions($itemActions)
            ->setParent($parentView);
    }

    /**
     * @param string[] $locales
     * @param ToolbarAction[] $addToolbarActions
     * @param ToolbarAction[] $editToolbarActions
     */
    private function addVariantViews(ViewCollection $viewCollection, array $locales, array $addToolbarActions, array $editToolbarActions): void
    {
        $variantsView = static::EDIT_TABS_VIEW . '.variants';

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createViewOverlayListViewBuilder($variantsView, '/variants')
                ->setResourceKey(ProductInterface::LIST_KEY_VARIANTS)
                ->setListKey(ProductInterface::LIST_KEY_VARIANTS)
                ->addListAdapters(['table'])
                ->setTabTitle('sulu_product.variants')
                ->setTabOrder(20)
                ->setTabCondition(\sprintf("type == '%s'", ProductInterface::TYPE_PRODUCT_WITH_VARIANTS))
                ->addRouterAttributesToListRequest(['id' => 'parentId'])
                ->addRouterAttributesToOverlayFormRequest(['id' => 'productId'])
                ->setAddOverlayView(static::VARIANT_ADD_TABS_VIEW)
                ->setEditOverlayView(static::VARIANT_EDIT_TABS_VIEW)
                ->addToolbarActions($this->getVariantListToolbarActions())
                ->setParent(static::EDIT_TABS_VIEW),
        );

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createResourceTabViewBuilder(static::VARIANT_ADD_TABS_VIEW, '/:locale/products/:productId/add-variant')
                ->setResourceKey(ProductInterface::LIST_KEY_VARIANTS)
                ->addLocales($locales)
                ->setBackView($variantsView)
                ->addRouterAttributesToBackView(['productId' => 'id']),
        );

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createResourceTabViewBuilder(static::VARIANT_EDIT_TABS_VIEW, '/:locale/products/:productId/variants/:id')
                ->setResourceKey(ProductInterface::LIST_KEY_VARIANTS)
                ->addLocales($locales)
                ->setBackView($variantsView)
                ->addRouterAttributesToBackView(['productId' => 'id'])
                ->setTitleProperty('title'),
        );

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createFormViewBuilder(static::VARIANT_ADD_TABS_VIEW . '.details', '/details')
                ->setResourceKey(ProductInterface::LIST_KEY_VARIANTS)
                ->setFormKey(ProductInterface::FORM_KEY_VARIANT)
                ->setTabTitle('sulu_admin.details')
                ->addRouterAttributesToFormRequest(['productId' => 'parentId'])
                ->addRouterAttributesToFormMetadata(['productId' => 'parentId'])
                ->addToolbarActions($addToolbarActions)
                ->setEditView(static::VARIANT_EDIT_TABS_VIEW)
                ->addRouterAttributesToEditView(['productId'])
                ->setParent(static::VARIANT_ADD_TABS_VIEW),
        );

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createFormViewBuilder(static::VARIANT_EDIT_TABS_VIEW . '.details', '/details')
                ->setResourceKey(ProductInterface::LIST_KEY_VARIANTS)
                ->setFormKey(ProductInterface::FORM_KEY_VARIANT)
                ->setTabTitle('sulu_admin.details')
                ->addRouterAttributesToFormRequest(['productId' => 'parentId'])
                ->addRouterAttributesToFormMetadata(['productId' => 'parentId'])
                ->addToolbarActions($editToolbarActions)
                ->setParent(static::VARIANT_EDIT_TABS_VIEW),
        );

        $viewCollection->add(
            $this->createDocumentsListView(static::VARIANT_EDIT_TABS_VIEW)
                // the surrounding resource tabs read it to load the variant while this tab is open
                ->setOption('routerAttributesToFormRequest', ['productId' => 'parentId']),
        );

        $this->addVariantInsightsViews($viewCollection);
    }

    private function addVariantInsightsViews(ViewCollection $viewCollection): void
    {
        $insightsView = static::VARIANT_EDIT_TABS_VIEW . '.insights';

        // Plain tabs, because resource tabs would load the variant again without its `parentId`.
        $viewCollection->add(
            $this->viewBuilderFactory
                ->createTabViewBuilder($insightsView, '/insights')
                ->setTabTitle('sulu_admin.insights')
                ->setTabOrder(6144)
                // the surrounding resource tabs read it to load the variant while this tab is open
                ->setOption('routerAttributesToFormRequest', ['productId' => 'parentId'])
                ->setParent(static::VARIANT_EDIT_TABS_VIEW),
        );

        $viewCollection->add(
            $this->viewBuilderFactory
                ->createListViewBuilder($insightsView . '.versions', '/versions')
                ->setTabTitle('sulu_admin.versions')
                ->setResourceKey(ProductInterface::LIST_KEY_VERSIONS)
                ->setListKey(ProductInterface::LIST_KEY_VERSIONS)
                ->addListAdapters(['table'])
                ->addAdapterOptions(['table' => ['skin' => 'flat']])
                ->disableTabGap()
                ->disableSearching()
                ->disableSelection()
                ->disableColumnOptions()
                ->disableFiltering()
                ->addRouterAttributesToListRequest(['id'])
                ->addItemActions([
                    new ListItemAction('restore_version', [
                        'success_view' => static::VARIANT_EDIT_TABS_VIEW,
                        'router_attributes_to_success_view' => ['productId'],
                    ]),
                ])
                ->setParent($insightsView),
        );

        // plain tabs evaluate no tab condition, so the tab is only added while a request workflow covers products
        if ([] !== $this->requestWorkflowResolver->resolveTemplateKeysWithWorkflow(ProductInterface::RESOURCE_KEY, ProductInterface::TEMPLATE_TYPE)) {
            $viewCollection->add(
                $this->viewBuilderFactory
                    ->createListViewBuilder($insightsView . '.workflow_transition_requests', '/workflow-transition-requests')
                    ->setTabTitle('sulu_content.workflow_transition_request.requests_for_publishing')
                    ->setTabOrder(6145)
                    ->setResourceKey('workflow_transition_requests')
                    ->setListKey('workflow_transition_requests')
                    ->addListAdapters(['table'])
                    ->addAdapterOptions(['table' => ['skin' => 'flat']])
                    ->disableTabGap()
                    ->disableSearching()
                    ->disableSelection()
                    ->disableColumnOptions()
                    ->disableFiltering()
                    ->addRequestParameters(['resourceKey' => ProductInterface::RESOURCE_KEY])
                    ->addRouterAttributesToListRequest(['id' => 'resourceId', 'locale'])
                    ->addItemActions([new ListItemAction('review_workflow_transition_request')])
                    ->setParent($insightsView),
            );
        }

        if ($this->activityViewBuilderFactory->hasActivityListPermission()) {
            $viewCollection->add(
                $this->activityViewBuilderFactory
                    ->createActivityListViewBuilder(
                        $insightsView . '.activity',
                        '/activities',
                        ProductInterface::RESOURCE_KEY,
                    )
                    ->setParent($insightsView),
            );
        }
    }

    /**
     * @return ToolbarAction[]
     */
    private function getVariantListToolbarActions(): array
    {
        $toolbarActions = [];
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::ADD)) {
            $toolbarActions[] = new ToolbarAction('sulu_admin.add');
        }
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::DELETE)) {
            $toolbarActions[] = new ToolbarAction('sulu_admin.delete');
        }
        if ($this->securityChecker->hasPermission(static::SECURITY_CONTEXT, PermissionTypes::LIVE)) {
            $toolbarActions[] = new ToolbarAction('sulu_admin.publishing');
        }

        return $toolbarActions;
    }

    public function getSecurityContexts(): array
    {
        return [
            'Sulu' => [
                'Product' => [
                    static::SECURITY_CONTEXT => [
                        PermissionTypes::VIEW,
                        PermissionTypes::ADD,
                        PermissionTypes::EDIT,
                        PermissionTypes::DELETE,
                        PermissionTypes::LIVE,
                        PermissionTypes::REVIEW,
                    ],
                ],
            ],
        ];
    }
}
