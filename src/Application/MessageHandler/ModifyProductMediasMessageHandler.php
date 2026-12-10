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

namespace Sulu\Product\Application\MessageHandler;

use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Application\Message\ModifyProductMediasMessage;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

/**
 * @internal This class should not be instantiated by a project.
 *           Create your own Message and Handler instead.
 */
final class ModifyProductMediasMessageHandler
{
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private ProductMediaUpdater $productMediaUpdater,
        private ContentWorkflowInterface $contentWorkflow,
    ) {
    }

    public function __invoke(ModifyProductMediasMessage $message): ProductDimensionContentInterface
    {
        $product = $this->productRepository->getOneBy(['uuid' => $message->getUuid()]);

        $dimensionContent = $product->findUnlocalizedDimensionContent(DimensionContentInterface::STAGE_DRAFT);
        if (!$dimensionContent instanceof ProductDimensionContentInterface) {
            throw new ContentNotFoundException($product, ['locale' => null, 'stage' => DimensionContentInterface::STAGE_DRAFT]);
        }

        $this->productMediaUpdater->update($dimensionContent, $message->getMediaIds());

        // Every locale publishes the documents, so every locale gets changes to publish.
        foreach ($product->getDimensionContents()->toArray() as $localizedDimensionContent) {
            $locale = $localizedDimensionContent->getLocale();
            if (null === $locale
                || DimensionContentInterface::STAGE_DRAFT !== $localizedDimensionContent->getStage()
                || DimensionContentInterface::CURRENT_VERSION !== $localizedDimensionContent->getVersion()
            ) {
                continue;
            }

            $this->contentWorkflow->apply(
                $product,
                ['locale' => $locale, 'stage' => DimensionContentInterface::STAGE_DRAFT],
                WorkflowInterface::WORKFLOW_TRANSITION_EDIT,
            );
        }

        return $dimensionContent;
    }
}
