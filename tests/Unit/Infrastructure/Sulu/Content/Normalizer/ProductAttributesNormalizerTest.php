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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\Normalizer;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeGroup;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductFamilyAttributeInterface;
use Sulu\Product\Domain\Model\ProductFamilyInterface;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductAttributesNormalizer;
use Sulu\Product\Tests\Unit\Support\ProductAttributeFragmentLoader;

#[CoversClass(ProductAttributesNormalizer::class)]
class ProductAttributesNormalizerTest extends TestCase
{
    use ProphecyTrait;

    private ProductAttributesNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ProductAttributesNormalizer(
            ProductAttributeFragmentLoader::converter(['number_range' => ['from' => 'number', 'to' => 'number']]),
        );
    }

    private function makeDimensionContent(): ProductDimensionContent
    {
        return new ProductDimensionContent(new Product());
    }

    public function testGetIgnoredAttributesForNonProductDimensionContent(): void
    {
        $result = $this->normalizer->getIgnoredAttributes(new \stdClass());

        $this->assertSame([], $result);
    }

    public function testGetIgnoredAttributesForProductDimensionContent(): void
    {
        $dc = $this->makeDimensionContent();

        $result = $this->normalizer->getIgnoredAttributes($dc);

        $this->assertSame(['attributes'], $result);
    }

    public function testEnhanceForNonProductDimensionContent(): void
    {
        $data = ['foo' => 'bar'];

        $result = $this->normalizer->enhance(new \stdClass(), $data);

        $this->assertSame($data, $result);
    }

    public function testEnhanceWithNoFamilyYieldsEmptyAttributes(): void
    {
        /** @var ObjectProphecy<ProductDimensionContentInterface> $dc */
        $dc = $this->prophesize(ProductDimensionContentInterface::class);
        $dc->getProductFamily()->willReturn(null);
        $dc->getAttributes()->willReturn(new ArrayCollection());

        $result = $this->normalizer->enhance($dc->reveal(), []);

        $this->assertSame([], $result['attributes']);
    }

    public function testEnhanceWithFamilyPrePopulatesNulls(): void
    {
        /** @var ObjectProphecy<AttributeInterface> $attribute */
        $attribute = $this->prophesize(AttributeInterface::class);
        $attribute->getUuid()->willReturn('0198c3e2-0000-7000-8000-000000000042');

        /** @var ObjectProphecy<ProductFamilyAttributeInterface> $familyAttribute */
        $familyAttribute = $this->prophesize(ProductFamilyAttributeInterface::class);
        $familyAttribute->getAttribute()->willReturn($attribute->reveal());

        /** @var ObjectProphecy<ProductFamilyInterface> $family */
        $family = $this->prophesize(ProductFamilyInterface::class);
        $family->getFamilyAttributes()->willReturn([$familyAttribute->reveal()]);

        /** @var ObjectProphecy<ProductDimensionContentInterface> $dc */
        $dc = $this->prophesize(ProductDimensionContentInterface::class);
        $dc->getProductFamily()->willReturn($family->reveal());
        $dc->getAttributes()->willReturn(new ArrayCollection());

        $result = $this->normalizer->enhance($dc->reveal(), []);

        $attributes = $result['attributes'];
        $this->assertIsArray($attributes);
        $this->assertArrayHasKey('0198c3e2-0000-7000-8000-000000000042', $attributes);
        $this->assertNull($attributes['0198c3e2-0000-7000-8000-000000000042']);
    }

    public function testEnhanceEmitsNoUnitKeyForMeasurementAttribute(): void
    {
        /** @var ObjectProphecy<AttributeInterface> $attribute */
        $attribute = $this->prophesize(AttributeInterface::class);
        $attribute->getUuid()->willReturn('0198c3e2-0000-7000-8000-000000000042');

        /** @var ObjectProphecy<ProductFamilyAttributeInterface> $familyAttribute */
        $familyAttribute = $this->prophesize(ProductFamilyAttributeInterface::class);
        $familyAttribute->getAttribute()->willReturn($attribute->reveal());

        /** @var ObjectProphecy<ProductFamilyInterface> $family */
        $family = $this->prophesize(ProductFamilyInterface::class);
        $family->getFamilyAttributes()->willReturn([$familyAttribute->reveal()]);

        /** @var ObjectProphecy<ProductDimensionContentInterface> $dc */
        $dc = $this->prophesize(ProductDimensionContentInterface::class);
        $dc->getProductFamily()->willReturn($family->reveal());
        $dc->getAttributes()->willReturn(new ArrayCollection());

        $result = $this->normalizer->enhance($dc->reveal(), []);

        $this->assertSame(['0198c3e2-0000-7000-8000-000000000042' => null], $result['attributes']);
    }

    public function testEnhanceWithAttributeValueSetsValue(): void
    {
        $pdc = new ProductDimensionContent(new Product());

        /** @var ObjectProphecy<AttributeInterface> $attribute */
        $attribute = $this->prophesize(AttributeInterface::class);
        $attribute->getUuid()->willReturn('0198c3e2-0000-7000-8000-000000000007');
        $attribute->getType()->willReturn(AttributeInterface::TYPE_NUMBER);

        $attrValue = new ProductAttributeValue($pdc, $attribute->reveal(), 'attr-7');
        $attrValue->setNumber(3.14);

        /** @var ObjectProphecy<ProductFamilyInterface> $family */
        $family = $this->prophesize(ProductFamilyInterface::class);
        $family->getFamilyAttributes()->willReturn([]);

        /** @var ObjectProphecy<ProductDimensionContentInterface> $dc */
        $dc = $this->prophesize(ProductDimensionContentInterface::class);
        $dc->getProductFamily()->willReturn($family->reveal());
        $dc->getAttributes()->willReturn(new ArrayCollection([$attrValue]));

        $result = $this->normalizer->enhance($dc->reveal(), []);

        $attributes = $result['attributes'];
        $this->assertIsArray($attributes);
        $this->assertSame(3.14, $attributes['0198c3e2-0000-7000-8000-000000000007']);
    }

    public function testEnhanceReadsTheRowsOfAMultiFieldAttributeAsOneObject(): void
    {
        $pdc = new ProductDimensionContent(new Product());
        $attribute = new Attribute(new AttributeGroup());
        $attribute->setType('number_range');

        $from = new ProductAttributeValue($pdc, $attribute, 'range', valueKey: 'from');
        $from->setNumber(1.5);
        $to = new ProductAttributeValue($pdc, $attribute, 'range', valueKey: 'to');
        $to->setNumber(4.0);
        $pdc->addAttribute($from);
        $pdc->addAttribute($to);

        $result = $this->normalizer->enhance($pdc, []);

        $this->assertSame([$attribute->getUuid() => ['from' => 1.5, 'to' => 4.0]], $result['attributes']);
    }
}
