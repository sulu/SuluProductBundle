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

namespace Sulu\Product\Tests\Functional\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Product\Domain\Exception\ProductNotFoundException;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeGroupTranslation;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Sulu\Product\Domain\Model\ProductAssociation;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductFamilyAttribute;
use Sulu\Product\Domain\Model\ProductFamilyInterface;
use Sulu\Product\Domain\Model\ProductFamilyTranslation;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\AttributeRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductFamilyRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Doctrine\Repository\ProductRepository;
use Sulu\Product\Tests\Functional\CountsSelectQueriesTrait;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

#[CoversClass(ProductRepository::class)]
class ProductRepositoryTest extends SuluTestCase
{
    use CountsSelectQueriesTrait;

    private ProductRepositoryInterface $repository;

    private ProductRepository $doctrineRepository;

    private ProductFamilyRepositoryInterface $productFamilyRepository;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var ProductRepositoryInterface $repository */
        $repository = $container->get(ProductRepositoryInterface::class);
        $this->repository = $repository;
        if (!$repository instanceof ProductRepository) {
            throw new \UnexpectedValueException('Expected product repository service to use the Doctrine implementation.');
        }
        $this->doctrineRepository = $repository;

        /** @var ProductFamilyRepositoryInterface $productFamilyRepository */
        $productFamilyRepository = $container->get(ProductFamilyRepositoryInterface::class);
        $this->productFamilyRepository = $productFamilyRepository;

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $this->entityManager = $entityManager;

