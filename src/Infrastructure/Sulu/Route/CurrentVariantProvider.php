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

namespace Sulu\Product\Infrastructure\Sulu\Route;

use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Domain\Value\VariantRoutingEnum;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The variant whose URL the current request renders its product for.
 *
 * @internal
 */
class CurrentVariantProvider
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ContentAggregatorInterface $contentAggregator,
        private readonly VariantRoutingEnum $variantRouting,
    ) {
    }

    public function getCurrentVariant(ProductDimensionContentInterface $productContent): ?ProductDimensionContentInterface
    {
        $variantContent = $this->requestStack->getCurrentRequest()?->attributes->get(ProductRouteDefaultsProvider::VARIANT_ATTRIBUTE);

        if (!$variantContent instanceof ProductDimensionContentInterface) {
            return $this->findFirstVariant($productContent);
        }

        if ($variantContent->getResource()->getParent()?->getUuid() !== $productContent->getResource()->getUuid()) {
            return null;
        }

        return $variantContent;
    }

    /**
     * A product whose variants own the routes has no URL of its own, so rendering it without a variant
     * (the admin preview) shows its first variant.
     */
    private function findFirstVariant(ProductDimensionContentInterface $productContent): ?ProductDimensionContentInterface
    {
        $product = $productContent->getResource();
        $locale = $productContent->getLocale();

        if (null === $locale
            || !$product->isType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS)
            || !$this->variantRouting->ownsRoute(ProductInterface::TYPE_VARIANT)
        ) {
            return null;
        }

        $stage = $productContent->getStage();
        $uuids = [...$this->productRepository->findIdentifiersBy(
            ['parent' => $product->getUuid(), 'locale' => $locale, 'stage' => $stage, 'limit' => 1],
            // the order of the product's `variants`
            ['position' => 'asc', 'created' => 'asc', 'uuid' => 'asc'],
        )];

        if ([] === $uuids) {
            return null;
        }

        $dimensionAttributes = [
            'locale' => $locale,
            'stage' => $stage,
            'version' => DimensionContentInterface::CURRENT_VERSION,
        ];

        $variant = $this->productRepository->findOneBy(
            ['uuid' => $uuids[0]],
            [ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => ['dimensionAttributes' => $dimensionAttributes]],
        );

        if (null === $variant) {
            return null;
        }

        try {
            /** @var ProductDimensionContentInterface */
            return $this->contentAggregator->aggregate($variant, $dimensionAttributes);
        } catch (ContentNotFoundException) {
            return null;
        }
    }
}
