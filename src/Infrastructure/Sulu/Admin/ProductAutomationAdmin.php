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

use Sulu\Bundle\AdminBundle\Admin\Admin;
use Sulu\Bundle\AdminBundle\Admin\View\ResourceTabViewBuilderInterface;
use Sulu\Bundle\AdminBundle\Admin\View\ViewCollection;
use Sulu\Bundle\AutomationBundle\Admin\AutomationAdmin;
use Sulu\Bundle\AutomationBundle\Admin\View\AutomationViewBuilderFactoryInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Product\Domain\Model\ProductInterface;

/**
 * Adds the automation tab to products and variants. Only registered when sulu/automation-bundle is installed.
 *
 * @final
 *
 * @internal
 */
class ProductAutomationAdmin extends Admin
{
    /**
     * The views of the product admin have to exist before the tabs are added to them.
     */
    public static function getPriority(): int
    {
        return ProductAdmin::getPriority() - 1;
    }

    public function __construct(
        private AutomationViewBuilderFactoryInterface $automationViewBuilderFactory,
        private SecurityCheckerInterface $securityChecker,
    ) {
    }

    public function configureViews(ViewCollection $viewCollection): void
    {
        if (!$this->securityChecker->hasPermission(AutomationAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)) {
            return;
        }

        foreach ([ProductAdmin::EDIT_TABS_VIEW, ProductAdmin::VARIANT_EDIT_TABS_VIEW] as $editTabsView) {
            if (!$viewCollection->has($editTabsView)) {
                continue;
            }

            $viewCollection->add(
                $this->automationViewBuilderFactory->createTaskListViewBuilder(
                    $editTabsView . '.automation',
                    '/automation',
                    ProductInterface::class,
                    $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE),
                )
                    ->setTabOrder(4096)
                    ->setParent($editTabsView),
            );

            $tabs = $viewCollection->get($editTabsView);
            if (ProductAdmin::VARIANT_EDIT_TABS_VIEW === $editTabsView && $tabs instanceof ResourceTabViewBuilderInterface) {
                // A tab of another resource does not get the parent product of the variant otherwise, so the variant could not be loaded.
                $tabs->addRouterAttributesToFormRequest(['productId' => 'parentId']);
            }
        }
    }
}
