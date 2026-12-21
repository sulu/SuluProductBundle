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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Automation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Messenger\Infrastructure\Symfony\Messenger\FlushMiddleware\EnableFlushStamp;
use Sulu\Product\Application\Message\ApplyWorkflowTransitionProductMessage;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Automation\ProductUnpublishTaskHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

#[CoversClass(ProductUnpublishTaskHandler::class)]
class ProductUnpublishTaskHandlerTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<MessageBusInterface> */
    private ObjectProphecy $messageBus;

    private ProductUnpublishTaskHandler $handler;

    protected function setUp(): void
    {
        $this->messageBus = $this->prophesize(MessageBusInterface::class);
        $this->handler = new ProductUnpublishTaskHandler($this->messageBus->reveal());
    }

    public function testSupportsProductClass(): void
    {
        $this->assertTrue($this->handler->supports(ProductInterface::class));
        $this->assertFalse($this->handler->supports(\stdClass::class));
    }

    public function testRequiresLivePermission(): void
    {
        $this->assertSame(PermissionTypes::LIVE, $this->handler->getPermissionType());
    }

    public function testGetConfiguration(): void
    {
        $this->assertSame('sulu_content.task_handler.unpublish', $this->handler->getConfiguration()->getTitle());
    }

    public function testConfigureOptionsResolverRequiresClassIdAndLocale(): void
    {
        $optionsResolver = $this->handler->configureOptionsResolver(new OptionsResolver());

        $this->assertSame(
            ['class' => ProductInterface::class, 'id' => 'product-uuid', 'locale' => 'en'],
            $optionsResolver->resolve(['class' => ProductInterface::class, 'id' => 'product-uuid', 'locale' => 'en']),
        );

        $this->expectException(\Symfony\Component\OptionsResolver\Exception\MissingOptionsException::class);
        $optionsResolver->resolve(['class' => ProductInterface::class, 'id' => 'product-uuid']);
    }

    public function testHandleDispatchesTheTransition(): void
    {
        $this->messageBus->dispatch(
            Argument::that(static fn ($message): bool => $message instanceof ApplyWorkflowTransitionProductMessage
                && ['uuid' => 'product-uuid'] === $message->getIdentifier()
                && 'en' === $message->getLocale()
                && WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH === $message->getTransitionName()),
            Argument::that(static fn (array $stamps): bool => 1 === \count($stamps) && $stamps[0] instanceof EnableFlushStamp),
        )->shouldBeCalledOnce()->willReturn(new Envelope(new \stdClass()));

        $this->handler->handle(['id' => 'product-uuid', 'locale' => 'en']);
    }
}
