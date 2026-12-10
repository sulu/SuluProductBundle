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
use Sulu\Bundle\AdminBundle\Admin\View\FormOverlayListViewBuilderInterface;
use Sulu\Bundle\AdminBundle\Admin\View\ViewBuilderFactory;
use Sulu\Bundle\AdminBundle\Admin\View\ViewCollection;
use Sulu\Bundle\AutomationBundle\Admin\AutomationAdmin;
use Sulu\Bundle\AutomationBundle\Admin\View\AutomationViewBuilderFactory;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAutomationAdmin;

#[CoversClass(ProductAutomationAdmin::class)]
class ProductAutomationAdminTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<SecurityCheckerInterface> */
    private ObjectProphecy $securityChecker;

    protected function setUp(): void
    {
        $this->securityChecker = $this->prophesize(SecurityCheckerInterface::class);
        $this->securityChecker->hasPermission(Argument::cetera())->willReturn(false);
    }

    public function testRunsAfterTheProductAdmin(): void
    {
        $this->assertLessThan(ProductAdmin::getPriority(), ProductAutomationAdmin::getPriority());
    }

    public function testAddsTheTabToProductAndVariant(): void
    {
        $this->securityChecker->hasPermission(AutomationAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);
        $this->securityChecker->hasPermission(ProductAdmin::SECURITY_CONTEXT, PermissionTypes::LIVE)->willReturn(true);

        $viewCollection = $this->configureViews(true, $addable);

        foreach ([ProductAdmin::EDIT_TABS_VIEW, ProductAdmin::VARIANT_EDIT_TABS_VIEW] as $editTabsView) {
            $view = $viewCollection->get($editTabsView . '.automation')->getView();

            $this->assertSame($editTabsView, $view->getParent());
            $this->assertSame('/automation', $view->getPath());
        }

        $this->assertSame([ProductInterface::class => true], $addable);
        $this->assertSame(
            ['productId' => 'parentId'],
            $viewCollection->get(ProductAdmin::VARIANT_EDIT_TABS_VIEW)->getView()->getOption('routerAttributesToFormRequest'),
        );
        $this->assertNull($viewCollection->get(ProductAdmin::EDIT_TABS_VIEW)->getView()->getOption('routerAttributesToFormRequest'));
    }

    public function testAddIsRemovedWithoutLivePermission(): void
    {
        $this->securityChecker->hasPermission(AutomationAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);

        $this->configureViews(true, $addable);

        $this->assertSame([ProductInterface::class => false], $addable);
    }

    public function testAddsNothingWithoutAutomationPermission(): void
    {
        $viewCollection = $this->configureViews(true, $addable);

        $this->assertFalse($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.automation'));
        $this->assertFalse($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.automation'));
    }

    public function testSkipsViewsThatDoNotExist(): void
    {
        $this->securityChecker->hasPermission(AutomationAdmin::SECURITY_CONTEXT, PermissionTypes::EDIT)->willReturn(true);

        $viewCollection = $this->configureViews(false, $addable);

        $this->assertFalse($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.automation'));
        $this->assertSame([], $addable);
    }

    /**
     * @param array<string, bool>|null $addable
     */
    private function configureViews(bool $withProductViews, ?array &$addable): ViewCollection
    {
        $recorder = new class(new ViewBuilderFactory()) extends AutomationViewBuilderFactory {
            /** @var array<string, bool> */
            public array $flags = [];

            public function createTaskListViewBuilder(string $name, string $path, string $entityClass /* , bool $addable = true */): FormOverlayListViewBuilderInterface
            {
                $this->flags[$entityClass] = \func_get_arg(3);

                return parent::createTaskListViewBuilder(...\func_get_args());
            }
        };

        $viewBuilderFactory = new ViewBuilderFactory();
        $viewCollection = new ViewCollection();
        if ($withProductViews) {
            $viewCollection->add($viewBuilderFactory->createResourceTabViewBuilder(ProductAdmin::EDIT_TABS_VIEW, '/products/:id')->setResourceKey('products'));
            $viewCollection->add($viewBuilderFactory->createResourceTabViewBuilder(ProductAdmin::VARIANT_EDIT_TABS_VIEW, '/variants/:id')->setResourceKey('product_variants'));
        }

        (new ProductAutomationAdmin($recorder, $this->securityChecker->reveal()))->configureViews($viewCollection);
        $addable = $recorder->flags;

        return $viewCollection;
    }
}
