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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Activity;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\ActivityBundle\Application\Dispatcher\DomainEventDispatcherInterface;
use Sulu\Content\Application\WorkflowTransitionRequest\Event\WorkflowTransitionRequestActionEvent;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Domain\Model\WorkflowTransitionRequest\WorkflowTransitionRequest;
use Sulu\Product\Domain\Event\ProductWorkflowTransitionAppliedEvent;
use Sulu\Product\Domain\Event\ProductWorkflowTransitionRequestEvent;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Activity\ProductWorkflowTransitionRequestSubscriber;

#[CoversClass(ProductWorkflowTransitionRequestSubscriber::class)]
class ProductWorkflowTransitionRequestSubscriberTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ObjectProphecy<ProductRepositoryInterface>
     */
    private ObjectProphecy $productRepository;

    /**
     * @var ObjectProphecy<DomainEventCollectorInterface>
     */
    private ObjectProphecy $domainEventCollector;

    /**
     * @var ObjectProphecy<DomainEventDispatcherInterface>
     */
    private ObjectProphecy $domainEventDispatcher;

    private ProductWorkflowTransitionRequestSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->productRepository = $this->prophesize(ProductRepositoryInterface::class);
        $this->domainEventCollector = $this->prophesize(DomainEventCollectorInterface::class);
        $this->domainEventDispatcher = $this->prophesize(DomainEventDispatcherInterface::class);

        $this->subscriber = new ProductWorkflowTransitionRequestSubscriber(
            $this->productRepository->reveal(),
            $this->domainEventCollector->reveal(),
            $this->domainEventDispatcher->reveal(),
        );
    }

    public function testSubscribesToTheActionEvent(): void
    {
        $this->assertArrayHasKey(WorkflowTransitionRequestActionEvent::class, ProductWorkflowTransitionRequestSubscriber::getSubscribedEvents());
    }

    public function testCollectsTheDomainEventForItsResourceKey(): void
    {
        $product = $this->prophesize(ProductInterface::class)->reveal();
        $this->productRepository->findOneBy(['uuid' => 'resource-1'], Argument::withEntry(
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT,
            Argument::withEntry('dimensionAttributes', Argument::withEntry('locale', ['de'])),
        ))->willReturn($product);

        $this->domainEventCollector->collect(Argument::that(
            static fn (object $event) => $event instanceof ProductWorkflowTransitionRequestEvent
                && $product === $event->getProduct()
                && 'workflow_transition_request.approved' === $event->getEventType()
                && 'de' === $event->getResourceLocale()
                && ['comment' => 'Fine'] === $event->getEventContext(),
        ))->shouldBeCalledOnce();

        $this->subscriber->onWorkflowTransitionRequestAction(new WorkflowTransitionRequestActionEvent(
            new WorkflowTransitionRequest(ProductInterface::RESOURCE_KEY, 'resource-1', 'de', 'default'),
            WorkflowTransitionRequestActionEvent::APPROVED,
            ['comment' => 'Fine'],
        ));
    }

    public function testDispatchesValidatedRightAwayInsteadOfCollectingIt(): void
    {
        $product = $this->prophesize(ProductInterface::class)->reveal();
        $this->productRepository->findOneBy(['uuid' => 'resource-1'], Argument::withEntry(
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT,
            Argument::withEntry('dimensionAttributes', Argument::withEntry('locale', ['de'])),
        ))->willReturn($product);

        $this->domainEventDispatcher->dispatch(Argument::that(
            static fn (object $event) => $event instanceof ProductWorkflowTransitionRequestEvent
                && 'workflow_transition_request.validated' === $event->getEventType()
                && ['approved' => 1, 'rejected' => 2] === $event->getEventContext(),
        ))->shouldBeCalledOnce();
        $this->domainEventCollector->collect(Argument::any())->shouldNotBeCalled();

        $this->subscriber->onWorkflowTransitionRequestAction(new WorkflowTransitionRequestActionEvent(
            new WorkflowTransitionRequest(ProductInterface::RESOURCE_KEY, 'resource-1', 'de', 'default'),
            WorkflowTransitionRequestActionEvent::VALIDATED,
            ['approved' => 1, 'rejected' => 2],
        ));
    }

    #[DataProvider('provideSubmittedPlaces')]
    public function testLogsTheTransitionToReviewWhenTheRequestIsSubmitted(string $place, string $transition): void
    {
        $product = new Product('resource-1');
        $this->addDraft($product, 'en', WorkflowInterface::WORKFLOW_PLACE_REVIEW_DRAFT);
        $this->addDraft($product, 'de', $place);
        $this->productRepository->findOneBy(Argument::cetera())->willReturn($product);

        $this->domainEventCollector->collect(Argument::that(
            static fn (object $event) => $event instanceof ProductWorkflowTransitionAppliedEvent
                && $transition === $event->getWorkflowTransitionName()
                && 'de' === $event->getResourceLocale(),
        ))->shouldBeCalledOnce();

        $this->subscriber->onWorkflowTransitionRequestAction(new WorkflowTransitionRequestActionEvent(
            new WorkflowTransitionRequest(ProductInterface::RESOURCE_KEY, 'resource-1', 'de', 'default'),
            WorkflowTransitionRequestActionEvent::SUBMITTED,
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSubmittedPlaces(): iterable
    {
        yield 'review' => [WorkflowInterface::WORKFLOW_PLACE_REVIEW, WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW];
        yield 'review draft' => [WorkflowInterface::WORKFLOW_PLACE_REVIEW_DRAFT, WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW_DRAFT];
    }

    public function testIgnoresOtherResourceKeys(): void
    {
        $this->productRepository->findOneBy(Argument::cetera())->shouldNotBeCalled();
        $this->domainEventCollector->collect(Argument::any())->shouldNotBeCalled();

        $this->subscriber->onWorkflowTransitionRequestAction(new WorkflowTransitionRequestActionEvent(
            new WorkflowTransitionRequest('other', 'resource-1', 'de', 'default'),
            WorkflowTransitionRequestActionEvent::APPROVED,
            [],
        ));
    }

    public function testCollectsNothingWhenTheContentIsGone(): void
    {
        $this->productRepository->findOneBy(Argument::cetera())->willReturn(null);
        $this->domainEventCollector->collect(Argument::any())->shouldNotBeCalled();

        $this->subscriber->onWorkflowTransitionRequestAction(new WorkflowTransitionRequestActionEvent(
            new WorkflowTransitionRequest(ProductInterface::RESOURCE_KEY, 'resource-1', 'de', 'default'),
            WorkflowTransitionRequestActionEvent::VALIDATED,
            ['approved' => 1, 'rejected' => 0],
        ));
    }

    private function addDraft(Product $product, string $locale, string $place): void
    {
        $dimensionContent = new ProductDimensionContent($product);
        $dimensionContent->setStage(DimensionContentInterface::STAGE_DRAFT);
        $dimensionContent->setLocale($locale);
        $dimensionContent->setWorkflowPlace($place);
        $product->addDimensionContent($dimensionContent);
    }
}
