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
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Product\Application\Mapper\ProductDocumentsMapperInterface;
use Sulu\Product\Application\Message\ModifyProductDocumentsMessage;
use Sulu\Product\Application\MessageHandler\ModifyProductDocumentsMessageHandler;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

#[CoversClass(ModifyProductDocumentsMessageHandler::class)]
class ModifyProductDocumentsMessageHandlerTest extends TestCase
{
    use ProphecyTrait;

    public function testThrowsWithoutAnUnlocalizedDraft(): void
    {
        $product = new Product();
        $productRepository = $this->prophesize(ProductRepositoryInterface::class);
        $productRepository->getOneBy(['uuid' => $product->getUuid()], Argument::any())->willReturn($product);

        $handler = new ModifyProductDocumentsMessageHandler(
            $productRepository->reveal(),
            [],
            $this->prophesize(ContentWorkflowInterface::class)->reveal(),
        );

        $this->expectException(ContentNotFoundException::class);

        $handler(new ModifyProductDocumentsMessage($product->getUuid(), [1]));
    }

    public function testMapsTheDocumentsOfAProductWithoutLocalesWithoutAWorkflow(): void
    {
        $product = new Product();
        $dimensionContent = $product->createDimensionContent();
        $product->addDimensionContent($dimensionContent);
        $productRepository = $this->prophesize(ProductRepositoryInterface::class);
        $productRepository->getOneBy(['uuid' => $product->getUuid()], Argument::any())->willReturn($product)->shouldBeCalledOnce();
        $mapper = $this->prophesize(ProductDocumentsMapperInterface::class);
        $mapper->mapDocuments($dimensionContent, [1])->shouldBeCalledOnce();
        $contentWorkflow = $this->prophesize(ContentWorkflowInterface::class);
        $contentWorkflow->apply(Argument::cetera())->shouldNotBeCalled();

        $handler = new ModifyProductDocumentsMessageHandler(
            $productRepository->reveal(),
            [$mapper->reveal()],
            $contentWorkflow->reveal(),
        );

        $this->assertSame($dimensionContent, $handler(new ModifyProductDocumentsMessage($product->getUuid(), [1])));
    }
}
