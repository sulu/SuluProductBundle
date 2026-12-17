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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\DataMapper;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Application\Mapper\ProductDocumentsMapper;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductDocumentsDataMapper;

#[CoversClass(ProductDocumentsDataMapper::class)]
class ProductDocumentsDataMapperTest extends TestCase
{
    use ProphecyTrait;

    private ProductDimensionContent $unlocalized;

    private ProductDimensionContent $localized;

    protected function setUp(): void
    {
        $product = new Product();
        $this->unlocalized = new ProductDimensionContent($product);
        $this->localized = new ProductDimensionContent($product);
        $this->localized->setLocale('en');
    }

    public function testMapsTheMediasOntoTheUnlocalizedDimensionContent(): void
    {
        $this->mapper()->map($this->unlocalized, $this->localized, ['medias' => [3, 1]]);

        $this->assertSame([1, 3], $this->unlocalized->getDocumentIds());
        $this->assertSame([], $this->localized->getDocumentIds());
    }

    public function testTheDocumentsOfTheDetailsWinOverTheMedias(): void
    {
        $this->mapper()->map($this->unlocalized, $this->localized, [
            'medias' => [1],
            'details' => ['documents' => ['ids' => [2]]],
        ]);

        $this->assertSame([2], $this->unlocalized->getDocumentIds());
    }

    public function testLeavesTheDocumentsWithoutMediasOrDocuments(): void
    {
        $mapper = $this->mapper();
        $mapper->map($this->unlocalized, $this->localized, ['medias' => [1]]);

        $mapper->map($this->unlocalized, $this->localized, ['details' => ['shortDescription' => 'Text']]);

        $this->assertSame([1], $this->unlocalized->getDocumentIds());
    }

    public function testIgnoresOtherDimensionContents(): void
    {
        $other = $this->prophesize(DimensionContentInterface::class)->reveal();

        $this->mapper()->map($other, $this->localized, ['medias' => [1]]);

        $this->assertSame([], $this->localized->getDocumentIds());
    }

    private function mapper(): ProductDocumentsDataMapper
    {
        $medias = [];
        foreach ([1, 2, 3] as $id) {
            $media = $this->prophesize(MediaInterface::class);
            $media->getId()->willReturn($id);
            $medias[$id] = $media->reveal();
        }

        $repository = $this->prophesize(MediaRepositoryInterface::class);
        $repository->findBy(Argument::type('array'))->will(static function(array $arguments) use ($medias): array {
            /** @var array{id: list<int>} $criteria */
            $criteria = $arguments[0];

            return \array_values(\array_intersect_key($medias, \array_flip($criteria['id'])));
        });

        return new ProductDocumentsDataMapper([new ProductDocumentsMapper($repository->reveal())]);
    }
}