        self::purgeDatabase();
    }

    private function createFamily(): ProductFamilyInterface
    {
        $family = $this->productFamilyRepository->createNew();
        $family->setKey(\uniqid('family-'));
        $this->productFamilyRepository->add($family);
        $this->entityManager->flush();

        return $family;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    private function createAndPersistProduct(?string $code = null): ProductInterface
    {
        $product = $this->repository->createNew();
        $pdc = $product->createDimensionContent();
        if (null !== $code) {
            $pdc->setCode($code);
        }
        $product->addDimensionContent($pdc);
        $this->repository->add($product);
        $this->entityManager->persist($pdc);
        $this->entityManager->flush();

        return $product;
    }

    public function testCreateNewReturnsFreshProductWithUuid(): void
    {
        $product = $this->repository->createNew();

        $this->assertNotSame('', $product->getUuid());
    }

    public function testCreateNewUsesProvidedUuid(): void
    {
        $uuid = '11111111-1111-1111-1111-111111111111';

        $product = $this->repository->createNew($uuid);

        $this->assertSame($uuid, $product->getUuid());
    }

    public function testCreateNewWithoutUuidReturnsUniqueUuids(): void
    {
        $a = $this->repository->createNew();
        $b = $this->repository->createNew();

        $this->assertNotSame($a->getUuid(), $b->getUuid());
    }

    public function testAddPersistsProductAndItCanBeReloaded(): void
    {
        $product = $this->repository->createNew();
        $pdc = $product->createDimensionContent();
        $pdc->setCode('PROD-ADD');
        $product->addDimensionContent($pdc);
        $this->repository->add($product);
        $this->entityManager->persist($pdc);
        $this->entityManager->flush();

        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $loaded = $this->repository->findOneBy(['uuid' => $uuid]);

        $this->assertInstanceOf(ProductInterface::class, $loaded);
        $this->assertSame($uuid, $loaded->getUuid());
    }

    public function testGetOneByReturnsProductForMatchingUuid(): void
    {
        $product = $this->createAndPersistProduct('PROD-1');
        $uuid = $product->getUuid();

        $this->entityManager->clear();

        $loaded = $this->repository->getOneBy(['uuid' => $uuid]);

        $this->assertSame($uuid, $loaded->getUuid());
    }

    public function testGetOneByThrowsProductNotFoundExceptionForUnknownUuid(): void
    {
        $this->expectException(ProductNotFoundException::class);

        $this->repository->getOneBy(['uuid' => '00000000-0000-0000-0000-000000000000']);
    }

    public function testFindOneByReturnsProductForMatchingUuid(): void
    {
        $product = $this->createAndPersistProduct('PROD-2');
        $uuid = $product->getUuid();

        $this->entityManager->clear();

        $loaded = $this->repository->findOneBy(['uuid' => $uuid]);

        $this->assertInstanceOf(ProductInterface::class, $loaded);
        $this->assertSame($uuid, $loaded->getUuid());
    }

    public function testFindOneByReturnsNullForUnknownUuid(): void
    {
        $loaded = $this->repository->findOneBy(['uuid' => '00000000-0000-0000-0000-000000000000']);

        $this->assertNull($loaded);
    }

    public function testExistByReturnsTrueWhenProductWithCodeExists(): void
    {
        $this->createAndPersistProduct('CODE-EXISTS');
        $this->entityManager->clear();

        $this->assertTrue($this->repository->existBy(['code' => 'CODE-EXISTS']));
    }

    public function testExistByReturnsFalseWhenCodeDoesNotMatch(): void
    {
        $this->createAndPersistProduct('CODE-A');
        $this->entityManager->clear();

        $this->assertFalse($this->repository->existBy(['code' => 'CODE-DOES-NOT-EXIST']));
    }

    public function testExistByWithoutCodeReturnsTrueWhenAnyProductExists(): void
    {
        $this->createAndPersistProduct('CODE-ANY');
        $this->entityManager->clear();

        // existBy without filters falls through to COUNT — any persisted product counts
        $this->assertTrue($this->repository->existBy([]));
    }

    public function testExistByOnEmptyDatabaseReturnsFalse(): void
    {
        $this->assertFalse($this->repository->existBy(['code' => 'ANY']));
        $this->assertFalse($this->repository->existBy([]));
    }

    public function testExistByExcludeUuidExcludesTheGivenProduct(): void
    {
        $product = $this->createAndPersistProduct('CODE-EXCLUDE');
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        // the only matching product is excluded via excludeUuid -> no match left
        $this->assertFalse($this->repository->existBy(['code' => 'CODE-EXCLUDE', 'excludeUuid' => $uuid]));
    }

    public function testExistByExcludeUuidStillMatchesOtherProducts(): void
    {
        $a = $this->createAndPersistProduct('CODE-KEEP');
        $b = $this->createAndPersistProduct('CODE-OTHER');
        $this->entityManager->clear();

        // excluding a different uuid than the matching product's uuid still finds it
        $this->assertTrue($this->repository->existBy(['code' => 'CODE-KEEP', 'excludeUuid' => $b->getUuid()]));
        self::assertNotSame($a->getUuid(), $b->getUuid());
    }

    public function testExistByProductFamilyUuidMatchesAssignedProducts(): void
    {
        $family = $this->createFamily();

        $product = $this->repository->createNew();
        $pdc = $product->createDimensionContent();
        $pdc->setProductFamily($family);
        $product->addDimensionContent($pdc);
        $this->repository->add($product);
        $this->entityManager->persist($pdc);
        $this->entityManager->flush();

        $familyUuid = $family->getUuid();
        $this->entityManager->clear();

        $this->assertTrue($this->repository->existBy(['productFamilyUuid' => $familyUuid]));
        $this->assertFalse($this->repository->existBy(['productFamilyUuid' => '00000000-0000-0000-0000-000000000000']));
    }

    public function testCountByReturnsTotalCount(): void
    {
        $this->createAndPersistProduct('C1');
        $this->createAndPersistProduct('C2');
        $this->createAndPersistProduct('C3');
        $this->entityManager->clear();

        $this->assertSame(3, $this->repository->countBy());
    }

    public function testCountByIgnoresPageAndLimit(): void
    {
        $this->createAndPersistProduct('C1');
        $this->createAndPersistProduct('C2');
        $this->createAndPersistProduct('C3');
        $this->entityManager->clear();

        // page and limit should be stripped — full count returned
        $this->assertSame(3, $this->repository->countBy(['page' => 1, 'limit' => 1])); // @phpstan-ignore-line
    }

    public function testCountByWithUuidFilter(): void
    {
        $p1 = $this->createAndPersistProduct('CC1');
        $this->createAndPersistProduct('CC2');
        $this->entityManager->clear();

        $this->assertSame(1, $this->repository->countBy(['uuid' => $p1->getUuid()]));
    }

    public function testCountByWithUuidsFilter(): void
    {
        $p1 = $this->createAndPersistProduct('U1');
        $p2 = $this->createAndPersistProduct('U2');
        $this->createAndPersistProduct('U3');
        $this->entityManager->clear();

        $count = $this->repository->countBy(['uuids' => [$p1->getUuid(), $p2->getUuid()]]);

        $this->assertSame(2, $count);
    }

    public function testCountByOnEmptyDatabaseReturnsZero(): void
    {
        $this->assertSame(0, $this->repository->countBy());
    }

    public function testFindByReturnsAllPersistedProducts(): void
    {
        $a = $this->createAndPersistProduct('F1');
        $b = $this->createAndPersistProduct('F2');
        $this->entityManager->clear();

        $generator = $this->repository->findBy();
        $this->assertInstanceOf(\Generator::class, $generator);

        $uuids = [];
        foreach ($generator as $product) {
            $uuids[] = $product->getUuid();
        }

        \sort($uuids);
        $expected = [$a->getUuid(), $b->getUuid()];
        \sort($expected);

        $this->assertSame($expected, $uuids);
    }

    public function testFindByWithUuidFilter(): void
    {
        $a = $this->createAndPersistProduct('FA');
        $this->createAndPersistProduct('FB');
        $this->entityManager->clear();

        $products = \iterator_to_array($this->repository->findBy(['uuid' => $a->getUuid()]), false);

        $this->assertCount(1, $products);
        $this->assertSame($a->getUuid(), $products[0]->getUuid());
    }

    public function testFindByWithUuidsFilter(): void
    {
        $a = $this->createAndPersistProduct('FUA');
        $b = $this->createAndPersistProduct('FUB');
        $this->createAndPersistProduct('FUC');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(['uuids' => [$a->getUuid(), $b->getUuid()]]),
            false,
        );

        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);
        \sort($uuids);
        $expected = [$a->getUuid(), $b->getUuid()];
        \sort($expected);

        $this->assertSame($expected, $uuids);
    }

    public function testFindByParentFilterReturnsOnlyChildrenOfGivenParent(): void
    {
        $parent = $this->createAndPersistProduct('PARENT-VARIANTS');

        $child1 = $this->repository->createNew();
        $child1->setParent($parent);
        $pdc1 = $child1->createDimensionContent();
        $child1->addDimensionContent($pdc1);
        $this->repository->add($child1);
        $this->entityManager->persist($pdc1);

        $child2 = $this->repository->createNew();
        $child2->setParent($parent);
        $pdc2 = $child2->createDimensionContent();
        $child2->addDimensionContent($pdc2);
        $this->repository->add($child2);
        $this->entityManager->persist($pdc2);

        // an unrelated top-level product should not be picked up by the parent filter
        $this->createAndPersistProduct('UNRELATED');

        $this->entityManager->flush();
        $this->entityManager->clear();

        $products = \iterator_to_array($this->repository->findBy(['parent' => $parent->getUuid()]), false);

        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);
        \sort($uuids);
        $expected = [$child1->getUuid(), $child2->getUuid()];
        \sort($expected);

        $this->assertCount(2, $products);
        $this->assertSame($expected, $uuids);
    }

    public function testFindByExcludeTypesExcludesVariants(): void
    {
        [$parent, $child] = $this->createAndPersistVariantPair('PARENT-EXCLUDE');

        $products = \iterator_to_array(
            $this->repository->findBy(['excludeTypes' => [ProductInterface::TYPE_VARIANT]]),
            false,
        );
        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);

        $this->assertContains($parent->getUuid(), $uuids);
        $this->assertNotContains($child->getUuid(), $uuids);
    }

    public function testFindByTypesOnlyReturnsGivenTypes(): void
    {
        [$parent, $child] = $this->createAndPersistVariantPair('PARENT-TYPES');

        $products = \iterator_to_array(
            $this->repository->findBy(['types' => [ProductInterface::TYPE_VARIANT]]),
            false,
        );
        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);

        $this->assertContains($child->getUuid(), $uuids);
        $this->assertNotContains($parent->getUuid(), $uuids);
    }

    /**
     * @return array{ProductInterface, ProductInterface}
     */
    private function createAndPersistVariantPair(string $code): array
    {
        $parent = $this->createAndPersistProduct($code);
        $parent->setType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $child = $this->repository->createNew();
        $child->setType(ProductInterface::TYPE_VARIANT);
        $child->setParent($parent);
        $pdc = $child->createDimensionContent();
        $child->addDimensionContent($pdc);
        $this->repository->add($child);
        $this->entityManager->persist($pdc);

        $this->entityManager->flush();
        $this->entityManager->clear();

        return [$parent, $child];
    }

    public function testFindByPaginationLimit(): void
    {
        $this->createAndPersistProduct('P1');
        $this->createAndPersistProduct('P2');
        $this->createAndPersistProduct('P3');
        $this->entityManager->clear();

        $products = \iterator_to_array($this->repository->findBy(['limit' => 2]), false);

        $this->assertCount(2, $products);
    }

    public function testFindByPaginationPageAndLimit(): void
    {
        $this->createAndPersistProduct('PP1');
        $this->createAndPersistProduct('PP2');
        $this->createAndPersistProduct('PP3');
        $this->entityManager->clear();

        $page1 = \iterator_to_array(
            $this->repository->findBy(['limit' => 2, 'page' => 1], ['uuid' => 'asc']),
            false,
        );
        $page2 = \iterator_to_array(
            $this->repository->findBy(['limit' => 2, 'page' => 2], ['uuid' => 'asc']),
            false,
        );

        $this->assertCount(2, $page1);
        $this->assertCount(1, $page2);

        $allUuids = \array_merge(
            \array_map(static fn (ProductInterface $p) => $p->getUuid(), $page1),
            \array_map(static fn (ProductInterface $p) => $p->getUuid(), $page2),
        );

        $this->assertCount(3, \array_unique($allUuids));
    }

    public function testFindBySortByUuidAsc(): void
    {
        $this->createAndPersistProduct('S1');
        $this->createAndPersistProduct('S2');
        $this->createAndPersistProduct('S3');
        $this->entityManager->clear();

        $products = \iterator_to_array($this->repository->findBy([], ['uuid' => 'asc']), false);

        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);
        $sorted = $uuids;
        \sort($sorted);

        $this->assertSame($sorted, $uuids);
    }

    public function testFindBySortByUuidDesc(): void
    {
        $this->createAndPersistProduct('SD1');
        $this->createAndPersistProduct('SD2');
        $this->createAndPersistProduct('SD3');
        $this->entityManager->clear();

        $products = \iterator_to_array($this->repository->findBy([], ['uuid' => 'desc']), false);

        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $products);
        $sorted = $uuids;
        \rsort($sorted);

        $this->assertSame($sorted, $uuids);
    }

    public function testFindByOnEmptyDatabaseYieldsNothing(): void
    {
        $products = \iterator_to_array($this->repository->findBy(), false);

        $this->assertSame([], $products);
    }

    /**
     * @return array{ProductInterface, ProductFamilyInterface}
     */
    private function createLiveProductWithTitleCodeAndFamily(string $title, string $code, string $familyName): array
    {
        $family = $this->createFamily();
        $family->addTranslation(new ProductFamilyTranslation($family, 'en', $familyName));
        $this->entityManager->flush();

        $product = $this->repository->createNew();

        $unlocalized = $product->createDimensionContent();
        $unlocalized->setStage('live');
        $unlocalized->setVersion(0);
        $unlocalized->setCode($code);
        $unlocalized->setProductFamily($family);
        $product->addDimensionContent($unlocalized);

        $localized = $product->createDimensionContent();
        $localized->setLocale('en');
        $localized->setStage('live');
        $localized->setVersion(0);
        $localized->setTitle($title);
        $product->addDimensionContent($localized);

        $this->repository->add($product);
        $this->entityManager->persist($unlocalized);
        $this->entityManager->persist($localized);
        $this->entityManager->flush();

        return [$product, $family];
    }

    public function testFindByQueryFilterMatchesTitle(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'WID-1', 'Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Other Thing', 'OTH-1', 'Cables');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'query' => 'Widget']),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByQueryFilterMatchesCode(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'WID-CODE-1', 'Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Other Thing', 'OTH-CODE-1', 'Cables');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'query' => 'WID-CODE']),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByProductFamilyNameFilterMatchesFamily(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'WID-2', 'Heavy Duty Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Other Thing', 'OTH-2', 'Cables');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'productFamilyName' => 'Fasteners']),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByQueryAndProductFamilyNameNarrowTogether(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'WID-3', 'Heavy Duty Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Widget Basic', 'WID-4', 'Cables');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'query' => 'Widget',
                'productFamilyName' => 'Heavy Duty',
            ]),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByQueryWithoutLocaleOrStageThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        \iterator_to_array($this->repository->findBy(['query' => 'Widget']), false);
    }

    public function testFindByCodeFilterMatchesExactCodeOnly(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-EXACT', 'Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Other', 'CODE-EXACT-EXTRA', 'Cables');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'code' => 'CODE-EXACT']),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testGetOneByCodeFilterMatchesExactCode(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-GET-ONE', 'Fasteners');
        $this->entityManager->clear();

        $loaded = $this->repository->getOneBy(['code' => 'CODE-GET-ONE', 'locale' => 'en', 'stage' => 'live']);

        $this->assertSame($matching->getUuid(), $loaded->getUuid());
    }

    public function testGetOneByCodeFilterWorksWithTheProductAdminSelect(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-ADMIN', 'Fasteners');
        $this->entityManager->clear();

        $loaded = $this->repository->getOneBy(
            ['code' => 'CODE-ADMIN', 'locale' => 'en', 'stage' => 'live'],
            [ProductRepositoryInterface::GROUP_SELECT_PRODUCT_ADMIN => true],
        );

        $this->assertSame($matching->getUuid(), $loaded->getUuid());
    }

    public function testFindOneByCodeFilterMatchesExactCode(): void
    {
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-FIND-ONE', 'Fasteners');
        $this->entityManager->clear();

        $loaded = $this->repository->findOneBy(['code' => 'CODE-FIND-ONE', 'locale' => 'en', 'stage' => 'live']);

        $this->assertInstanceOf(ProductInterface::class, $loaded);
        $this->assertSame($matching->getUuid(), $loaded->getUuid());
    }

    public function testFindOneByCodeWithLoadGhostFindsAProductWithoutContentInTheLocale(): void
    {
        [$product] = $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-GHOST', 'Fasteners');
        $this->entityManager->clear();

        $this->assertNull($this->repository->findOneBy(['code' => 'CODE-GHOST', 'locale' => 'de', 'stage' => 'live']));

        $loaded = $this->repository->findOneBy(['code' => 'CODE-GHOST', 'locale' => 'de', 'stage' => 'live', 'loadGhost' => true]);

        $this->assertInstanceOf(ProductInterface::class, $loaded);
        $this->assertSame($product->getUuid(), $loaded->getUuid());
    }

    public function testFindByCodeWithoutLocaleOrStageThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        \iterator_to_array($this->repository->findBy(['code' => 'ANY']), false);
    }

    /**
     * @return array{ProductInterface, AttributeInterface}
     */
    private function createLiveProductWithTextAttributeValue(string $code, string $attributeKey, string $value): array
    {
        $attribute = $this->createTextAttribute($attributeKey);

        $product = $this->repository->createNew();

        $unlocalized = $product->createDimensionContent();
        $unlocalized->setStage('live');
        $unlocalized->setVersion(0);
        $unlocalized->setCode($code);
        $product->addDimensionContent($unlocalized);

        $localized = $product->createDimensionContent();
        $localized->setLocale('en');
        $localized->setStage('live');
        $localized->setVersion(0);
        $localized->setTitle($code . ' Title');
        $product->addDimensionContent($localized);

        $this->repository->add($product);
        $this->entityManager->persist($unlocalized);
        $this->entityManager->persist($localized);

        $attributeValue = new ProductAttributeValue($unlocalized, $attribute, $attributeKey);
        $attributeValue->setText($value);
        $this->entityManager->persist($attributeValue);

        $this->entityManager->flush();

        return [$product, $attribute];
    }

    private function unlocalizedDimensionContent(ProductInterface $product): ProductDimensionContentInterface
    {
        foreach ($product->getDimensionContents() as $dimensionContent) {
            if (null === $dimensionContent->getLocale()) {
                return $dimensionContent;
            }
        }

        throw new \RuntimeException('Unlocalized dimension content not found.');
    }

    private function createTextAttribute(string $key): AttributeInterface
    {
        $container = self::getContainer();
        /** @var AttributeGroupRepositoryInterface $attributeGroupRepository */
        $attributeGroupRepository = $container->get(AttributeGroupRepositoryInterface::class);

        $group = $attributeGroupRepository->createNew();
        $attributeGroupRepository->add($group);

        $attribute = new Attribute($group);
        $attribute->setKey($key);
        $attribute->setType(AttributeInterface::TYPE_TEXT_SINGLE_LINE);
        $this->entityManager->persist($attribute);
        $this->entityManager->flush();

        return $attribute;
    }

    public function testFindByAttributeValuesFilterMatchesTextValueSubstring(): void
    {
        [$matching, $attribute] = $this->createLiveProductWithTextAttributeValue('AV-1', 'material', 'Brass');
        $this->createLiveProductWithTextAttributeValue('AV-2', 'material-other', 'Steel');
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [['attribute' => $attribute, 'value' => 'ras']],
            ]),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByAttributeValuesFilterMatchesNumericValueExactly(): void
    {
        $attribute = $this->createTextAttribute('current');
        $attribute->setType(AttributeInterface::TYPE_NUMBER);
        $this->entityManager->flush();

        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget 16A', 'AV-NUM-1', 'Fasteners');
        [$other] = $this->createLiveProductWithTitleCodeAndFamily('Widget 160A', 'AV-NUM-2', 'Fasteners');

        foreach ([[$matching, 16.0], [$other, 160.0]] as [$product, $number]) {
            $attributeValue = new ProductAttributeValue($this->unlocalizedDimensionContent($product), $attribute, 'current');
            $attributeValue->setNumber($number);
            $this->entityManager->persist($attributeValue);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [['attribute' => $attribute, 'value' => '16']],
            ]),
            false,
        );

        $uuids = \array_map(static fn (ProductInterface $p): string => $p->getUuid(), $products);

        $this->assertSame([$matching->getUuid()], $uuids);
    }

    public function testFindByAttributeValuesFilterMatchesOptionValue(): void
    {
        $attribute = $this->createTextAttribute('color');
        $attribute->setType(AttributeInterface::TYPE_OPTION_SINGLE);

        $option = new AttributeOption($attribute, 'red');
        $attribute->addOption($option);
        $this->entityManager->persist($option);
        $this->entityManager->flush();

        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Red', 'AV-OPT-1', 'Fasteners');

        $attributeValue = new ProductAttributeValue($this->unlocalizedDimensionContent($matching), $attribute, 'color');
        $attributeValue->setAttributeOption($option);
        $this->entityManager->persist($attributeValue);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [['attribute' => $attribute, 'value' => 'red']],
            ]),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByAttributeValuesFilterAndsMultiplePairs(): void
    {
        $material = $this->createTextAttribute('material-and');
        $finish = $this->createTextAttribute('finish-and');

        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Both', 'AV-AND-1', 'Fasteners');
        [$partial] = $this->createLiveProductWithTitleCodeAndFamily('Widget Partial', 'AV-AND-2', 'Fasteners');

        $matchingContent = $this->unlocalizedDimensionContent($matching);
        $materialValue = new ProductAttributeValue($matchingContent, $material, 'material-and');
        $materialValue->setText('Brass');
        $this->entityManager->persist($materialValue);
        $finishValue = new ProductAttributeValue($matchingContent, $finish, 'finish-and');
        $finishValue->setText('Matte');
        $this->entityManager->persist($finishValue);

        $partialMaterialValue = new ProductAttributeValue($this->unlocalizedDimensionContent($partial), $material, 'material-and');
        $partialMaterialValue->setText('Brass');
        $this->entityManager->persist($partialMaterialValue);

        $this->entityManager->flush();
        $this->entityManager->clear();

        $material = $this->entityManager->getRepository(Attribute::class)->find($material->getUuid());
        $finish = $this->entityManager->getRepository(Attribute::class)->find($finish->getUuid());
        $this->assertNotNull($material);
        $this->assertNotNull($finish);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [
                    ['attribute' => $material, 'value' => 'Brass'],
                    ['attribute' => $finish, 'value' => 'Matte'],
                ],
            ]),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByAttributeValuesFilterMatchesAVariantAgainstItsParentsValuesToo(): void
    {
        $material = $this->createTextAttribute('material-parent');
        $finish = $this->createTextAttribute('finish-variant');

        [$parent] = $this->createLiveProductWithTitleCodeAndFamily('Widget Parent', 'AV-PAR-1', 'Fasteners');
        [$matching] = $this->createLiveProductWithTitleCodeAndFamily('Widget Matte', 'AV-PAR-2', 'Fasteners');
        [$other] = $this->createLiveProductWithTitleCodeAndFamily('Widget Glossy', 'AV-PAR-3', 'Fasteners');
        $matching->setType(ProductInterface::TYPE_VARIANT);
        $matching->setParent($parent);
        $other->setType(ProductInterface::TYPE_VARIANT);
        $other->setParent($parent);

        $materialValue = new ProductAttributeValue($this->unlocalizedDimensionContent($parent), $material, 'material-parent');
        $materialValue->setText('Brass');
        $this->entityManager->persist($materialValue);

        foreach ([[$matching, 'Matte'], [$other, 'Glossy']] as [$variant, $text]) {
            $finishValue = new ProductAttributeValue($this->unlocalizedDimensionContent($variant), $finish, 'finish-variant');
            $finishValue->setText($text);
            $this->entityManager->persist($finishValue);
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        $material = $this->entityManager->getRepository(Attribute::class)->find($material->getUuid());
        $finish = $this->entityManager->getRepository(Attribute::class)->find($finish->getUuid());
        $this->assertNotNull($material);
        $this->assertNotNull($finish);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [
                    ['attribute' => $material, 'value' => 'Brass'],
                    ['attribute' => $finish, 'value' => 'Matte'],
                ],
            ]),
            false,
        );

        $this->assertCount(1, $products);
        $this->assertSame($matching->getUuid(), $products[0]->getUuid());
    }

    public function testFindByAttributeValuesFilterReturnsNoMatchWhenValueDiffers(): void
    {
        [, $attribute] = $this->createLiveProductWithTextAttributeValue('AV-NOMATCH', 'material-nomatch', 'Brass');
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $products = \iterator_to_array(
            $this->repository->findBy([
                'locale' => 'en',
                'stage' => 'live',
                'attributeValues' => [['attribute' => $attribute, 'value' => 'Steel']],
            ]),
            false,
        );

        $this->assertSame([], $products);
    }

    public function testFindByAttributeValuesWithoutLocaleOrStageThrows(): void
    {
        $attribute = $this->createTextAttribute('material-throws');

        $this->expectException(\InvalidArgumentException::class);

        \iterator_to_array(
            $this->repository->findBy(['attributeValues' => [['attribute' => $attribute, 'value' => 'Brass']]]),
            false,
        );
    }

    public function testFindIdentifiersByReturnsUuids(): void
    {
        $a = $this->createAndPersistProduct('I1');
        $b = $this->createAndPersistProduct('I2');
        $this->entityManager->clear();

        $result = $this->repository->findIdentifiersBy();
        $ids = \is_array($result) ? $result : \iterator_to_array($result, false);

        \sort($ids);
        $expected = [$a->getUuid(), $b->getUuid()];
        \sort($expected);

        $this->assertSame($expected, $ids);
    }

    public function testFindIdentifiersByWithUuidFilter(): void
    {
        $a = $this->createAndPersistProduct('II1');
        $this->createAndPersistProduct('II2');
        $this->entityManager->clear();

        $result = $this->repository->findIdentifiersBy(['uuid' => $a->getUuid()]);
        $ids = \is_array($result) ? $result : \iterator_to_array($result, false);

        $this->assertSame([$a->getUuid()], \array_values($ids));
    }

    public function testFindIdentifiersByWithSortByUuid(): void
    {
        $this->createAndPersistProduct('IS1');
        $this->createAndPersistProduct('IS2');
        $this->createAndPersistProduct('IS3');
        $this->entityManager->clear();

        $result = $this->repository->findIdentifiersBy([], ['uuid' => 'asc']);
        $ids = \is_array($result) ? $result : \iterator_to_array($result, false);

        $ids = \array_values($ids);
        $sorted = $ids;
        \sort($sorted);

        $this->assertSame($sorted, $ids);
    }

    public function testRemoveDeletesProductFromDatabase(): void
    {
        $product = $this->createAndPersistProduct('TO-REMOVE');
        $uuid = $product->getUuid();

        $loaded = $this->repository->findOneBy(['uuid' => $uuid]);
        $this->assertInstanceOf(ProductInterface::class, $loaded);

        $this->repository->remove($loaded);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->assertNull($this->repository->findOneBy(['uuid' => $uuid]));
        $this->assertFalse($this->repository->existBy(['code' => 'TO-REMOVE']));
    }

    public function testRemoveDimensionContentDeletesAttachedDimensionContent(): void
    {
        $product = $this->repository->createNew();

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale('en');
        $dimensionContent->setStage('draft');

        $product->addDimensionContent($dimensionContent);

        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();

        $uuid = $product->getUuid();
        $this->entityManager->clear();

        // Reload and ensure dimension content exists
        $loaded = $this->repository->findOneBy(['uuid' => $uuid]);
        $this->assertInstanceOf(ProductInterface::class, $loaded);

        $dimensionContents = $loaded->getDimensionContents()->toArray();
        $this->assertCount(1, $dimensionContents);

        $this->repository->removeDimensionContent($dimensionContents[0]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->repository->findOneBy(['uuid' => $uuid]);
        $this->assertInstanceOf(ProductInterface::class, $reloaded);
        $this->assertCount(0, $reloaded->getDimensionContents()->toArray());
    }

    public function testCreateQueryBuilderReturnsQueryBuilder(): void
    {
        $qb = $this->doctrineRepository->createQueryBuilder([]);

        $this->assertSame(QueryBuilder::class, $qb::class);
    }

    public function testCreateQueryBuilderWithUuidFilterReturnsExpectedResult(): void
    {
        $product = $this->createAndPersistProduct('QB');
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $qb = $this->doctrineRepository->createQueryBuilder(['uuid' => $uuid]);
        /** @var ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();

        $this->assertCount(1, $result);
        $this->assertSame($uuid, $result[0]->getUuid());
    }

    /**
     * The caller's key order is the ORDER BY order. `DimensionContentQueryEnhancer::addFilters()`
     * also knows `created`, so it used to append it ahead of `position` and decide the order alone.
     */
    public function testCreateQueryBuilderSortsInTheOrderTheKeysWereGiven(): void
    {
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['locale' => 'en', 'stage' => 'live'],
            ['position' => 'asc', 'created' => 'asc', 'uuid' => 'asc'],
        );

        $this->assertOrderBy('product.position asc, product.created asc, product.uuid asc', $qb);
        // getDQL() only concatenates the parts; an unmapped field fails when the query is parsed.
        $qb->getQuery()->getResult();
    }

    /** A dimension content field keeps its place among the product's own. */
    public function testCreateQueryBuilderSortsAcrossBothAliasesInOneOrder(): void
    {
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['locale' => 'en', 'stage' => 'live'],
            ['position' => 'asc', 'title' => 'desc'],
        );

        $this->assertOrderBy('product.position asc, filterDimensionContent.title desc', $qb);
        $qb->getQuery()->getResult();
    }

    /** Every alias maps to a real column, including the ones no caller in this bundle passes. */
    public function testCreateQueryBuilderSortsByEveryKnownField(): void
    {
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['locale' => 'en', 'stage' => 'live'],
            [
                'uuid' => 'asc',
                'position' => 'asc',
                'created' => 'asc',
                'changed' => 'desc',
                'title' => 'asc',
                'authored' => 'desc',
                'workflowPublished' => 'desc',
            ],
        );

        $this->assertOrderBy(
            'product.uuid asc, product.position asc, product.created asc, product.changed desc,'
            . ' filterDimensionContent.title asc, filterDimensionContent.authored desc,'
            . ' filterDimensionContent.workflowPublished desc',
            $qb,
        );
        $qb->getQuery()->getResult();
    }

    /** doctrine/orm 3.7 renders the direction upper case, older versions echo the string they were given. */
    private function assertOrderBy(string $expected, QueryBuilder $qb): void
    {
        $dql = (string) \preg_replace_callback(
            '/ (ASC|DESC)\b/i',
            static fn (array $match): string => ' ' . \strtolower($match[1]),
            $qb->getDQL(),
        );

        $this->assertStringEndsWith('ORDER BY ' . $expected, $dql);
    }

    /** The clause order decides the row order, not just the DQL string. */
    public function testCreateQueryBuilderReturnsRowsInTheRequestedOrder(): void
    {
        $first = $this->createLiveProduct('en', 'B', 0);
        $last = $this->createLiveProduct('en', 'A', 1);
        $this->entityManager->clear();

        $byPosition = $this->doctrineRepository->createQueryBuilder(
            ['locale' => 'en', 'stage' => 'live'],
            ['position' => 'asc', 'title' => 'asc'],
        );

        /** @var ProductInterface[] $result */
        $result = $byPosition->getQuery()->getResult();
        $this->assertSame(
            [$first->getUuid(), $last->getUuid()],
            [$result[0]->getUuid(), $result[1]->getUuid()],
        );

        // Same two rows, and the dimension content field now decides: the order flips.
        $byTitle = $this->doctrineRepository->createQueryBuilder(
            ['locale' => 'en', 'stage' => 'live'],
            ['title' => 'asc', 'position' => 'asc'],
        );

        /** @var ProductInterface[] $flipped */
        $flipped = $byTitle->getQuery()->getResult();
        $this->assertSame(
            [$last->getUuid(), $first->getUuid()],
            [$flipped[0]->getUuid(), $flipped[1]->getUuid()],
        );
    }

    /**
     * Without `locale` and `stage` the dimension content is not joined. A field we know but cannot
     * reach would order the rows arbitrarily, so it is a caller mistake rather than a field to skip.
     */
    public function testCreateQueryBuilderRejectsDimensionContentFieldsWithoutTheJoin(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Sorting by "title" requires both "locale" and "stage" filters.');

        $this->doctrineRepository->createQueryBuilder(
            ['uuids' => ['01a01e90-f47c-7822-8206-b3464acc3a13']],
            ['title' => 'asc', 'position' => 'asc'],
        );
    }

    /** An unknown field stays silent: the caller cannot have meant a column that does not exist. */
    public function testCreateQueryBuilderIgnoresUnknownSortFields(): void
    {
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['uuids' => ['01a01e90-f47c-7822-8206-b3464acc3a13']],
            ['nonExistingField' => 'asc', 'position' => 'asc'],
        );

        $this->assertOrderBy('product.position asc', $qb);
        $qb->getQuery()->getResult();
    }

    private function createLiveProduct(
        string $locale,
        string $title,
        int $position,
    ): ProductInterface {
        $product = $this->repository->createNew();
        $product->setPosition($position);

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale($locale);
        $dimensionContent->setStage('live');
        $dimensionContent->setTitle($title);

        $product->addDimensionContent($dimensionContent);
        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();

        return $product;
    }

    public function testCreateQueryBuilderWithAdminGroupSelectIncludesDimensionContents(): void
    {
        $product = $this->repository->createNew();

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale('en');
        $dimensionContent->setStage('draft');
        $product->addDimensionContent($dimensionContent);

        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        // The admin select group resolves dimension contents for a concrete
        // locale + stage; without them getEffectiveDimensionAttributes() defaults
        // locale to null and the criteria filters to "locale IS NULL", excluding
        // the localized dimension content created above.
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['uuid' => $uuid, 'locale' => 'en', 'stage' => 'draft'],
            [],
            [ProductRepositoryInterface::GROUP_SELECT_PRODUCT_ADMIN => true],
        );

        /** @var ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();

        $this->assertCount(1, $result);
        $this->assertSame($uuid, $result[0]->getUuid());
    }

    /**
     * Branch B: sort by 'created' field triggers the elseif branch in createQueryBuilder.
     * We pass a uuid filter (non-empty $filters) so the dimension-content enhancer's
     * empty-filter+sortBy shortcut is NOT triggered; only the sortBy loop is exercised.
     */
    public function testFindBySortByCreatedAsc(): void
    {
        $p1 = $this->createAndPersistProduct('CR1');
        $p2 = $this->createAndPersistProduct('CR2');
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(
                ['uuids' => [$p1->getUuid(), $p2->getUuid()]],
                ['created' => 'asc'],
            ),
            false,
        );

        $this->assertCount(2, $products);
    }

    /**
     * Branch B2: sort by 'position' triggers the third elseif in createQueryBuilder. As above, a
     * non-empty filter keeps the enhancer's empty-filter+sortBy shortcut out of the way.
     */
    public function testFindBySortByPositionAsc(): void
    {
        $first = $this->createAndPersistProduct('POS1');
        $second = $this->createAndPersistProduct('POS2');
        $first->setPosition(2);
        $second->setPosition(1);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $products = \iterator_to_array(
            $this->repository->findBy(
                ['uuids' => [$first->getUuid(), $second->getUuid()]],
                ['position' => 'asc'],
            ),
            false,
        );

        $this->assertCount(2, $products);
        $this->assertSame(
            [$second->getUuid(), $first->getUuid()],
            \array_map(static fn (ProductInterface $product): string => $product->getUuid(), $products),
        );
    }

    /**
     * Branch C: passing a falsy value for a select group key causes the loop to `continue`
     * without expanding the group. The query should still return products normally.
     */
    public function testCreateQueryBuilderWithFalsySelectGroupIsSkipped(): void
    {
        $product = $this->createAndPersistProduct('FALSY');
        $this->entityManager->clear();

        $qb = $this->doctrineRepository->createQueryBuilder(
            [],
            [],
            [ProductRepositoryInterface::GROUP_SELECT_PRODUCT_ADMIN => false],
        );

        /** @var ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();

        $uuids = \array_map(static fn (ProductInterface $p) => $p->getUuid(), $result);
        $this->assertContains($product->getUuid(), $uuids);
    }

    /**
     * Branch D: GROUP_SELECT_PRODUCT_WEBSITE expands SELECT_PRODUCT_CONTENT with the
     * website content-admin select group, hitting the website branch of the SELECTS constant.
     */
    public function testCreateQueryBuilderWithWebsiteGroupSelectIncludesDimensionContents(): void
    {
        $product = $this->repository->createNew();

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale('en');
        $dimensionContent->setStage('live');
        $product->addDimensionContent($dimensionContent);

        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $qb = $this->doctrineRepository->createQueryBuilder(
            ['uuid' => $uuid, 'locale' => 'en', 'stage' => 'live'],
            [],
            [ProductRepositoryInterface::GROUP_SELECT_PRODUCT_WEBSITE => true],
        );

        /** @var ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();

        $this->assertCount(1, $result);
        $this->assertSame($uuid, $result[0]->getUuid());
    }

    /**
     * Branch E: SELECT_PRODUCT_CONTENT with an explicit 'dimensionAttributes' key hits lines 307-308
     * in createQueryBuilder, where $contentSelects and $dimensionAttributes are read from sub-keys.
     */
    public function testCreateQueryBuilderWithExplicitDimensionAttributes(): void
    {
        $product = $this->repository->createNew();

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale('en');
        $dimensionContent->setStage('draft');
        $product->addDimensionContent($dimensionContent);

        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        // This is the key: SELECT_PRODUCT_CONTENT with explicit 'dimensionAttributes' key
        // hits lines 307-308 in createQueryBuilder
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['uuid' => $uuid],
            [],
            [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                    'dimensionAttributes' => [
                        'locale' => 'en',
                        'stage' => 'draft',
                    ],
                    'selects' => [
                        DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true,
                    ],
                ],
            ],
        );

        /** @var \Sulu\Product\Domain\Model\ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();
        $this->assertCount(1, $result);
        $this->assertSame($uuid, $result[0]->getUuid());
    }

    /**
     * Branch A: SELECT_PRODUCT_CONTENT is set directly without a `dimensionAttributes` sub-key.
     * This hits the else branch (lines 309-312) where $contentSelects = $contentConfig
     * and $dimensionAttributes = $filters.
     */
    public function testCreateQueryBuilderWithSelectProductContentWithoutDimensionAttributes(): void
    {
        $product = $this->repository->createNew();

        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale('en');
        $dimensionContent->setStage('draft');
        $product->addDimensionContent($dimensionContent);

        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        // Pass SELECT_PRODUCT_CONTENT directly as an array WITHOUT a 'dimensionAttributes' key.
        // The value is an array of content-enhancer selects — no 'dimensionAttributes' sub-key,
        // triggering the else branch: $contentSelects = $contentConfig, $dimensionAttributes = $filters.
        $qb = $this->doctrineRepository->createQueryBuilder(
            ['uuid' => $uuid, 'locale' => 'en', 'stage' => 'draft'],
            [],
            [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                    DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true,
                ],
            ],
        );

        /** @var ProductInterface[] $result */
        $result = $qb->getQuery()->getResult();

        $this->assertCount(1, $result);
        $this->assertSame($uuid, $result[0]->getUuid());
    }

    /**
     * SELECT_PRODUCT_FAMILY joins the family and its attributes onto the dimension content,
     * so normalizers can walk them without a query per attribute.
     */
    public function testSelectProductFamilyLoadsTheFamilyAttributesWithTheProduct(): void
    {
        $container = self::getContainer();
        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('color');
        $attribute->setType(AttributeInterface::TYPE_TEXT_SINGLE_LINE);
        $attributeRepository->add($attribute);

        $family = $this->productFamilyRepository->createNew();
        $family->setKey(\uniqid('family-'));
        $family->addFamilyAttribute(new ProductFamilyAttribute($family, $attribute));
        $this->productFamilyRepository->add($family);

        $product = $this->repository->createNew();
        $pdc = $product->createDimensionContent();
        $pdc->setProductFamily($family);
        $product->addDimensionContent($pdc);
        $this->repository->add($product);
        $this->entityManager->persist($pdc);
        $this->entityManager->flush();

        $uuid = $product->getUuid();
        $attributeUuid = $attribute->getUuid();
        $this->entityManager->clear();

        $selects = [
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true,
            ],
            ProductRepositoryInterface::SELECT_PRODUCT_FAMILY => true,
        ];

        $loaded = $this->repository->getOneBy(['uuid' => $uuid], $selects);

        $queriesBefore = $this->countSelectQueries();

        $familyAttributes = [];
        foreach ($loaded->getDimensionContents() as $dimensionContent) {
            $productFamily = $dimensionContent->getProductFamily();
            if (null === $productFamily) {
                continue;
            }

            foreach ($productFamily->getFamilyAttributes() as $familyAttribute) {
                $familyAttributes[] = $familyAttribute->getAttribute()->getUuid();
            }
        }

        $this->assertSame([$attributeUuid], $familyAttributes);
        $this->assertSame($queriesBefore, $this->countSelectQueries(), 'walking the family graph must not query');
    }

    /**
     * SELECT_PRODUCT_ATTRIBUTES loads the values with their attributes, option names and the labels
     * of attribute and group: the product query plus one query each, however many attributes there are.
     */
    #[DataProvider('provideEntryPoints')]
    public function testSelectProductAttributesLoadsWhatTheValuesReadWithTheProduct(string $method): void
    {
        $uuid = $this->createProductWithTwoOptionAttributes();

        $queriesBefore = $this->countSelectQueries();

        $loaded = $this->loadWithAttributes($method, $uuid);

        $labels = [];
        foreach ($loaded->getDimensionContents() as $loadedDimensionContent) {
            foreach ($loadedDimensionContent->getAttributes() as $value) {
                $attribute = $value->getAttribute();
                $optionKey = $value->getAttributeOptionKey();
                $this->assertNotNull($optionKey);
                $labels[$attribute->getKey()] = [
                    $attribute->getTranslation('de')?->getName(),
                    $attribute->getGroup()->getTranslation('de')?->getName(),
                    $attribute->getOption($optionKey)?->getTranslation('de')?->getName(),
                ];
            }
        }

        \ksort($labels);
        $this->assertSame(['finish' => ['Oberflaeche', 'Optik', 'Matt'], 'size' => ['Groesse', 'Optik', 'Gross']], $labels);
        $this->assertSame(
            $queriesBefore + 5,
            $this->countSelectQueries(),
            'the product, the values with their attributes, the options, the attribute labels and the groups',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEntryPoints(): iterable
    {
        yield 'getOneBy' => ['getOneBy'];
        yield 'findOneBy' => ['findOneBy'];
        yield 'findBy' => ['findBy'];
    }

    /**
     * An array picks what is loaded next to the values and their attributes; what is not picked stays lazy.
     *
     * @param array<string, bool>|true $select
     * @param list<string> $loaded
     */
    #[DataProvider('providePickedParts')]
    public function testSelectProductAttributesLoadsOnlyThePickedParts(array|bool $select, array $loaded, int $queries): void
    {
        $uuid = $this->createProductWithTwoOptionAttributes();

        $queriesBefore = $this->countSelectQueries();

        $product = $this->repository->getOneBy(['uuid' => $uuid], $this->attributeSelects($select));

        $this->assertSame($queriesBefore + $queries, $this->countSelectQueries());

        $found = [];
        $values = 0;
        foreach ($product->getDimensionContents() as $dimensionContent) {
            foreach ($dimensionContent->getAttributes() as $value) {
                ++$values;
                $attribute = $value->getAttribute();
                $group = $attribute->getGroup();

                $found[] = [
                    'translations' => $this->isInitialized($attribute, 'translations'),
                    'group' => !$this->entityManager->getUnitOfWork()->isUninitializedObject($group) && $this->isInitialized($group, 'translations'),
                    'options' => $this->isInitialized($attribute, 'options') && $this->areOptionTranslationsInitialized($attribute),
                ];
            }
        }

        $this->assertSame(2, $values);
        foreach ($found as $parts) {
            $this->assertSame($loaded, \array_keys(\array_filter($parts)));
        }
    }

    /**
     * The queries on top of the product: the values with their attributes, the attributes with their
     * translations (and the group joined), the group's translations, the options with their translations.
     *
     * @return iterable<string, array{array<string, bool>|true, list<string>, int}>
     */
    public static function providePickedParts(): iterable
    {
        yield 'true loads everything' => [true, ['translations', 'group', 'options'], 5];
        yield 'all keys' => [['translations' => true, 'group' => true, 'options' => true], ['translations', 'group', 'options'], 5];
        yield 'translations' => [['translations' => true], ['translations'], 3];
        yield 'group' => [['group' => true], ['group'], 4];
        yield 'options' => [['options' => true], ['options'], 4];
        yield 'translations and options' => [['translations' => true, 'options' => true], ['translations', 'options'], 4];
        yield 'nothing picked loads the values and their attributes' => [['translations' => false], [], 2];
        yield 'an empty array loads nothing' => [[], [], 1];
    }

    public function testSelectProductAttributesRejectsAnUnknownPart(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('knows the keys "translations", "group" and "options", got "labels"');

        $product = $this->repository->createNew();
        $product->addDimensionContent($product->createDimensionContent());
        $this->repository->add($product);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $this->repository->getOneBy(['uuid' => $uuid], $this->attributeSelects(['labels' => true]));
    }

    public function testSelectProductAttributesLoadsSeveralProductsInOneGo(): void
    {
        $container = self::getContainer();
        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $uuids = [];
        foreach (['finish' => 'Matt', 'size' => 'Gross'] as $key => $optionName) {
            $attribute = $attributeRepository->createNew($group);
            $attribute->setKey($key);
            $attribute->setType(AttributeInterface::TYPE_OPTION_SINGLE);
            $option = new AttributeOption($attribute, 'option');
            $option->addTranslation(new AttributeOptionTranslation($option, 'de', $optionName));
            $attribute->addOption($option);
            $attributeRepository->add($attribute);

            $product = $this->repository->createNew();
            $this->repository->add($product);
            $dimensionContent = $product->createDimensionContent();
            $product->addDimensionContent($dimensionContent);
            $dimensionContent->addAttribute(new ProductAttributeValue($dimensionContent, $attribute, $key, $option));
            $this->entityManager->persist($dimensionContent);
            $uuids[] = $product->getUuid();
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $queriesBefore = $this->countSelectQueries();

        $names = [];
        foreach ($this->repository->findBy(['uuids' => $uuids], [], $this->attributeSelects()) as $product) {
            foreach ($product->getDimensionContents() as $dimensionContent) {
                foreach ($dimensionContent->getAttributes() as $value) {
                    $names[] = $value->getAttribute()->getOption('option')?->getTranslation('de')?->getName();
                }
            }
        }

        \sort($names);
        $this->assertSame(['Gross', 'Matt'], $names);
        $this->assertSame($queriesBefore + 5, $this->countSelectQueries(), 'the same queries as for one product');
    }

    public function testSelectProductAttributesWithoutValuesLoadsNothingMore(): void
    {
        $product = $this->repository->createNew();
        $product->addDimensionContent($product->createDimensionContent());
        $this->repository->add($product);
        $this->entityManager->flush();

        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $queriesBefore = $this->countSelectQueries();

        $loaded = $this->loadWithAttributes('getOneBy', $uuid);

        foreach ($loaded->getDimensionContents() as $dimensionContent) {
            $this->assertCount(0, $dimensionContent->getAttributes());
        }

        $this->assertSame($queriesBefore + 2, $this->countSelectQueries(), 'the product and the values');
    }

    public function testSelectProductAttributesNeedsTheProductContent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->repository->findOneBy(['uuid' => '00000000-0000-0000-0000-000000000000'], [
            ProductRepositoryInterface::SELECT_PRODUCT_ATTRIBUTES => true,
        ]);
    }

    public function testSelectProductAttributesWithoutProductsLoadsNothing(): void
    {
        $queriesBefore = $this->countSelectQueries();

        $products = \iterator_to_array($this->repository->findBy(['uuids' => ['00000000-0000-0000-0000-000000000000']], [], $this->attributeSelects()));

        $this->assertSame([], $products);
        $this->assertSame($queriesBefore + 1, $this->countSelectQueries());
    }

    /**
     * The associations and the additional webspaces of several products load in one query each, so
     * the mergers read them without a query per dimension content.
     */
    public function testSelectProductAssociationsAndAdditionalWebspacesLoadSeveralProductsInOneQueryEach(): void
    {
        $target = $this->createAndPersistProduct('TARGET');

        $uuids = [];
        foreach (['A', 'B'] as $code) {
            $product = $this->repository->createNew();
            $dimensionContent = $product->createDimensionContent();
            $dimensionContent->setLocale('de');
            $dimensionContent->setCode($code);
            $dimensionContent->setAdditionalWebspaces(['sulu-io']);
            $dimensionContent->addAssociation(new ProductAssociation($dimensionContent, $target, 'suitable'));
            $product->addDimensionContent($dimensionContent);
            $this->repository->add($product);
            $this->entityManager->persist($dimensionContent);
            $uuids[] = $product->getUuid();
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $queriesBefore = $this->countSelectQueries();

        $loaded = [];
        foreach ($this->repository->findBy(['uuids' => $uuids], [], [
            ...$this->attributeSelects([]),
            ProductRepositoryInterface::SELECT_PRODUCT_ASSOCIATIONS => true,
            ProductRepositoryInterface::SELECT_PRODUCT_ADDITIONAL_WEBSPACES => true,
        ]) as $product) {
            foreach ($product->getDimensionContents() as $dimensionContent) {
                $loaded[$dimensionContent->getCode()] = [
                    \array_map(static fn ($association) => $association->getTarget()->getUuid(), $dimensionContent->getAssociations()),
                    $dimensionContent->getAdditionalWebspaces(),
                ];
            }
        }

        \ksort($loaded);
        $this->assertSame([
            'A' => [[$target->getUuid()], ['sulu-io']],
            'B' => [[$target->getUuid()], ['sulu-io']],
        ], $loaded);
        $this->assertSame($queriesBefore + 3, $this->countSelectQueries(), 'the products, the associations and the webspaces');
    }

    /** A product loaded earlier in the request keeps its collections, loading it again does not query them. */
    public function testSelectProductAssociationsSkipsCollectionsAlreadyLoaded(): void
    {
        $target = $this->createAndPersistProduct('TARGET');
        $product = $this->repository->createNew();
        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->addAssociation(new ProductAssociation($dimensionContent, $target, 'suitable'));
        $product->addDimensionContent($dimensionContent);
        $this->repository->add($product);
        $this->entityManager->persist($dimensionContent);
        $this->entityManager->flush();
        $uuid = $product->getUuid();
        $this->entityManager->clear();

        $selects = [
            ...$this->attributeSelects([]),
            ProductRepositoryInterface::SELECT_PRODUCT_ASSOCIATIONS => true,
        ];
        $this->repository->getOneBy(['uuid' => $uuid], $selects);

        /** @var DebugDataHolder $debugDataHolder */
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        /** @var list<array{sql: string}> $queriesBefore */
        $queriesBefore = $debugDataHolder->getData()['default'] ?? [];

        $loaded = $this->repository->getOneBy(['uuid' => $uuid], $selects);

        /** @var list<array{sql: string}> $queries */
        $queries = $debugDataHolder->getData()['default'] ?? [];
        $associationQueries = \array_filter(
            \array_slice($queries, \count($queriesBefore)),
            static fn (array $query): bool => \str_contains($query['sql'], 'pr_product_associations'),
        );
        $this->assertSame([], $associationQueries);
        foreach ($loaded->getDimensionContents() as $loadedDimensionContent) {
            $this->assertCount(1, $loadedDimensionContent->getAssociations());
        }
    }

    /** The families of several products load with their translations in one query, so each product reads its family's name without one. */
    public function testSelectProductFamilyTranslationsLoadsTheFamiliesOfSeveralProductsInOneQuery(): void
    {
        $uuids = [];
        foreach (['Sofa', 'Chair'] as $name) {
            $family = $this->createFamily();
            $family->addTranslation(new ProductFamilyTranslation($family, 'de', $name));

            $product = $this->repository->createNew();
            $dimensionContent = $product->createDimensionContent();
            $dimensionContent->setProductFamily($family);
            $product->addDimensionContent($dimensionContent);
            $this->repository->add($product);
            $this->entityManager->persist($dimensionContent);
            $uuids[] = $product->getUuid();
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $queriesBefore = $this->countSelectQueries();

        $names = [];
        foreach ($this->repository->findBy(['uuids' => $uuids], [], [
            ...$this->attributeSelects([]),
            ProductRepositoryInterface::SELECT_PRODUCT_FAMILY_TRANSLATIONS => true,
        ]) as $product) {
            foreach ($product->getDimensionContents() as $dimensionContent) {
                $names[] = $dimensionContent->getProductFamily()?->getTranslation('de')?->getName();
            }
        }

        \sort($names);
        $this->assertSame(['Chair', 'Sofa'], $names);
        $this->assertSame($queriesBefore + 2, $this->countSelectQueries(), 'the products and the families with their translations');
    }

    public function testSelectProductFamilyTranslationsWithoutFamiliesLoadsNothingMore(): void
    {
        $uuid = $this->createAndPersistProduct('NO-FAMILY')->getUuid();
        $this->entityManager->clear();

        $queriesBefore = $this->countSelectQueries();

        $this->repository->getOneBy(['uuid' => $uuid], [
            ...$this->attributeSelects([]),
            ProductRepositoryInterface::SELECT_PRODUCT_FAMILY_TRANSLATIONS => true,
        ]);

        $this->assertSame($queriesBefore + 1, $this->countSelectQueries());
    }

    #[DataProvider('provideCollectionSelects')]
    public function testACollectionSelectNeedsTheProductContent(string $select): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->repository->findOneBy(['uuid' => '00000000-0000-0000-0000-000000000000'], [$select => true]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCollectionSelects(): iterable
    {
        yield 'associations' => [ProductRepositoryInterface::SELECT_PRODUCT_ASSOCIATIONS];
        yield 'additional webspaces' => [ProductRepositoryInterface::SELECT_PRODUCT_ADDITIONAL_WEBSPACES];
        yield 'family translations' => [ProductRepositoryInterface::SELECT_PRODUCT_FAMILY_TRANSLATIONS];
    }

    /**
     * A product with two option attributes of one group, one value in the unlocalized and one in the
     * German dimension content, as the website loads them.
     */
    private function createProductWithTwoOptionAttributes(): string
    {
        $container = self::getContainer();
        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);

        $group = $groupRepository->createNew();
        $group->addTranslation(new AttributeGroupTranslation($group, 'de', 'Optik'));
        $groupRepository->add($group);

        $values = [];
        foreach (['finish' => ['Oberflaeche', 'matte', 'Matt'], 'size' => ['Groesse', 'large', 'Gross']] as $key => [$label, $optionKey, $optionName]) {
            $attribute = $attributeRepository->createNew($group);
            $attribute->setKey($key);
            $attribute->setType(AttributeInterface::TYPE_OPTION_SINGLE);
            $attribute->addTranslation(new AttributeTranslation($attribute, 'de', $label));
            foreach ([$optionKey => $optionName, 'other' => 'Andere'] as $otherKey => $name) {
                $option = new AttributeOption($attribute, $otherKey);
                $option->addTranslation(new AttributeOptionTranslation($option, 'de', $name));
                $attribute->addOption($option);
            }
            $attributeRepository->add($attribute);
            $values[] = [$attribute, $attribute->getOption($optionKey)];
        }

        // the website loads the unlocalized and the localized dimension content, each with its values
        $product = $this->repository->createNew();
        $this->repository->add($product);
        foreach ($values as $index => [$attribute, $option]) {
            $dimensionContent = $product->createDimensionContent();
            $dimensionContent->setLocale(0 === $index ? null : 'de');
            $product->addDimensionContent($dimensionContent);
            $dimensionContent->addAttribute(new ProductAttributeValue($dimensionContent, $attribute, $attribute->getKey(), $option));
            $this->entityManager->persist($dimensionContent);
        }
        $this->entityManager->flush();

        $uuid = $product->getUuid();
        $this->entityManager->clear();

        return $uuid;
    }

    private function loadWithAttributes(string $method, string $uuid): ProductInterface
    {
        $selects = $this->attributeSelects();

        return match ($method) {
            'getOneBy' => $this->repository->getOneBy(['uuid' => $uuid], $selects),
            'findOneBy' => $this->repository->findOneBy(['uuid' => $uuid], $selects) ?? throw new \LogicException('Product not found.'),
            default => [...$this->repository->findBy(['uuids' => [$uuid]], [], $selects)][0],
        };
    }

    private function isInitialized(object $entity, string $property): bool
    {
        $collection = (new \ReflectionProperty($entity, $property))->getValue($entity);
        $this->assertInstanceOf(PersistentCollection::class, $collection);

        return $collection->isInitialized();
    }

    private function areOptionTranslationsInitialized(AttributeInterface $attribute): bool
    {
        foreach ($attribute->getOptions() as $option) {
            if (!$this->isInitialized($option, 'translations')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool>|true $attributes
     *
     * @return array<string, mixed>
     */
    private function attributeSelects(array|bool $attributes = true): array
    {
        return [
            ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                'dimensionAttributes' => ['locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT, 'version' => DimensionContentInterface::CURRENT_VERSION],
                'selects' => [],
            ],
            ProductRepositoryInterface::SELECT_PRODUCT_ATTRIBUTES => $attributes,
        ];
    }

    public function testGetOneByEmptyCodeMatchesNoProduct(): void
    {
        $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-A', 'Fasteners');
        $this->createLiveProductWithTitleCodeAndFamily('Widget Max', 'CODE-B', 'Fasteners');
        $this->entityManager->clear();

        $this->expectException(ProductNotFoundException::class);

        $this->repository->getOneBy(['code' => '', 'locale' => 'en', 'stage' => 'live']);
    }

    public function testFindByEmptyCodeMatchesNothing(): void
    {
        $this->createLiveProductWithTitleCodeAndFamily('Widget Pro', 'CODE-A', 'Fasteners');
        $this->entityManager->clear();

        $this->assertSame([], \iterator_to_array(
            $this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'code' => '']),
            false,
        ));
    }

    /**
     * Live carries the given code and text, the draft of the same product a different one.
     *
     * @return array{ProductInterface, AttributeInterface}
     */
    private function createProductWhoseDraftDiffersFromLive(string $liveCode, string $draftCode, string $liveText, string $draftText, string $attributeKey): array
    {
        $attribute = $this->createTextAttribute($attributeKey);
        $product = $this->repository->createNew();

        $contents = [];
        foreach (['live' => [$liveCode, $liveText], 'draft' => [$draftCode, $draftText]] as $stage => [$code, $text]) {
            $unlocalized = $product->createDimensionContent();
            $unlocalized->setStage($stage);
            $unlocalized->setVersion(0);
            $unlocalized->setCode($code);
            $product->addDimensionContent($unlocalized);

            $localized = $product->createDimensionContent();
            $localized->setLocale('en');
            $localized->setStage($stage);
            $localized->setVersion(0);
            $localized->setTitle($code . ' Title');
            $product->addDimensionContent($localized);

            $contents[$stage] = [$unlocalized, $localized, $text];
        }

        $this->repository->add($product);
        foreach ($contents as [$unlocalized, $localized, $text]) {
            $this->entityManager->persist($unlocalized);
            $this->entityManager->persist($localized);

            $value = new ProductAttributeValue($unlocalized, $attribute, $attributeKey);
            $value->setText($text);
            $this->entityManager->persist($value);
        }

        $this->entityManager->flush();

        return [$product, $attribute];
    }

    public function testFindByCodeOnlyMatchesTheRequestedStage(): void
    {
        [$product] = $this->createProductWhoseDraftDiffersFromLive('LIVE-CODE', 'DRAFT-CODE', 'Brass', 'Steel', 'material');
        $this->entityManager->clear();

        $byDraftCode = \iterator_to_array($this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'code' => 'DRAFT-CODE']), false);
        $byLiveCode = \iterator_to_array($this->repository->findBy(['locale' => 'en', 'stage' => 'live', 'code' => 'LIVE-CODE']), false);

        $this->assertSame([], $byDraftCode, 'a draft code must not match a live search');
        $this->assertCount(1, $byLiveCode, 'the live code must match once, not once per stage');
        $this->assertSame($product->getUuid(), $byLiveCode[0]->getUuid());
    }

    public function testFindByAttributeValuesOnlyMatchesTheRequestedStage(): void
    {
        [$product, $attribute] = $this->createProductWhoseDraftDiffersFromLive('LIVE-AV', 'DRAFT-AV', 'Brass', 'Steel', 'material');
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $byDraftValue = \iterator_to_array($this->repository->findBy([
            'locale' => 'en',
            'stage' => 'live',
            'attributeValues' => [['attribute' => $attribute, 'value' => 'Steel']],
        ]), false);
        $byLiveValue = \iterator_to_array($this->repository->findBy([
            'locale' => 'en',
            'stage' => 'live',
            'attributeValues' => [['attribute' => $attribute, 'value' => 'Brass']],
        ]), false);

        $this->assertSame([], $byDraftValue, 'a draft value must not match a live search');
        $this->assertCount(1, $byLiveValue);
        $this->assertSame($product->getUuid(), $byLiveValue[0]->getUuid());
    }
}
