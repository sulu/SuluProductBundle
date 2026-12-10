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

namespace Sulu\Product\Tests\Unit\Domain\Model;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Product\Domain\Model\Product;

#[CoversClass(Product::class)]
class ProductMediaTest extends TestCase
{
    use ProphecyTrait;

    public function testAMediaIsAddedOnce(): void
    {
        $product = new Product();
        $media = $this->media(3);

        $product->addMedia($media)->addMedia($media);

        $this->assertCount(1, $product->getMedias());
    }

    public function testTheMediaIdsAreAscending(): void
    {
        $product = new Product();

        $product->addMedia($this->media(9))->addMedia($this->media(2))->addMedia($this->media(5));

        $this->assertSame([2, 5, 9], $product->getMediaIds());
    }

    public function testAMediaIsRemoved(): void
    {
        $product = new Product();
        $media = $this->media(3);
        $product->addMedia($media)->addMedia($this->media(4));

        $product->removeMedia($media);

        $this->assertSame([4], $product->getMediaIds());
    }

    private function media(int $id): MediaInterface
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn($id);

        return $media->reveal();
    }
}
