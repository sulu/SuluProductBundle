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

namespace Sulu\Product\Infrastructure\Sulu\Content\Merger;

use Sulu\Content\Application\ContentMerger\Merger\MergerInterface;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;

class ProductDocumentsMerger implements MergerInterface
{
    public function merge(object $targetObject, object $sourceObject): void
    {
        if (!$targetObject instanceof ProductDimensionContentInterface) {
            return;
        }

        // Only the unlocalized dimension content holds documents, reading the localized one would cost a query.
        if (!$sourceObject instanceof ProductDimensionContentInterface || null !== $sourceObject->getLocale()) {
            return;
        }

        foreach ($sourceObject->getDocuments() as $document) {
            $targetObject->addDocument($document);
        }
    }
}
