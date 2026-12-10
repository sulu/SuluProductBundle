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
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaRepositoryInterface;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Product\Application\Media\ProductMediaUpdater;
use Sulu\Product\Domain\Model\Product;
use Webmozart\Assert\InvalidArgumentException;

#[CoversClass(ProductMediaUpdater::class)]
class ProductMediaUpdaterTest extends TestCase
{
    use ProphecyTrait;

    public function testReplacesTheDocumentsOfTheProduct(): void
    {
        $updater = $this->updater([1, 2, 3]);
        $product = new Product();
        $updater->update($product, [1, 2]);

        $updater->update($product, [2, 3]);

        $this->assertSame([2, 3], $product->getMediaIds());
    }

    public function testRemovesAllDocumentsForAnEmptyList(): void
    {
        $updater = $this->updater([1]);
        $product = new Product();
        $updater->update($product, [1]);

        $updater->update($product, []);

        $this->assertSame([], $product->getMediaIds());
    }

    public function testAcceptsIdsAsNumericStrings(): void
    {
        $product = new Product();

        $this->updater([5])->update($product, ['5']);

        $this->assertSame([5], $product->getMediaIds());
    }

    public function testAMediaThatDoesNotExistFailsAndLeavesTheProductUntouched(): void
    {
        $updater = $this->updater([1]);
        $product = new Product();
        $updater->update($product, [1]);

        try {
            $updater->update($product, [1, 99]);
            $this->fail('Expected a MediaNotFoundException.');
        } catch (MediaNotFoundException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }

        $this->assertSame([1], $product->getMediaIds());
    }

    public function testRejectsIdsThatAreNotIntegers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->updater([1])->update(new Product(), ['one']);
    }

    /**
     * @param int[] $existingIds
     */
    private function updater(array $existingIds): ProductMediaUpdater
    {
        $repository = $this->prophesize(MediaRepositoryInterface::class);
        $repository->findMediaById(Argument::any())->willReturn(null);
        foreach ($existingIds as $id) {
            $media = $this->prophesize(MediaInterface::class);
            $media->getId()->willReturn($id);
            $repository->findMediaById($id)->willReturn($media->reveal());
        }

        return new ProductMediaUpdater($repository->reveal());
    }
}
