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

namespace Sulu\Product\Application\Mapper;

use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Webmozart\Assert\Assert;

/**
 * Replaces the documents of a product with the given media.
 *
 * @internal This class should not be instantiated by a project.
 *           Create an own ProductDocumentsMapper to extend the mapping with custom logic.
 */
final class ProductDocumentsMapper implements ProductDocumentsMapperInterface
{
    public function __construct(
        private readonly MediaRepositoryInterface $mediaRepository,
    ) {
    }

    /**
     * @throws MediaNotFoundException
     */
    public function mapDocuments(ProductDimensionContentInterface $dimensionContent, array $documentIds): void
    {
        Assert::allIntegerish($documentIds);
        $ids = \array_values(\array_unique(\array_map(\intval(...), $documentIds)));

        /** @var array<int, MediaInterface> $documents */
        $documents = [];
        foreach ($dimensionContent->getDocuments() as $document) {
            if (\in_array($document->getId(), $ids, true)) {
                $documents[$document->getId()] = $document;
            }
        }

        // Publishing passes the same list again, so only the media not linked yet are loaded.
        $missingIds = \array_values(\array_diff($ids, \array_keys($documents)));
        if ([] !== $missingIds) {
            foreach ($this->mediaRepository->findBy(['id' => $missingIds]) as $document) {
                $documents[$document->getId()] = $document;
            }
        }

        foreach ($missingIds as $missingId) {
            if (!isset($documents[$missingId])) {
                throw new MediaNotFoundException((string) $missingId);
            }
        }

        foreach ($dimensionContent->getDocuments()->toArray() as $current) {
            if (!isset($documents[$current->getId()])) {
                $dimensionContent->removeDocument($current);
            }
        }

        foreach ($documents as $document) {
            $dimensionContent->addDocument($document);
        }
    }
}
