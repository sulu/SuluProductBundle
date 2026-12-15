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

namespace Sulu\Product\Tests\Unit\Domain\Model;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Product::class)]
class ProductTest extends TestCase
{
    public function testConstructorGeneratesUuidWhenNoneProvided(): void
    {
        $product = new Product();

        $this->assertTrue(Uuid::isValid($product->getUuid()));
        $this->assertSame($product->getUuid(), $product->getId());
    }

    public function testConstructorAcceptsProvidedUuid(): void
    {
        $uuid = Uuid::v7()->toRfc4122();
        $product = new Product($uuid);

        $this->assertSame($uuid, $product->getUuid());
        $this->assertSame($uuid, $product->getId());
    }

    public function testCreateDimensionContentReturnsBoundInstance(): void
    {
        $product = new Product();
        $dimensionContent = $product->createDimensionContent();

        $this->assertInstanceOf(ProductDimensionContent::class, $dimensionContent);
        $this->assertSame($product, $dimensionContent->getResource());
    }

    public function testDefaultsToProduct(): void
    {
        $product = new Product();

        self::assertSame(ProductInterface::TYPE_PRODUCT, $product->getType());
        self::assertFalse($product->isType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS));
        self::assertFalse($product->isType(ProductInterface::TYPE_VARIANT));
        self::assertNull($product->getParent());
        self::assertCount(0, $product->getVariants());
    }

    public function testProductWithVariantsType(): void
    {
        $product = new Product();
        $product->setType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        self::assertTrue($product->isType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS));
        self::assertFalse($product->isType(ProductInterface::TYPE_VARIANT));
    }

    public function testParentChildLink(): void
    {
        $parent = new Product();
        $parent->setType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $variant = new Product();
        $variant->setType(ProductInterface::TYPE_VARIANT);
        $variant->setParent($parent);

        self::assertSame($parent, $variant->getParent());
        self::assertTrue($variant->isType(ProductInterface::TYPE_VARIANT));
    }

    public function testPositionDefaultsToZeroAndRoundTrips(): void
    {
        $product = new Product();

        self::assertSame(0, $product->getPosition());
        self::assertSame($product, $product->setPosition(7));
        self::assertSame(7, $product->getPosition());
    }

    public function testFindsTheUnlocalizedDimensionContentOfAStage(): void
    {
        $product = new Product();
        $localizedDraft = $product->createDimensionContent();
        $localizedDraft->setLocale('en');
        $localizedDraft->setStage(DimensionContentInterface::STAGE_DRAFT);
        $unlocalizedDraft = $product->createDimensionContent();
        $unlocalizedDraft->setStage(DimensionContentInterface::STAGE_DRAFT);
        $product->addDimensionContent($localizedDraft);
        $product->addDimensionContent($unlocalizedDraft);

        self::assertSame($unlocalizedDraft, $product->findUnlocalizedDimensionContent(DimensionContentInterface::STAGE_DRAFT));
        self::assertNull($product->findUnlocalizedDimensionContent(DimensionContentInterface::STAGE_LIVE));
    }
}
