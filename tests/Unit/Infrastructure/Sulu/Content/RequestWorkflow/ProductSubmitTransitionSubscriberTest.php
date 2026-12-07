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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\RequestWorkflow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Content\Application\ContentMetadataInspector\ContentMetadataInspectorInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Application\WorkflowTransitionRequest\Event\WorkflowTransitionRequestSubmittingEvent;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Domain\Model\WorkflowTransitionRequest\WorkflowTransitionRequest;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Content\RequestWorkflow\ProductSubmitTransitionSubscriber;

#[CoversClass(ProductSubmitTransitionSubscriber::class)]
class ProductSubmitTransitionSubscriberTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ObjectProphecy<ContentWorkflowInterface>
     */
    private ObjectProphecy $contentWorkflow;

    /**
     * @var ObjectProphecy<ProductRepositoryInterface>
     */
    private ObjectProphecy $productRepository;

    private ProductSubmitTransitionSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->contentWorkflow = $this->prophesize(ContentWorkflowInterface::class);
        $this->productRepository = $this->prophesize(ProductRepositoryInterface::class);

        $inspector = $this->prophesize(ContentMetadataInspectorInterface::class);
        $inspector->getDimensionContentClass(Product::class)->willReturn(ProductDimensionContent::class);

        $this->subscriber = new ProductSubmitTransitionSubscriber(
            $this->contentWorkflow->reveal(),
            $inspector->reveal(),
            $this->productRepository->reveal(),
        );
    }

    public function testMovesTheSubmittedProductIntoReview(): void
    {
        $product = new Product('product-uuid');
        $draft = new ProductDimensionContent($product);
        $draft->setStage(DimensionContentInterface::STAGE_DRAFT);
        $draft->setLocale('en');
        $draft->setWorkflowPlace(WorkflowInterface::WORKFLOW_PLACE_UNPUBLISHED);
        $product->addDimensionContent($draft);

        $this->productRepository->findOneBy(['uuid' => 'product-uuid'], Argument::withEntry(
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT,
            Argument::withEntry('dimensionAttributes', [
                'locale' => ['en'],
                'stage' => [DimensionContentInterface::STAGE_DRAFT, DimensionContentInterface::STAGE_LIVE],
            ]),
        ))->shouldBeCalledOnce()->willReturn($product);

        $this->contentWorkflow->apply($product, ['locale' => 'en'], WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW)
            ->shouldBeCalledOnce()
            ->willReturn($draft);

        $this->subscriber->onSubmitting($this->createEvent(ProductInterface::RESOURCE_KEY));
    }

    public function testLeavesOtherResourcesAlone(): void
    {
        $this->productRepository->findOneBy(Argument::cetera())->shouldNotBeCalled();
        $this->contentWorkflow->apply(Argument::cetera())->shouldNotBeCalled();

        $this->subscriber->onSubmitting($this->createEvent('pages'));
    }

    private function createEvent(string $resourceKey): WorkflowTransitionRequestSubmittingEvent
    {
        return new WorkflowTransitionRequestSubmittingEvent(
            new WorkflowTransitionRequest($resourceKey, 'product-uuid', 'en', 'default'),
            [],
        );
    }
}
