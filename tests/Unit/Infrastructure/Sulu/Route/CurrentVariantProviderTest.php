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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Route;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Domain\Value\VariantRoutingEnum;
use Sulu\Product\Infrastructure\Sulu\Route\CurrentVariantProvider;
use Sulu\Product\Infrastructure\Sulu\Route\ProductRouteDefaultsProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(CurrentVariantProvider::class)]
class CurrentVariantProviderTest extends TestCase
{
    public function testReturnsTheVariantOfTheRenderedProduct(): void
    {
        $parentContent = new ProductDimensionContent(new Product('parent-uuid'));
        $variantContent = $this->createVariantContent($parentContent->getResource());

        $provider = $this->createProvider(new Request(attributes: [ProductRouteDefaultsProvider::VARIANT_ATTRIBUTE => $variantContent]));

        self::assertSame($variantContent, $provider->getCurrentVariant($parentContent));
    }

    public function testIgnoresAVariantOfAnotherProduct(): void
    {
        $variantContent = $this->createVariantContent(new Product('other-parent-uuid'));

        $provider = $this->createProvider(new Request(attributes: [ProductRouteDefaultsProvider::VARIANT_ATTRIBUTE => $variantContent]));

        self::assertNull($provider->getCurrentVariant(new ProductDimensionContent(new Product('parent-uuid'))));
    }

    public function testARequestWithoutVariantHasNone(): void
    {
        $provider = $this->createProvider(new Request());

        self::assertNull($provider->getCurrentVariant(new ProductDimensionContent(new Product('parent-uuid'))));
    }

    public function testNoRequestHasNoVariant(): void
    {
        $provider = new CurrentVariantProvider(
            new RequestStack(),
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(ContentAggregatorInterface::class),
            VariantRoutingEnum::PER_VARIANT,
        );

        self::assertNull($provider->getCurrentVariant(new ProductDimensionContent(new Product('parent-uuid'))));
    }

    public function testAProductWithVariantsRenderedWithoutVariantShowsItsFirstVariant(): void
    {
        $parentContent = $this->createParentContent();
        $variantContent = $this->createVariantContent($parentContent->getResource());

        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects($this->once())->method('findIdentifiersBy')->with(
            ['parent' => 'parent-uuid', 'locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT, 'limit' => 1],
            ['position' => 'asc', 'created' => 'asc', 'uuid' => 'asc'],
        )->willReturn(['variant-uuid']);
        $productRepository->method('findOneBy')->willReturn($variantContent->getResource());

        $contentAggregator = $this->createMock(ContentAggregatorInterface::class);
        $contentAggregator->expects($this->once())->method('aggregate')->with(
            $variantContent->getResource(),
            ['locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT, 'version' => DimensionContentInterface::CURRENT_VERSION],
        )->willReturn($variantContent);

        $provider = $this->createProvider(new Request(), $productRepository, $contentAggregator);

        self::assertSame($variantContent, $provider->getCurrentVariant($parentContent));
    }

    public function testAProductWithoutVariantsHasNone(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects($this->once())->method('findIdentifiersBy')->willReturn([]);

        $provider = $this->createProvider(new Request(), $productRepository);

        self::assertNull($provider->getCurrentVariant($this->createParentContent()));
    }

    public function testAVariantRemovedMeanwhileIsNone(): void
    {
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('findIdentifiersBy')->willReturn(['variant-uuid']);
        $productRepository->method('findOneBy')->willReturn(null);

        $provider = $this->createProvider(new Request(), $productRepository);

        self::assertNull($provider->getCurrentVariant($this->createParentContent()));
    }

    public function testAVariantWithoutContentInTheStageIsNone(): void
    {
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('findIdentifiersBy')->willReturn(['variant-uuid']);
        $productRepository->method('findOneBy')->willReturn(new Product('variant-uuid'));

        $contentAggregator = $this->createStub(ContentAggregatorInterface::class);
        $contentAggregator->method('aggregate')->willThrowException(new ContentNotFoundException(new Product('variant-uuid'), []));

        $provider = $this->createProvider(new Request(), $productRepository, $contentAggregator);

        self::assertNull($provider->getCurrentVariant($this->createParentContent()));
    }

    public function testAProductOwningItsRouteShowsNoVariantByDefault(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects($this->never())->method('findIdentifiersBy');

        $provider = $this->createProvider(new Request(), $productRepository, variantRouting: VariantRoutingEnum::PER_PRODUCT);

        self::assertNull($provider->getCurrentVariant($this->createParentContent()));
    }

    public function testAProductOfAnotherTypeShowsNoVariant(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects($this->never())->method('findIdentifiersBy');

        $provider = $this->createProvider(new Request(), $productRepository);

        $content = new ProductDimensionContent(new Product('product-uuid'));
        $content->setLocale('de');

        self::assertNull($provider->getCurrentVariant($content));
    }

    public function testAContentWithoutLocaleShowsNoVariant(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects($this->never())->method('findIdentifiersBy');

        $provider = $this->createProvider(new Request(), $productRepository);

        $product = new Product('parent-uuid');
        $product->setType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        self::assertNull($provider->getCurrentVariant(new ProductDimensionContent($product)));
    }

    private function createProvider(
        Request $request,
        ?ProductRepositoryInterface $productRepository = null,
        ?ContentAggregatorInterface $contentAggregator = null,
        VariantRoutingEnum $variantRouting = VariantRoutingEnum::PER_VARIANT,
    ): CurrentVariantProvider {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new CurrentVariantProvider(
            $requestStack,
            $productRepository ?? $this->createStub(ProductRepositoryInterface::class),
            $contentAggregator ?? $this->createStub(ContentAggregatorInterface::class),
            $variantRouting,
        );
    }

    private function createParentContent(): ProductDimensionContent
    {
        $parent = new Product('parent-uuid');
        $parent->setType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $content = new ProductDimensionContent($parent);
        $content->setLocale('de');
        $content->setStage(DimensionContentInterface::STAGE_DRAFT);

        return $content;
    }

    private function createVariantContent(ProductInterface $parent): ProductDimensionContent
    {
        $variant = new Product('variant-uuid');
        $variant->setParent($parent);

        return new ProductDimensionContent($variant);
    }
}
