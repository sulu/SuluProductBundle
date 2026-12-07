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

namespace Sulu\Product\Infrastructure\Sulu\Content\RequestWorkflow;

use Sulu\Content\Application\ContentMetadataInspector\ContentMetadataInspectorInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Application\WorkflowTransitionRequest\AbstractSubmitTransitionSubscriber;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

/**
 * @extends AbstractSubmitTransitionSubscriber<ProductDimensionContentInterface>
 *
 * @internal No BC promise is given for this class. Create your own event subscriber or use the
 * Symfony DependencyInjection container to override this service.
 */
class ProductSubmitTransitionSubscriber extends AbstractSubmitTransitionSubscriber
{
    public function __construct(
        ContentWorkflowInterface $contentWorkflow,
        ContentMetadataInspectorInterface $contentMetadataInspector,
        private readonly ProductRepositoryInterface $productRepository,
    ) {
        parent::__construct($contentWorkflow, $contentMetadataInspector);
    }

    protected function getResourceKey(): string
    {
        return ProductInterface::RESOURCE_KEY;
    }

    protected function load(string $resourceId, array $locales): ?ProductInterface
    {
        return $this->productRepository->findOneBy(
            ['uuid' => $resourceId],
            [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                    'selects' => [DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true],
                    'dimensionAttributes' => [
                        'locale' => $locales,
                        'stage' => [DimensionContentInterface::STAGE_DRAFT, DimensionContentInterface::STAGE_LIVE],
                    ],
                ],
            ],
        );
    }
}
