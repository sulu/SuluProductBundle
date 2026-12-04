<?php

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Product\Application\MessageHandler;

use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Application\WorkflowTransitionRequest\ActiveWorkflowTransitionRequestProviderInterface;
use Sulu\Content\Application\WorkflowTransitionRequest\WorkflowTransitionRequestCreator;
use Sulu\Content\Domain\Exception\UnavailableContentTransitionException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Product\Application\Message\ApplyWorkflowTransitionProductMessage;
use Sulu\Product\Application\Workflow\ProductVariantUnpublisher;
use Sulu\Product\Domain\Event\ProductWorkflowTransitionAppliedEvent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;

/**
 * @internal This class should not be instantiated by a project.
 *           Create your own Message and Handler instead.
 */
final class ApplyWorkflowTransitionProductMessageHandler
{
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private ContentWorkflowInterface $contentWorkflow,
        private DomainEventCollectorInterface $domainEventCollector,
        private ProductVariantUnpublisher $variantUnpublisher,
        private ?ActiveWorkflowTransitionRequestProviderInterface $activeWorkflowTransitionRequestProvider = null,
        private ?WorkflowTransitionRequestCreator $workflowTransitionRequestCreator = null,
    ) {
    }

    public function __invoke(ApplyWorkflowTransitionProductMessage $message): ProductInterface
    {
        $locale = $message->getLocale();
        $transitionName = $message->getTransitionName();

        $versions = [DimensionContentInterface::CURRENT_VERSION];
        if (WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH === $transitionName) {
            // Sulu names the snapshot after the current second. Loading a snapshot of that second lets Sulu
            // update it instead of inserting a duplicate that violates uniq_pr_product_code.
            $versions[] = \time();
        }

        $product = $this->productRepository->getOneBy(
            $message->getIdentifier(),
            [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                    'selects' => [DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true],
                    'dimensionAttributes' => [
                        'locale' => $locale,
                        'stage' => [DimensionContentInterface::STAGE_DRAFT, DimensionContentInterface::STAGE_LIVE],
                        'version' => $versions,
                    ],
                ],
            ]
        );

        // The click only creates the request; its submit moves the product into review and logs the activity.
        // Without the admin context there is no creator, so the transition applies directly.
        if (null !== $this->workflowTransitionRequestCreator && \in_array($transitionName, [
            WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW,
            WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW_DRAFT,
        ], true)) {
            $this->workflowTransitionRequestCreator->create($product, $locale);

            return $product;
        }

        if (WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH === $transitionName) {
            $this->assertParentIsPublished($product, $locale);
        }

        // The publish closes the request, so it is looked up before and read by the event afterwards.
        $workflowTransitionRequest = WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH === $transitionName
            ? $this->activeWorkflowTransitionRequestProvider?->find(ProductInterface::RESOURCE_KEY, $product->getUuid(), $locale)
            : null;

        $this->contentWorkflow->apply($product, ['locale' => $locale], $transitionName, $message->getWorkflowTransitionRequestData());

        $this->domainEventCollector->collect(new ProductWorkflowTransitionAppliedEvent($product, $transitionName, $locale, $workflowTransitionRequest));

        // publishing the product leaves its variants as they are
        if (WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH === $transitionName) {
            $this->variantUnpublisher->unpublish($product, $locale);
        }

        return $product;
    }

    /**
     * A variant renders its product's content, so it can only go live where that product is live.
     */
    private function assertParentIsPublished(ProductInterface $product, string $locale): void
    {
        $parent = $product->getParent();

        if (null === $parent) {
            return;
        }

        $publishedParents = $this->productRepository->countBy([
            'uuid' => $parent->getUuid(),
            'locale' => $locale,
            'stage' => DimensionContentInterface::STAGE_LIVE,
        ]);

        if (0 === $publishedParents) {
            throw new UnavailableContentTransitionException(\sprintf('A variant can only be published while its product is published in locale "%s".', $locale));
        }
    }
}
