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

namespace Sulu\Product\Infrastructure\Sulu\Automation;

use Sulu\Bundle\AutomationBundle\TaskHandler\SecuredAutomationTaskHandlerInterface;
use Sulu\Bundle\AutomationBundle\TaskHandler\TaskHandlerConfiguration;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Messenger\Infrastructure\Symfony\Messenger\FlushMiddleware\EnableFlushStamp;
use Sulu\Product\Application\Message\ApplyWorkflowTransitionProductMessage;
use Sulu\Product\Domain\Model\ProductInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Applies the "unpublish" transition to a product or a variant at the time of a task, as if it were done in the admin.
 *
 * @internal
 */
class ProductUnpublishTaskHandler implements SecuredAutomationTaskHandlerInterface
{
    public const TITLE = 'sulu_content.task_handler.unpublish';

    public function __construct(private readonly MessageBusInterface $messageBus)
    {
    }

    public function configureOptionsResolver(OptionsResolver $optionsResolver): OptionsResolver
    {
        return $optionsResolver
            ->setRequired(['class', 'id', 'locale'])
            ->setAllowedTypes('class', 'string')
            ->setAllowedTypes('id', 'string')
            ->setAllowedTypes('locale', 'string');
    }

    public function supports(string $entityClass): bool
    {
        return ProductInterface::class === $entityClass;
    }

    public function getConfiguration(): TaskHandlerConfiguration
    {
        return TaskHandlerConfiguration::create(self::TITLE);
    }

    public function getPermissionType(): string
    {
        return PermissionTypes::LIVE;
    }

    /**
     * @param array{id: string, locale: string} $workload
     */
    public function handle($workload)
    {
        $this->messageBus->dispatch(
            new ApplyWorkflowTransitionProductMessage(
                ['uuid' => $workload['id']],
                $workload['locale'],
                WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH,
            ),
            [new EnableFlushStamp()],
        );
    }
}
