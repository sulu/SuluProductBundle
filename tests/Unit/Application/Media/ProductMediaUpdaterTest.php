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

namespace Sulu\Product\Tests\Unit\Application\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Webmozart\Assert\InvalidArgumentException;

#[CoversClass(ProductMediaUpdater::class)]
class ProductMediaUpdaterTest extends TestCase
{
    use ProphecyTrait;

    public function testReplacesTheDocumentsOfTheDimensionContent(): void
    {
        $updater = $this->updater([1, 2, 3]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $updater->update($dimensionContent, [1, 2]);

        $updater->update($dimensionContent, [2, 3]);

        $this->assertSame([2, 3], $dimensionContent->getMediaIds());
    }

    public function testRemovesAllDocumentsForAnEmptyList(): void
    {
        $updater = $this->updater([1]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $updater->update($dimensionContent, [1]);

        $updater->update($dimensionContent, []);

        $this->assertSame([], $dimensionContent->getMediaIds());
    }

    public function testAcceptsIdsAsNumericStrings(): void
    {
        $dimensionContent = new ProductDimensionContent(new Product());

        $this->updater([5])->update($dimensionContent, ['5']);

        $this->assertSame([5], $dimensionContent->getMediaIds());
    }

    public function testAMediaThatDoesNotExistFailsAndLeavesTheDocumentsUntouched(): void
    {
        $updater = $this->updater([1]);
        $dimensionContent = new ProductDimensionContent(new Product());
        $updater->update($dimensionContent, [1]);

        try {
            $updater->update($dimensionContent, [1, 99]);
            $this->fail('Expected a MediaNotFoundException.');
        } catch (MediaNotFoundException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }

        $this->assertSame([1], $dimensionContent->getMediaIds());
    }

    public function testRejectsIdsThatAreNotIntegers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->updater([1])->update(new ProductDimensionContent(new Product()), ['one']);
    }

    public function testLoadsOnlyTheMediaThatAreNotLinkedYet(): void
    {
        $repository = $this->repository([1, 2]);
        $updater = new ProductMediaUpdater($repository->reveal());
        $dimensionContent = new ProductDimensionContent(new Product());
        $updater->update($dimensionContent, [1]);

        $updater->update($dimensionContent, [1, 2]);
        $updater->update($dimensionContent, [2, 1]);

        $repository->findBy(['id' => [1]])->shouldHaveBeenCalledOnce();
        $repository->findBy(['id' => [2]])->shouldHaveBeenCalledOnce();
        $this->assertSame([1, 2], $dimensionContent->getMediaIds());
    }

    /**
     * @param int[] $existingIds
     */
    private function updater(array $existingIds): ProductMediaUpdater
    {
        return new ProductMediaUpdater($this->repository($existingIds)->reveal());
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
