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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\Normalizer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductMediasNormalizer;

#[CoversClass(ProductMediasNormalizer::class)]
final class ProductMediasNormalizerTest extends TestCase
{
    use ProphecyTrait;

    public function testIgnoresTheMediaAttributes(): void
    {
        $normalizer = new ProductMediasNormalizer();

        $this->assertSame(['medias', 'mediaIds'], $normalizer->getIgnoredAttributes(new ProductDimensionContent(new Product())));
        $this->assertSame([], $normalizer->getIgnoredAttributes(new \stdClass()));
    }

    public function testAddsTheMediaIds(): void
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn(4);
        $dimensionContent = new ProductDimensionContent(new Product());
        $dimensionContent->addMedia($media->reveal());

        $result = (new ProductMediasNormalizer())->enhance($dimensionContent, ['title' => 'Shirt']);

        $this->assertSame(['title' => 'Shirt', 'medias' => [4]], $result);
    }

    public function testLeavesOtherObjectsAlone(): void
    {
        $result = (new ProductMediasNormalizer())->enhance(new \stdClass(), ['title' => 'Shirt']);

        $this->assertSame(['title' => 'Shirt'], $result);
    }
}
