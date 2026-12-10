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

namespace Sulu\Product\Tests\Unit\Fixture;

use Prophecy\Prophet;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Product\Domain\Model\Product;

/**
 * A product with a document, which the completeness check needs to find nothing left to recommend.
 */
final class DocumentedProductFactory
{
    public static function create(?string $uuid = null): Product
    {
        $media = (new Prophet())->prophesize(MediaInterface::class);
        $media->getId()->willReturn(4);

        $product = new Product($uuid);
        $product->addMedia($media->reveal());

        return $product;
    }
}
