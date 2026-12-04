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

namespace Sulu\Product\Application\Message;

class ApplyWorkflowTransitionProductMessage
{
    /**
     * @param array{
     *     uuid?: string,
     * } $identifier
     * @param array<string, mixed> $workflowTransitionRequestData
     */
    public function __construct(
        private readonly array $identifier,
        private readonly string $locale,
        private readonly string $transitionName,
        private readonly array $workflowTransitionRequestData = [],
    ) {
    }

    /**
     * @return array{
     *     uuid?: string,
     * }
     */
    public function getIdentifier(): array
    {
        return $this->identifier;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getTransitionName(): string
    {
        return $this->transitionName;
    }

    /**
     * @return array<string, mixed>
     */
    public function getWorkflowTransitionRequestData(): array
    {
        return $this->workflowTransitionRequestData;
    }
}
