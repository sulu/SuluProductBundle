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
use Sulu\Product\Domain\Model\ProductDimensionContent;

#[CoversClass(ProductDimensionContent::class)]
class ProductDimensionContentMediaTest extends TestCase
{
    use ProphecyTrait;

    public function testAMediaIsAddedOnce(): void
    {
        $dimensionContent = new ProductDimensionContent(new Product());
        $media = $this->media(3);

        $dimensionContent->addMedia($media)->addMedia($media);

        $this->assertCount(1, $dimensionContent->getMedias());
    }

    public function testTheMediaIdsAreAscending(): void
    {
        $dimensionContent = new ProductDimensionContent(new Product());

        $dimensionContent->addMedia($this->media(9))->addMedia($this->media(2))->addMedia($this->media(5));

        $this->assertSame([2, 5, 9], $dimensionContent->getMediaIds());
    }

    public function testAMediaIsRemoved(): void
    {
        $dimensionContent = new ProductDimensionContent(new Product());
        $media = $this->media(3);
        $dimensionContent->addMedia($media)->addMedia($this->media(4));

        $dimensionContent->removeMedia($media);

        $this->assertSame([4], $dimensionContent->getMediaIds());
    }

    private function media(int $id): MediaInterface
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn($id);

        return $media->reveal();
    }
}
