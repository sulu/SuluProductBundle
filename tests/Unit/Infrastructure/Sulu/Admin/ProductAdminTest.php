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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\ActivityBundle\Infrastructure\Sulu\Admin\ActivityAdmin;
use Sulu\Bundle\ActivityBundle\Infrastructure\Sulu\Admin\View\ActivityViewBuilderFactory;
use Sulu\Bundle\AdminBundle\Admin\Navigation\NavigationItemCollection;
use Sulu\Bundle\AdminBundle\Admin\View\DropdownToolbarAction;
use Sulu\Bundle\AdminBundle\Admin\View\FormViewBuilder;
use Sulu\Bundle\AdminBundle\Admin\View\ListItemAction;
use Sulu\Bundle\AdminBundle\Admin\View\ListViewBuilder;
use Sulu\Bundle\AdminBundle\Admin\View\PreviewFormViewBuilder;
use Sulu\Bundle\AdminBundle\Admin\View\ToolbarAction;
use Sulu\Bundle\AdminBundle\Admin\View\ViewBuilderFactory;
use Sulu\Bundle\AdminBundle\Admin\View\ViewCollection;
use Sulu\Bundle\MediaBundle\Admin\MediaAdmin;
use Sulu\Bundle\PreviewBundle\Preview\Object\PreviewObjectProviderRegistry;
use Sulu\Component\Localization\Manager\LocalizationManagerInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Content\Application\ContentMetadataInspector\ContentMetadataInspectorInterface;
use Sulu\Content\Application\RequestWorkflow\RequestWorkflowResolverInterface;
use Sulu\Content\Application\Security\WorkflowTransitionRequestSecurityContextResolverInterface;
use Sulu\Content\Infrastructure\Sulu\Admin\ContentViewBuilderFactory;
use Sulu\Content\Infrastructure\Sulu\Admin\ContentViewBuilderFactoryInterface;
use Sulu\Product\Domain\Association\ProductAssociationTypeRegistry;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeGroupAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductFamilyAdmin;

#[CoversClass(ProductAdmin::class)]
class ProductAdminTest extends TestCase
{
    use ProphecyTrait;

    private ViewBuilderFactory $viewBuilderFactory;

    /** @var ObjectProphecy<SecurityCheckerInterface> */
    private ObjectProphecy $securityChecker;

    /** @var ObjectProphecy<RequestWorkflowResolverInterface> */
    private ObjectProphecy $requestWorkflowResolver;

    /** @var ObjectProphecy<LocalizationManagerInterface> */
    private ObjectProphecy $localizationManager;

    private ActivityViewBuilderFactory $activityViewBuilderFactory;

    private ProductAdmin $admin;

