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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Automation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\AdminBundle\Admin\Admin;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\Infrastructure\Sulu\Automation\ProductTaskSecurityConditionProvider;

#[CoversClass(ProductTaskSecurityConditionProvider::class)]
class ProductTaskSecurityConditionProviderTest extends TestCase
{
    public function testSupportsOnlyProducts(): void
    {
        $provider = new ProductTaskSecurityConditionProvider();

        $this->assertTrue($provider->supports(ProductInterface::class));
        $this->assertFalse($provider->supports(\stdClass::class));
    }

    public function testCreateConditionUsesTheContextOfProductsWithoutObject(): void
    {
        $condition = (new ProductTaskSecurityConditionProvider())->createCondition(ProductInterface::class, 'variant-uuid', 'de');

        $this->assertSame(ProductAdmin::SECURITY_CONTEXT, $condition->getSecurityContext());
        $this->assertSame('de', $condition->getLocale());
        $this->assertNull($condition->getObjectType());
        $this->assertNull($condition->getObjectId());
        $this->assertSame(Admin::SULU_ADMIN_SECURITY_SYSTEM, $condition->getSystem());
    }
}
