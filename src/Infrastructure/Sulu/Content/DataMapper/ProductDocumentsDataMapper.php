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

namespace Sulu\Product\Infrastructure\Sulu\Content\DataMapper;

use Sulu\Content\Application\ContentDataMapper\DataMapper\DataMapperInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Application\Mapper\ProductDocumentsMapperInterface;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;

class ProductDocumentsDataMapper implements DataMapperInterface
{
    /**
     * @param iterable<ProductDocumentsMapperInterface> $productDocumentsMappers
     */
    public function __construct(
        private readonly iterable $productDocumentsMappers,
    ) {
    }

    public function map(
        DimensionContentInterface $unlocalizedDimensionContent,
        DimensionContentInterface $localizedDimensionContent,
        array $data,
    ): void {
        if (!$unlocalizedDimensionContent instanceof ProductDimensionContentInterface) {
            return;
        }

        $documentIds = self::readDocumentIds($data);
        if (null === $documentIds) {
            return;
        }

        foreach ($this->productDocumentsMappers as $productDocumentsMapper) {
            $productDocumentsMapper->mapDocuments($unlocalizedDimensionContent, $documentIds);
        }
    }

    /**
     * `details.documents.ids` is what the MCP tools take, and wins because they send it next to the current `medias`.
     * `medias` is what the normalizer writes, so publishing copies the documents to the live content.
     *
     * @param array<string, mixed> $data
     *
     * @return array<array-key, mixed>|null
     */
    private static function readDocumentIds(array $data): ?array
    {
        $details = $data['details'] ?? null;
        $documents = \is_array($details) ? ($details['documents'] ?? null) : null;
        if (\is_array($documents) && \is_array($documents['ids'] ?? null)) {
            return $documents['ids'];
        }

        return \is_array($data['medias'] ?? null) ? $data['medias'] : null;
    }
}
