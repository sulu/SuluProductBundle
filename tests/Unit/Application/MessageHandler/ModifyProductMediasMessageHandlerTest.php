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

namespace Sulu\Product\Tests\Unit\Application\MessageHandler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Application\Message\ModifyProductMediasMessage;
use Sulu\Product\Application\MessageHandler\ModifyProductMediasMessageHandler;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

#[CoversClass(ModifyProductMediasMessageHandler::class)]
class ModifyProductMediasMessageHandlerTest extends TestCase
{
    use ProphecyTrait;

    public function testThrowsWithoutAnUnlocalizedDraft(): void
    {
        $product = new Product();
        $productRepository = $this->prophesize(ProductRepositoryInterface::class);
        $productRepository->getOneBy(['uuid' => $product->getUuid()])->willReturn($product);

        $handler = new ModifyProductMediasMessageHandler(
            $productRepository->reveal(),
            new ProductMediaUpdater($this->prophesize(MediaRepositoryInterface::class)->reveal()),
            $this->prophesize(ContentWorkflowInterface::class)->reveal(),
        );

        $this->expectException(ContentNotFoundException::class);

        $handler(new ModifyProductMediasMessage($product->getUuid(), [1]));
    }
}
