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

namespace Sulu\Product\Infrastructure\Sulu\Automation;

use Sulu\Bundle\AdminBundle\Admin\Admin;
use Sulu\Bundle\AutomationBundle\Security\TaskSecurityConditionProviderInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;

/**
 * Products and variants share one security context and have no access control of their own.
 *
 * @internal
 */
class ProductTaskSecurityConditionProvider implements TaskSecurityConditionProviderInterface
{
    public function supports(string $entityClass): bool
    {
        return ProductInterface::class === $entityClass;
    }

    public function createCondition(string $entityClass, string $entityId, string $locale): SecurityCondition
    {
        return new SecurityCondition(ProductAdmin::SECURITY_CONTEXT, $locale, null, null, Admin::SULU_ADMIN_SECURITY_SYSTEM);
    }
}
