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
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductDocumentsNormalizer;

#[CoversClass(ProductDocumentsNormalizer::class)]
final class ProductDocumentsNormalizerTest extends TestCase
{
    use ProphecyTrait;

    public function testIgnoresTheDocumentAttributes(): void
    {
        $normalizer = new ProductDocumentsNormalizer();

        $this->assertSame(['documents', 'documentIds'], $normalizer->getIgnoredAttributes(new ProductDimensionContent(new Product())));
        $this->assertSame([], $normalizer->getIgnoredAttributes(new \stdClass()));
    }

    public function testAddsTheMediaIds(): void
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn(4);
        $dimensionContent = new ProductDimensionContent(new Product());
        $dimensionContent->addDocument($media->reveal());

        $result = (new ProductDocumentsNormalizer())->enhance($dimensionContent, ['title' => 'Shirt']);

        $this->assertSame(['title' => 'Shirt', 'medias' => [4]], $result);
    }

    public function testLeavesOtherObjectsAlone(): void
    {
        $result = (new ProductDocumentsNormalizer())->enhance(new \stdClass(), ['title' => 'Shirt']);

        $this->assertSame(['title' => 'Shirt'], $result);
    }
}
