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

namespace Sulu\Product\Domain\Exception;

class ProductMediaNotFoundException extends \Exception
{
    public function __construct(private readonly int $mediaId)
    {
        parent::__construct(\sprintf('The media %d does not exist.', $mediaId));
    }

    public function getMediaId(): int
    {
        return $this->mediaId;
    }
}
