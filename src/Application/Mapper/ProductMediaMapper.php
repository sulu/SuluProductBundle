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

use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Domain\Model\ProductInterface;

/**
 * Maps `details.documents.ids`, the way an API or MCP caller passes the documents, onto the media of the Product.
 * The admin sends no such key, it manages the documents on their own tab.
 *
 * @internal This class should not be instantiated by a project.
 *           Create an own ProductMapper to extend the handler with custom logic.
 */
final class ProductMediaMapper implements ProductMapperInterface
{
    public function __construct(
        private readonly ProductMediaUpdater $productMediaUpdater,
    ) {
    }

    public function mapProductData(ProductInterface $product, array $data): void
    {
        $details = $data['details'] ?? null;
        $documents = \is_array($details) ? ($details['documents'] ?? null) : null;

        if (!\is_array($documents) || !\is_array($documents['ids'] ?? null)) {
            return;
        }

        $this->productMediaUpdater->update($product, $documents['ids']);
    }
}
