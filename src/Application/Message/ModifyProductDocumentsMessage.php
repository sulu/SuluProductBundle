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

class ModifyProductDocumentsMessage
{
    /**
     * @param array<array-key, mixed> $documentIds
     */
    public function __construct(
        private readonly string $uuid,
        private readonly array $documentIds,
    ) {
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getDocumentIds(): array
    {
        return $this->documentIds;
    }
}
