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

namespace Sulu\Product\Tests\Functional\Integration;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sulu\Bundle\AdminBundle\Admin\View\ViewCollection;
use Sulu\Bundle\AutomationBundle\Exception\TaskPermissionDeniedException;
use Sulu\Bundle\AutomationBundle\Security\TaskPermissionChecker;
use Sulu\Bundle\SecurityBundle\Entity\Permission;
use Sulu\Bundle\SecurityBundle\Entity\Role;
use Sulu\Bundle\SecurityBundle\Entity\User;
use Sulu\Bundle\SecurityBundle\Entity\UserRole;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAutomationAdmin;
use Sulu\Product\Infrastructure\Sulu\Automation\ProductPublishTaskHandler;
use Sulu\Product\Infrastructure\Sulu\Automation\ProductUnpublishTaskHandler;
use Sulu\Product\Infrastructure\Symfony\HttpKernel\SuluProductBundle;
use Task\TaskBundle\Handler\TaskHandlerFactory;

/**
 * Runs in separate processes: a second kernel in the PHPUnit process would load the webspace cache class again.
 */
#[CoversClass(SuluProductBundle::class)]
#[RunTestsInSeparateProcesses]
class ProductAutomationTest extends SuluTestCase
{
    private EntityManagerInterface $entityManager;

    /**
     * @return array<string, mixed>
     */
    protected static function getKernelConfiguration(): array
    {
        return ['environment' => 'test_automation'];
    }

    protected function setUp(): void
    {
        $this->purgeDatabase();
        $this->entityManager = $this->getContainer()->get('doctrine.orm.entity_manager');
        $this->getContainer()->get('security.token_storage')->setToken(null);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    public function testTheHandlersAreRegisteredAtTheTaskBundle(): void
    {
        /** @var TaskHandlerFactory $factory */
        $factory = $this->getContainer()->get('task.handler.factory');
        $handlers = $factory->getHandlers();

        $this->assertInstanceOf(ProductPublishTaskHandler::class, $handlers[ProductPublishTaskHandler::class] ?? null);
        $this->assertInstanceOf(ProductUnpublishTaskHandler::class, $handlers[ProductUnpublishTaskHandler::class] ?? null);
    }

    public function testTheAutomationTabIsAddedToProductAndVariant(): void
    {
        $admin = $this->getContainer()->get('sulu_product.product_automation_admin');
        $this->assertInstanceOf(ProductAutomationAdmin::class, $admin);

        $viewCollection = new ViewCollection();
        $this->getContainer()->get('sulu_product.product_admin')->configureViews($viewCollection);
        $admin->configureViews($viewCollection);

        $this->assertTrue($viewCollection->has(ProductAdmin::EDIT_TABS_VIEW . '.automation'));
        $this->assertTrue($viewCollection->has(ProductAdmin::VARIANT_EDIT_TABS_VIEW . '.automation'));
    }

    public function testUserWithLiveMayRun(): void
    {
        $user = $this->createUser('publisher', $this->mask(PermissionTypes::VIEW, PermissionTypes::LIVE));

        $this->checker()->checkUser($user->getId(), ProductPublishTaskHandler::class, ProductInterface::class, 'product-uuid', 'en');
        $this->checker()->checkUser($user->getId(), ProductUnpublishTaskHandler::class, ProductInterface::class, 'variant-uuid', 'en');

        $this->addToAssertionCount(1);
    }

    public function testUserWithoutLiveMayNotRun(): void
    {
        $user = $this->createUser('editor', $this->mask(PermissionTypes::VIEW, PermissionTypes::EDIT));

        $this->expectException(TaskPermissionDeniedException::class);

        $this->checker()->checkUser($user->getId(), ProductPublishTaskHandler::class, ProductInterface::class, 'product-uuid', 'en');
    }

    private function checker(): TaskPermissionChecker
    {
        $checker = $this->getContainer()->get('sulu_automation.task_permission_checker');
        $this->assertInstanceOf(TaskPermissionChecker::class, $checker);

        return $checker;
    }

    private function mask(string ...$permissionTypes): int
    {
        $masks = $this->getContainer()->getParameter('sulu_security.permissions');

        return \array_sum(\array_map(static fn (string $type): int => $masks[$type], $permissionTypes));
    }

    private function createUser(string $username, int $permissions): User
    {
        $role = (new Role())->setName($username)->setSystem('Sulu');
        $role->addPermission((new Permission())->setContext(ProductAdmin::SECURITY_CONTEXT)->setPermissions($permissions));

        $user = (new User())
            ->setUsername($username)
            ->setPassword('secret')
            ->setSalt('')
            ->setLocale('en')
            ->setEnabled(true);

        $userRole = (new UserRole())->setRole($role)->setUser($user)->setLocale(\json_encode(['en'], \JSON_THROW_ON_ERROR));
        $role->addUserRole($userRole);
        $user->addUserRole($userRole);

        $this->entityManager->persist($role);
        $this->entityManager->persist($userRole);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
