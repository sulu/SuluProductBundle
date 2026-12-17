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
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Product\Application\Mapper\ProductDocumentsMapper;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Webmozart\Assert\InvalidArgumentException;

#[CoversClass(ProductDocumentsMapper::class)]
class ProductDocumentsMapperTest extends TestCase
{
    use ProphecyTrait;

    public function testReplacesTheDocumentsOfTheDimensionContent(): void
    {
        $mapper = $this->mapper([1, 2, 3]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $mapper->mapDocuments($dimensionContent, [1, 2]);

        $mapper->mapDocuments($dimensionContent, [2, 3]);

        $this->assertSame([2, 3], $dimensionContent->getDocumentIds());
    }

    public function testRemovesAllDocumentsForAnEmptyList(): void
    {
        $mapper = $this->mapper([1]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $mapper->mapDocuments($dimensionContent, [1]);

        $mapper->mapDocuments($dimensionContent, []);

        $this->assertSame([], $dimensionContent->getDocumentIds());
    }

    public function testAcceptsIdsAsNumericStrings(): void
    {
        $dimensionContent = new ProductDimensionContent(new Product());

        $this->mapper([5])->mapDocuments($dimensionContent, ['5']);

        $this->assertSame([5], $dimensionContent->getDocumentIds());
    }

    public function testAMediaThatDoesNotExistFailsAndLeavesTheDocumentsUntouched(): void
    {
        $mapper = $this->mapper([1]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $mapper->mapDocuments($dimensionContent, [1]);

        try {
            $mapper->mapDocuments($dimensionContent, [1, 99]);
            $this->fail('Expected a MediaNotFoundException.');
        } catch (MediaNotFoundException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }

        $this->assertSame([1], $dimensionContent->getDocumentIds());
    }

    public function testRejectsIdsThatAreNotIntegers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->mapper([1])->mapDocuments(new ProductDimensionContent(new Product()), ['one']);
    }

    public function testLoadsOnlyTheMediaThatAreNotLinkedYet(): void
    {
        $repository = $this->repository([1, 2]);
        $mapper = new ProductDocumentsMapper($repository->reveal());
        $dimensionContent = new ProductDimensionContent(new Product());
        $mapper->mapDocuments($dimensionContent, [1]);

        $mapper->mapDocuments($dimensionContent, [1, 2]);
        $mapper->mapDocuments($dimensionContent, [2, 1]);

        $repository->findBy(['id' => [1]])->shouldHaveBeenCalledOnce();
        $repository->findBy(['id' => [2]])->shouldHaveBeenCalledOnce();
        $this->assertSame([1, 2], $dimensionContent->getDocumentIds());
    }

    /**
     * @param int[] $existingIds
     */
    private function mapper(array $existingIds): ProductDocumentsMapper
    {
        return new ProductDocumentsMapper($this->repository($existingIds)->reveal());
    }

    /**
     * @param int[] $existingIds
     *
     * @return ObjectProphecy<MediaRepositoryInterface>
     */
    private function repository(array $existingIds): ObjectProphecy
    {
        $medias = [];
        foreach ($existingIds as $id) {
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

        return $repository;
    }
}
