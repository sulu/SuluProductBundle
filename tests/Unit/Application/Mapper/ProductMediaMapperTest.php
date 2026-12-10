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

namespace Sulu\Product\Tests\Unit\Application\Mapper;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Product\Application\Mapper\ProductMediaMapper;
use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Domain\Model\Product;

#[CoversClass(ProductMediaMapper::class)]
class ProductMediaMapperTest extends TestCase
{
    use ProphecyTrait;

    public function testMapsTheDocumentsOfTheDetails(): void
    {
        $product = new Product();

        $this->mapper()->mapProductData($product, ['details' => ['documents' => ['ids' => [7, 8]]]]);

        $this->assertSame([7, 8], $product->getMediaIds());
    }

    public function testAnEmptyListRemovesTheDocuments(): void
    {
        $product = new Product();
        $mapper = $this->mapper();
        $mapper->mapProductData($product, ['details' => ['documents' => ['ids' => [7]]]]);

        $mapper->mapProductData($product, ['details' => ['documents' => ['ids' => []]]]);

        $this->assertSame([], $product->getMediaIds());
    }

    /**
     * @param array<string, mixed> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideDataWithoutDocuments')]
    public function testLeavesTheDocumentsAloneWithoutTheKey(array $data): void
    {
        $product = new Product();
        $mapper = $this->mapper();
        $mapper->mapProductData($product, ['details' => ['documents' => ['ids' => [7]]]]);

        $mapper->mapProductData($product, $data);

        $this->assertSame([7], $product->getMediaIds());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideDataWithoutDocuments(): iterable
    {
        yield 'no details' => [['title' => 'Shirt']];
        yield 'details without documents' => [['details' => ['shortDescription' => 'x']]];
        yield 'documents without ids' => [['details' => ['documents' => []]]];
        yield 'the medias of the admin resource' => [['medias' => []]];
    }

    private function mapper(): ProductMediaMapper
    {
        $repository = $this->prophesize(MediaRepositoryInterface::class);
        foreach ([7, 8] as $id) {
            $media = $this->prophesize(MediaInterface::class);
            $media->getId()->willReturn($id);
            $repository->findMediaById($id)->willReturn($media->reveal());
        }

        return new ProductMediaMapper(new ProductMediaUpdater($repository->reveal()));
    }
}
