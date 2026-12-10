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

namespace Sulu\Product\Application\Media;

use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Product\Domain\Exception\ProductMediaNotFoundException;
use Sulu\Product\Domain\Model\ProductInterface;
use Webmozart\Assert\Assert;

/**
 * Replaces the documents of a product with the given media.
 *
 * @internal this class should not be instantiated by a project
 */
final class ProductMediaUpdater
{
    public function __construct(
        private readonly MediaRepositoryInterface $mediaRepository,
    ) {
    }

    /**
     * @param array<array-key, mixed> $mediaIds
     *
     * @throws ProductMediaNotFoundException
     */
    public function update(ProductInterface $product, array $mediaIds): void
    {
        Assert::allIntegerish($mediaIds);

        $medias = [];
        foreach ($mediaIds as $mediaId) {
            $media = $this->mediaRepository->findMediaById((int) $mediaId);

            if (!$media instanceof MediaInterface) {
                throw new ProductMediaNotFoundException((int) $mediaId);
            }

            $medias[$media->getId()] = $media;
        }

        foreach ($product->getMedias()->toArray() as $current) {
            if (!isset($medias[$current->getId()])) {
                $product->removeMedia($current);
            }
        }

        foreach ($medias as $media) {
            $product->addMedia($media);
        }
    }
}
