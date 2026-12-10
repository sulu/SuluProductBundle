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

use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Application\Message\ModifyProductMediasMessage;
use Sulu\Product\Domain\Model\ProductInterface;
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
    ) {
    }

    public function __invoke(ModifyProductMediasMessage $message): ProductInterface
    {
        $product = $this->productRepository->getOneBy(['uuid' => $message->getUuid()]);

        $this->productMediaUpdater->update($product, $message->getMediaIds());

        return $product;
    }
}
