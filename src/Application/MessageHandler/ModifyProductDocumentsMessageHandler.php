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
use Sulu\Content\Domain\Model\DimensionContentCollection;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Product\Application\Mapper\ProductDocumentsMapperInterface;
use Sulu\Product\Application\Message\ModifyProductDocumentsMessage;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

/**
 * @internal This class should not be instantiated by a project.
 *           Create a ProductDocumentsMapper to extend this Handler.
 */
final class ModifyProductDocumentsMessageHandler
{
    /**
     * @param iterable<ProductDocumentsMapperInterface> $productDocumentsMappers
     */
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private iterable $productDocumentsMappers,
        private ContentWorkflowInterface $contentWorkflow,
    ) {
    }

    public function __invoke(ModifyProductDocumentsMessage $message): ProductDimensionContentInterface
    {
        $dimensionAttributes = ['locale' => null, 'stage' => DimensionContentInterface::STAGE_DRAFT];
        $product = $this->productRepository->getOneBy(['uuid' => $message->getUuid()], [
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => ['selects' => [], 'dimensionAttributes' => $dimensionAttributes],
        ]);

        $dimensionContent = (new DimensionContentCollection($product->getDimensionContents(), [], ProductDimensionContent::class))
            ->getDimensionContent($dimensionAttributes);
        if (!$dimensionContent instanceof ProductDimensionContentInterface) {
            throw new ContentNotFoundException($product, $dimensionAttributes);
        }

        foreach ($this->productDocumentsMappers as $productDocumentsMapper) {
            $productDocumentsMapper->mapDocuments($dimensionContent, $message->getDocumentIds());
        }

        // Every locale publishes the documents, so every locale gets changes to publish.
        $locales = $dimensionContent->getAvailableLocales() ?? [];
        if ([] === $locales) {
            return $dimensionContent;
        }

        // Doctrine keeps the loaded product, and the content bundle adds the drafts of these locales to it.
        $product = $this->productRepository->getOneBy(['uuid' => $message->getUuid()], [
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                'selects' => [],
                'dimensionAttributes' => ['locale' => $locales, 'stage' => DimensionContentInterface::STAGE_DRAFT],
            ],
        ]);

        foreach ($locales as $locale) {
            $this->contentWorkflow->apply(
                $product,
                ['locale' => $locale, 'stage' => DimensionContentInterface::STAGE_DRAFT],
                WorkflowInterface::WORKFLOW_TRANSITION_EDIT,
            );
        }

        return $dimensionContent;
    }
}