    protected function setUp(): void
    {
        $this->viewBuilderFactory = new ViewBuilderFactory();
        $this->securityChecker = $this->prophesize(SecurityCheckerInterface::class);
        $this->securityChecker->hasPermission(MediaAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(true);
        $this->localizationManager = $this->prophesize(LocalizationManagerInterface::class);
        $this->localizationManager->getLocales()->willReturn(['en', 'de']);
        $this->activityViewBuilderFactory = new ActivityViewBuilderFactory(
            $this->viewBuilderFactory,
            $this->securityChecker->reveal(),
        );

        $this->requestWorkflowResolver = $this->prophesize(RequestWorkflowResolverInterface::class);
        $this->requestWorkflowResolver->resolveTemplateKeysWithWorkflow(Argument::cetera())->willReturn(['default']);
        $this->requestWorkflowResolver->hasDefaultTemplateWorkflow(Argument::cetera())->willReturn(true);

        $this->admin = new ProductAdmin(
            $this->viewBuilderFactory,
            $this->securityChecker->reveal(),
            $this->localizationManager->reveal(),
            $this->activityViewBuilderFactory,
            new ProductAssociationTypeRegistry([]),
            $this->createContentViewBuilderFactory(),
            $this->requestWorkflowResolver->reveal(),
        );
    }

    private function createContentViewBuilderFactory(): ContentViewBuilderFactoryInterface
    {
        $inspector = $this->prophesize(ContentMetadataInspectorInterface::class);
        $inspector->getDimensionContentClass(ProductInterface::class)->willReturn(ProductDimensionContent::class);

        return new ContentViewBuilderFactory(
            $this->viewBuilderFactory,
            new PreviewObjectProviderRegistry([]),
            $inspector->reveal(),
            $this->securityChecker->reveal(),
            $this->requestWorkflowResolver->reveal(),
            $this->prophesize(WorkflowTransitionRequestSecurityContextResolverInterface::class)->reveal(),
            [],
        );
    }

    public function testConfigureNavigationItemsEmpty(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $this->assertSame([], $collection->all());
    }

    public function testConfigureNavigationItemsBothChildren(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $this->assertCount(2, $parent->getChildren());
        $this->assertSame('su-industry', $parent->getIcon());
    }

    public function testConfigureNavigationItemsOnlyProducts(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $this->assertCount(1, $parent->getChildren());
    }

    public function testConfigureNavigationItemsAddsAttributeGroupsChild(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $children = $parent->getChildren();
        $this->assertCount(1, $children);
        $child = \reset($children);
        $this->assertSame(AttributeGroupAdmin::LIST_VIEW, $child->getView());
    }

    public function testConfigureNavigationItemsAllThreeChildren(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $this->assertCount(3, $parent->getChildren());
    }

    public function testConfigureNavigationItemsAddsProductFamiliesChildAfterAttributeGroups(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $children = $parent->getChildren();
        $this->assertCount(2, $children);
        $this->assertSame(AttributeGroupAdmin::LIST_VIEW, $children[0]->getView());
        $this->assertSame(ProductFamilyAdmin::LIST_VIEW, $children[1]->getView());
    }

    public function testConfigureNavigationItemsAllFourChildren(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(AttributeGroupAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductFamilyAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);

        $collection = new NavigationItemCollection();
        $this->admin->configureNavigationItems($collection);

        $items = $collection->all();
        $this->assertCount(1, $items);
        $parent = \reset($items);
        $this->assertCount(4, $parent->getChildren());
    }

    public function testGetSecurityContexts(): void
    {
        $contexts = $this->admin->getSecurityContexts();

        $this->assertSame([
            PermissionTypes::VIEW,
            PermissionTypes::ADD,
            PermissionTypes::EDIT,
            PermissionTypes::DELETE,
            PermissionTypes::LIVE,
            PermissionTypes::REVIEW,
        ], $contexts['Sulu']['Product'][ProductAdmin::SECURITY_CONTEXT]);
    }

    public function testConfigureViewsWithoutEditPermission(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertCount(0, $viewCollection->all());
    }

    public function testConfigureViewsWithFullPermissions(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertCount(15, $viewCollection->all());
        $this->assertTrue($viewCollection->has(ProductAdmin::LIST_VIEW));
        $this->assertTrue($viewCollection->has(ProductAdmin::ADD_TABS_VIEW));
        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW));
        $this->assertTrue($viewCollection->has(ProductAdmin::ADD_TABS_VIEW . '.details'));
        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.details'));
        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.variants'));
        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.documents'));
        $this->assertFalse($viewCollection->has(ProductAdmin::ADD_TABS_VIEW . '.documents'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_ADD_TABS_VIEW));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_ADD_TABS_VIEW . '.details'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights.versions'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.documents'));
        $this->assertFalse($viewCollection->has(ProductAdmin::VARIANT_ADD_TABS_VIEW . '.documents'));

        $listView = $viewCollection->get(ProductAdmin::LIST_VIEW)->getView();
        $this->assertSame(['excludeVariants' => true], $listView->getOption('requestParameters'));
        $this->assertSame(['excludeVariants' => true], $listView->getOption('metadataRequestParameters'));
    }

    public function testDocumentsEditViewListsTheMediaOfTheProduct(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $view = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.documents')->getView();
        $this->assertSame(ListViewBuilder::TYPE, $view->getType());
        $this->assertSame('product_media', $view->getOption('resourceKey'));
        $this->assertSame('media', $view->getOption('listKey'));
        $this->assertSame(['id' => 'contactId'], $view->getOption('routerAttributesToListRequest'));
        $this->assertSame(ProductAdmin::EDIT_TABS_VIEW, $view->getParent());

        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $view->getOption('toolbarActions');
        $this->assertSame(
            ['sulu_contact.add_media', 'sulu_contact.delete_media'],
            \array_map(static fn (ToolbarAction $action): string => $action->getType(), $toolbarActions),
        );

        /** @var ListItemAction[] $itemActions */
        $itemActions = $view->getOption('itemActions');
        $this->assertSame(['link'], \array_map(static fn (ListItemAction $action): string => $action->getType(), $itemActions));
    }

    public function testDocumentsTabsNeedThePermissionToSeeMedia(): void
    {
        $this->securityChecker->hasPermission(MediaAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.details'));
        $this->assertFalse($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.documents'));
        $this->assertFalse($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.documents'));
    }

    public function testVariantDocumentsEditViewListsTheMediaOfTheVariant(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: false, delete: false, live: false);

        $view = $viewCollection->get(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.documents')->getView();
        $this->assertSame(ListViewBuilder::TYPE, $view->getType());
        $this->assertSame('product_media', $view->getOption('resourceKey'));
        $this->assertSame(['id' => 'contactId'], $view->getOption('routerAttributesToListRequest'));
        $this->assertSame(ProductAdmin::VARIANT_EDIT_TABS_VIEW, $view->getParent());
    }

    public function testDetailsEditViewRendersPreview(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $editView = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.details')->getView();
        $this->assertSame(PreviewFormViewBuilder::TYPE, $editView->getType());
        // the preview object provider is registered for the product resource key, so the view
        // needs no separate preview resource key
        $this->assertNull($editView->getOption('previewResourceKey'));
        $this->assertSame('workflowPlace != null', $editView->getOption('previewCondition'));
        $this->assertSame(
            ['id'],
            $editView->getOption('routerAttributesToFormMetadata'),
            'the details schema scopes itself to the product\'s own family',
        );

        // nothing to preview before the product exists
        $addView = $viewCollection->get(ProductAdmin::ADD_TABS_VIEW . '.details')->getView();
        $this->assertSame(FormViewBuilder::TYPE, $addView->getType());
    }

    public function testConfigureViewsAddsVariantsTabView(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $variantsViewName = ProductAdmin::EDIT_TABS_VIEW . '.variants';
        $this->assertTrue($viewCollection->has($variantsViewName));

        $view = $viewCollection->get($variantsViewName)->getView();
        $this->assertSame('product_variants', $view->getOption('resourceKey'));
        $this->assertSame('product_variants', $view->getOption('listKey'));
        $this->assertSame("type == 'product_with_variants'", $view->getOption('tabCondition'));
        $this->assertSame(['id' => 'parentId'], $view->getOption('routerAttributesToListRequest'));
        $this->assertSame(['id' => 'productId'], $view->getOption('routerAttributesToOverlayFormRequest'));
        $this->assertSame(ProductAdmin::VARIANT_ADD_TABS_VIEW, $view->getOption('addOverlayView'));
        $this->assertSame(ProductAdmin::VARIANT_EDIT_TABS_VIEW, $view->getOption('editOverlayView'));
        $this->assertSame(ProductAdmin::EDIT_TABS_VIEW, $view->getParent());
    }

    public function testConfigureViewsAddsVariantTabContainers(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: false, live: false);

        $addTabs = $viewCollection->get(ProductAdmin::VARIANT_ADD_TABS_VIEW)->getView();
        $this->assertSame('/:locale/products/:productId/add-variant', $addTabs->getPath());
        $this->assertSame('product_variants', $addTabs->getOption('resourceKey'));
        $this->assertSame(ProductAdmin::EDIT_TABS_VIEW . '.variants', $addTabs->getOption('backView'));
        $this->assertSame(['productId' => 'id'], $addTabs->getOption('routerAttributesToBackView'));

        $editTabs = $viewCollection->get(ProductAdmin::VARIANT_EDIT_TABS_VIEW)->getView();
        $this->assertSame('/:locale/products/:productId/variants/:id', $editTabs->getPath());
        $this->assertSame('product_variants', $editTabs->getOption('resourceKey'));
        $this->assertSame(ProductAdmin::EDIT_TABS_VIEW . '.variants', $editTabs->getOption('backView'));
        $this->assertSame(['productId' => 'id'], $editTabs->getOption('routerAttributesToBackView'));
        $this->assertSame('title', $editTabs->getOption('titleProperty'), 'The insights tab shows the variant title above its lists.');
    }

    public function testConfigureViewsAddsVariantAddForm(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: true, live: true);

        $view = $viewCollection->get(ProductAdmin::VARIANT_ADD_TABS_VIEW . '.details')->getView();
        $this->assertSame('/details', $view->getPath());
        $this->assertSame('product_variants', $view->getOption('resourceKey'));
        $this->assertSame('product_variant', $view->getOption('formKey'));
        $this->assertSame(['productId' => 'parentId'], $view->getOption('routerAttributesToFormRequest'));
        $this->assertSame(
            ['productId' => 'parentId'],
            $view->getOption('routerAttributesToFormMetadata'),
            "the variant form's JSON schema needs the parent to know the family",
        );
        $this->assertSame(ProductAdmin::VARIANT_EDIT_TABS_VIEW, $view->getOption('editView'));
        $this->assertSame(['productId'], $view->getOption('routerAttributesToEditView'));
        $this->assertSame(ProductAdmin::VARIANT_ADD_TABS_VIEW, $view->getParent());
        $this->assertSame(
            [['sulu_admin.save', ['sulu_admin.save', 'sulu_content.request_for_publish', 'sulu_admin.publish', 'sulu_admin.publish']]],
            $this->describeToolbarActions($viewCollection, ProductAdmin::VARIANT_ADD_TABS_VIEW . '.details'),
        );
    }

    public function testConfigureViewsAddsVariantEditForm(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: true, live: true);

        $view = $viewCollection->get(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details')->getView();
        $this->assertSame('/details', $view->getPath());
        $this->assertSame('product_variants', $view->getOption('resourceKey'));
        $this->assertSame('product_variant', $view->getOption('formKey'));
        $this->assertSame(['productId' => 'parentId'], $view->getOption('routerAttributesToFormRequest'));
        $this->assertSame(['productId' => 'parentId'], $view->getOption('routerAttributesToFormMetadata'));
        $this->assertNull($view->getOption('editView'));
        $this->assertSame(ProductAdmin::VARIANT_EDIT_TABS_VIEW, $view->getParent());
        $this->assertSame(
            [
                ['sulu_admin.save', ['sulu_admin.save', 'sulu_content.request_for_publish', 'sulu_admin.publish', 'sulu_admin.publish']],
                ['sulu_content.review_workflow_transition_request', []],
                ['sulu_admin.delete', []],
                ['sulu_admin.edit', ['sulu_admin.delete_draft', 'sulu_admin.set_unpublished']],
            ],
            $this->describeToolbarActions($viewCollection, ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details'),
        );
    }

    public function testVariantSaveDropdownOffersDraftRequestAndPublish(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: false, live: true);

        $saveDropdown = $this->getToolbarActions($viewCollection, ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details')[0];
        $this->assertInstanceOf(DropdownToolbarAction::class, $saveDropdown);
        $this->assertSame('su-save', $saveDropdown->getOptions()['icon']);

        $entries = $this->getDropdownEntries($saveDropdown);
        $this->assertSame('sulu_admin.save_draft', $entries['save_draft']->getOptions()['label']);
        $this->assertSame(['action' => 'draft'], $entries['save_draft']->getOptions()['options']);
        $this->assertSame('sulu_content.request_for_publish', $entries['request_for_publish']->getType());
        $this->assertSame('sulu_admin.publish', $entries['publish']->getType());
        $this->assertSame('sulu_content.workflow_transition_request.bypass_review_publish', $entries['bypass_review_publish']->getOptions()['label']);
    }

    public function testVariantFormsHideThePublishEntriesWithoutLivePermission(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: true, live: false);

        foreach ([ProductAdmin::VARIANT_ADD_TABS_VIEW, ProductAdmin::VARIANT_EDIT_TABS_VIEW] as $view) {
            $saveDropdown = $this->getToolbarActions($viewCollection, $view . '.details')[0];
            $this->assertInstanceOf(DropdownToolbarAction::class, $saveDropdown);
            $entries = $this->getDropdownEntries($saveDropdown);

            $this->assertStringNotContainsString('false', $this->getVisibleCondition($entries['save_draft']));
            $this->assertStringNotContainsString('false', $this->getVisibleCondition($entries['request_for_publish']));
            $this->assertStringContainsString('(false)', $this->getVisibleCondition($entries['publish']));
            $this->assertStringContainsString('(false)', $this->getVisibleCondition($entries['bypass_review_publish']));
        }

        $this->assertSame(
            [
                ['sulu_admin.save', ['sulu_admin.save', 'sulu_content.request_for_publish', 'sulu_admin.publish', 'sulu_admin.publish']],
                ['sulu_content.review_workflow_transition_request', []],
                ['sulu_admin.delete', []],
            ],
            $this->describeToolbarActions($viewCollection, ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details'),
        );
    }

    public function testVariantEditFormHidesDeleteWithoutDeletePermission(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: false, live: true);

        $this->assertSame(
            [
                ['sulu_admin.save', ['sulu_admin.save', 'sulu_content.request_for_publish', 'sulu_admin.publish', 'sulu_admin.publish']],
                ['sulu_content.review_workflow_transition_request', []],
                ['sulu_admin.edit', ['sulu_admin.delete_draft', 'sulu_admin.set_unpublished']],
            ],
            $this->describeToolbarActions($viewCollection, ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.details'),
        );
    }

    public function testConfigureViewsAddsVariantInsights(): void
    {
        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: true, live: true);

        $insightsViewName = ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights';

        $insights = $viewCollection->get($insightsViewName)->getView();
        $this->assertSame('sulu_admin.tabs', $insights->getType());
        $this->assertSame('sulu_admin.insights', $insights->getOption('tabTitle'));
        $this->assertSame(['productId' => 'parentId'], $insights->getOption('routerAttributesToFormRequest'));
        $this->assertSame(ProductAdmin::VARIANT_EDIT_TABS_VIEW, $insights->getParent());

        $versions = $viewCollection->get($insightsViewName . '.versions')->getView();
        $this->assertSame(ProductInterface::LIST_KEY_VERSIONS, $versions->getOption('resourceKey'));
        $this->assertSame(['id'], $versions->getOption('routerAttributesToListRequest'));
        $this->assertSame($insightsViewName, $versions->getParent());

        /** @var ListItemAction[] $itemActions */
        $itemActions = $versions->getOption('itemActions');
        $this->assertCount(1, $itemActions);
        $this->assertSame('restore_version', $itemActions[0]->getType());
        $this->assertSame([
            'success_view' => ProductAdmin::VARIANT_EDIT_TABS_VIEW,
            'router_attributes_to_success_view' => ['productId'],
        ], $itemActions[0]->getOptions());

        $requests = $viewCollection->get($insightsViewName . '.workflow_transition_requests')->getView();
        $this->assertSame('workflow_transition_requests', $requests->getOption('resourceKey'));
        $this->assertSame(['resourceKey' => ProductInterface::RESOURCE_KEY], $requests->getOption('requestParameters'));
        $this->assertSame(['id' => 'resourceId', 'locale'], $requests->getOption('routerAttributesToListRequest'));
        $this->assertSame($insightsViewName, $requests->getParent());

        $this->assertFalse($viewCollection->has($insightsViewName . '.activity'));
    }

    public function testVariantInsightsListNoRequestsWithoutARequestWorkflow(): void
    {
        $this->requestWorkflowResolver->resolveTemplateKeysWithWorkflow(Argument::cetera())->willReturn([]);
        $this->requestWorkflowResolver->hasDefaultTemplateWorkflow(Argument::cetera())->willReturn(false);

        $viewCollection = $this->configureViewsWithVariantPermissions(add: true, delete: true, live: true);

        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights.versions'));
        $this->assertFalse($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights.workflow_transition_requests'));
    }

    private function configureViewsWithVariantPermissions(bool $add, bool $delete, bool $live): ViewCollection
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn($add);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn($delete);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn($live);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        return $viewCollection;
    }

    /**
     * @return ToolbarAction[]
     */
    private function getToolbarActions(ViewCollection $viewCollection, string $viewName): array
    {
        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get($viewName)->getView()->getOption('toolbarActions');

        return $toolbarActions;
    }

    /**
     * @return array<array-key, ToolbarAction> the core's entries keyed by name, e.g. `save_draft`
     */
    private function getDropdownEntries(DropdownToolbarAction $dropdown): array
    {
        /** @var array<array-key, ToolbarAction> $entries */
        $entries = $dropdown->getOptions()['toolbarActions'];

        return $entries;
    }

    /**
     * @return array<int, array{string, string[]}> the label of a dropdown or the type of an action and, for a dropdown, the types of its entries
     */
    private function describeToolbarActions(ViewCollection $viewCollection, string $viewName): array
    {
        $described = [];
        foreach ($this->getToolbarActions($viewCollection, $viewName) as $toolbarAction) {
            if ($toolbarAction instanceof DropdownToolbarAction) {
                $label = $toolbarAction->getOptions()['label'];
                $this->assertIsString($label);
                $described[] = [
                    $label,
                    \array_values(\array_map(static fn (ToolbarAction $entry): string => $entry->getType(), $this->getDropdownEntries($toolbarAction))),
                ];
                continue;
            }

            $described[] = [$toolbarAction->getType(), []];
        }

        return $described;
    }

    public function testConfigureViewsWithLivePermission(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(true);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.details'));
        $this->assertContains('sulu_admin.publishing', $this->getVariantsToolbarActionTypes($viewCollection));
    }

    public function testConfigureViewsHidesVariantPublishingWithoutLivePermission(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertSame(['sulu_admin.add'], $this->getVariantsToolbarActionTypes($viewCollection));
    }

    public function testConfigureViewsWithDeletePermissionShowsVariantDelete(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(true);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertSame(
            ['sulu_admin.add', 'sulu_admin.delete', 'sulu_admin.publishing'],
            $this->getVariantsToolbarActionTypes($viewCollection),
        );
    }

    /**
     * @return string[]
     */
    private function getVariantsToolbarActionTypes(ViewCollection $viewCollection): array
    {
        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.variants')->getView()->getOption('toolbarActions');

        return \array_map(static fn (ToolbarAction $toolbarAction): string => $toolbarAction->getType(), $toolbarActions);
    }

    public function testConfigureViewsDoesNotRegisterAssociationsTabWithoutConfiguredTypes(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        $this->assertFalse($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.associations'));
    }

    public function testConfigureViewsRegistersAssociationsTabWithConfiguredTypes(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $admin = new ProductAdmin(
            $this->viewBuilderFactory,
            $this->securityChecker->reveal(),
            $this->localizationManager->reveal(),
            $this->activityViewBuilderFactory,
            new ProductAssociationTypeRegistry(['alternative' => ['label' => 'sulu_product.association_type_alternative']]),
            $this->createContentViewBuilderFactory(),
            $this->requestWorkflowResolver->reveal(),
        );

        $viewCollection = new ViewCollection();
        $admin->configureViews($viewCollection);

        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.associations'));
        $this->assertFalse($viewCollection->has(ProductAdmin::ADD_TABS_VIEW . '.associations'));

        $toolbarActions = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.associations')->getView()->getOption('toolbarActions');
        $this->assertNotEmpty($toolbarActions);
    }

    public function testDetailsEditViewHasWorkflowRequestToolbarActions(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.details')->getView()->getOption('toolbarActions');

        $types = \array_map(static fn (ToolbarAction $action): string => $action->getType(), $toolbarActions);
        $this->assertNotContains('sulu_admin.save_with_publishing', $types);
        $this->assertContains('sulu_content.review_workflow_transition_request', $types);

        $save = $toolbarActions[0];
        $this->assertInstanceOf(DropdownToolbarAction::class, $save);
        $this->assertSame('sulu_admin.save', $save->getOptions()['label']);
        /** @var ToolbarAction[] $children */
        $children = $save->getOptions()['toolbarActions'];
        $childTypes = \array_map(static fn (ToolbarAction $action): string => $action->getType(), $children);
        $this->assertContains('sulu_content.request_for_publish', $childTypes);

        foreach ($this->getPublishEntries($children) as $entry) {
            $this->assertStringContainsString('(false)', $this->getVisibleCondition($entry));
        }
    }

    public function testDetailsEditViewShowsPublishEntriesWithLivePermission(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(true);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get(ProductAdmin::EDIT_TABS_VIEW . '.details')->getView()->getOption('toolbarActions');
        /** @var ToolbarAction[] $children */
        $children = $toolbarActions[0]->getOptions()['toolbarActions'];

        $entries = $this->getPublishEntries($children);
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertStringContainsString('_permissions.live', $this->getVisibleCondition($entry));
            $this->assertStringNotContainsString('(false)', $this->getVisibleCondition($entry));
        }
    }

    public function testDetailsAddViewHasWorkflowRequestToolbarActions(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get(ProductAdmin::ADD_TABS_VIEW . '.details')->getView()->getOption('toolbarActions');

        $this->assertCount(1, $toolbarActions);
        $save = $toolbarActions[0];
        $this->assertInstanceOf(DropdownToolbarAction::class, $save);
        /** @var ToolbarAction[] $children */
        $children = $save->getOptions()['toolbarActions'];
        $childTypes = \array_map(static fn (ToolbarAction $action): string => $action->getType(), $children);
        $this->assertContains('sulu_content.request_for_publish', $childTypes);

        foreach ($this->getPublishEntries($children) as $entry) {
            $this->assertStringContainsString('(false)', $this->getVisibleCondition($entry));
        }
    }

    public function testDetailsAddViewShowsPublishEntriesWithLivePermission(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(true);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);

        $viewCollection = new ViewCollection();
        $this->admin->configureViews($viewCollection);

        /** @var ToolbarAction[] $toolbarActions */
        $toolbarActions = $viewCollection->get(ProductAdmin::ADD_TABS_VIEW . '.details')->getView()->getOption('toolbarActions');
        /** @var ToolbarAction[] $children */
        $children = $toolbarActions[0]->getOptions()['toolbarActions'];

        foreach ($this->getPublishEntries($children) as $entry) {
            $this->assertStringContainsString('_permissions.live', $this->getVisibleCondition($entry));
            $this->assertStringNotContainsString('(false)', $this->getVisibleCondition($entry));
        }
    }

    private function getVisibleCondition(ToolbarAction $action): string
    {
        $condition = $action->getOptions()['visible_condition'] ?? null;
        $this->assertIsString($condition);

        return $condition;
    }

    /**
     * @param ToolbarAction[] $children
     *
     * @return ToolbarAction[]
     */
    private function getPublishEntries(array $children): array
    {
        $entries = \array_values(\array_filter(
            $children,
            static fn (ToolbarAction $action): bool => 'sulu_admin.publish' === $action->getType()
                || ('sulu_admin.save' === $action->getType() && 'sulu_admin.save_publish' === ($action->getOptions()['label'] ?? null)),
        ));
        $this->assertCount(2, $entries);

        return $entries;
    }

    public function testConfigureViewsWithActivityInsightsView(): void
    {
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::ADD)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::DELETE)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(false);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(false);
        $this->securityChecker->hasPermission(ActivityAdmin::SECURITY_CONTEXT, PermissionTypes::VIEW)->willReturn(true);

        $insightsViewName = ProductAdmin::EDIT_TABS_VIEW . '.insights';

        $viewCollection = new ViewCollection();
        $viewCollection->add(
            $this->viewBuilderFactory->createResourceTabViewBuilder($insightsViewName, '/insights'),
        );

        $this->admin->configureViews($viewCollection);

        $this->assertTrue($viewCollection->has($insightsViewName . '.activity'));

        $variantActivity = $viewCollection->get(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.insights.activity')->getView();
        $this->assertSame(['resourceKey' => ProductInterface::RESOURCE_KEY], $variantActivity->getOption('requestParameters'));
        $this->assertSame(['id' => 'resourceId'], $variantActivity->getOption('routerAttributesToListRequest'));
    }
}
