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

use Sulu\Product\Domain\Model\ProductDimensionContentInterface;

interface ProductDocumentsMapperInterface
{
    /**
     * @param array<array-key, mixed> $documentIds media ids, the documents to keep on the dimension content
     */
    public function mapDocuments(ProductDimensionContentInterface $dimensionContent, array $documentIds): void;
}
