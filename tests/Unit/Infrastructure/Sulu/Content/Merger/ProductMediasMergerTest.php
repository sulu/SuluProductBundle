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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\Merger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\ProductMediasMerger;

#[CoversClass(ProductMediasMerger::class)]
final class ProductMediasMergerTest extends TestCase
{
    use ProphecyTrait;

    public function testMergesTheMediasOfTheSource(): void
    {
        $source = new ProductDimensionContent(new Product());
        $source->addMedia($this->media(7))->addMedia($this->media(2));
        $target = new ProductDimensionContent(new Product());

        (new ProductMediasMerger())->merge($target, $source);

        $this->assertSame([2, 7], $target->getMediaIds());
    }

    public function testIgnoresALocalizedSource(): void
    {
        $source = new ProductDimensionContent(new Product());
        $source->setLocale('en');
        $source->addMedia($this->media(7));
        $target = new ProductDimensionContent(new Product());

        (new ProductMediasMerger())->merge($target, $source);

        $this->assertSame([], $target->getMediaIds());
    }

    public function testIgnoresOtherObjects(): void
    {
        $target = new ProductDimensionContent(new Product());

        (new ProductMediasMerger())->merge($target, new \stdClass());

        $this->assertSame([], $target->getMediaIds());
    }

    public function testIgnoresOtherTargets(): void
    {
        $source = new ProductDimensionContent(new Product());
        $source->addMedia($this->media(7));
        $target = new \stdClass();

        (new ProductMediasMerger())->merge($target, $source);

        $this->assertEquals(new \stdClass(), $target);
    }

    private function media(int $id): MediaInterface
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn($id);

        return $media->reveal();
    }
}
