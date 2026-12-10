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

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductAttributeValueInterface;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductAttributeValueRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Doctrine\Repository\ProductAttributeValueRepository;
use Sulu\Product\Tests\Functional\CountsSelectQueriesTrait;

#[CoversClass(ProductAttributeValueRepository::class)]
class ProductAttributeValueRepositoryTest extends SuluTestCase
{
    use CountsSelectQueriesTrait;

    private ProductAttributeValueRepositoryInterface $repository;

    private ProductRepositoryInterface $productRepository;

    private AttributeGroupRepositoryInterface $attributeGroupRepository;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $this->productRepository = $productRepository;

        /** @var AttributeGroupRepositoryInterface $attributeGroupRepository */
        $attributeGroupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        $this->attributeGroupRepository = $attributeGroupRepository;

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $this->entityManager = $entityManager;

        // private and not consumed by any service of the test application, so not fetchable from the container
        $this->repository = new ProductAttributeValueRepository($entityManager);

        self::purgeDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    private function createAttribute(string $key = 'material'): AttributeInterface
    {
        $group = $this->attributeGroupRepository->createNew();
        $this->attributeGroupRepository->add($group);

        $attribute = new Attribute($group);
        $attribute->setKey($key);
        $attribute->setType(AttributeInterface::TYPE_TEXT_SINGLE_LINE);
        $this->entityManager->persist($attribute);
        $this->entityManager->flush();

        return $attribute;
    }

    /**
     * @return array{ProductInterface, ProductDimensionContentInterface}
     */
    private function createProductWithDimensionContent(?string $locale, string $stage, int $version): array
    {
        $product = $this->productRepository->createNew();
        $dimensionContent = $product->createDimensionContent();
        $dimensionContent->setLocale($locale);
        $dimensionContent->setStage($stage);
        $dimensionContent->setVersion($version);
        $product->addDimensionContent($dimensionContent);

        $this->productRepository->add($product);
        $this->entityManager->persist($dimensionContent);

        return [$product, $dimensionContent];
    }

    private function createValue(
        AttributeInterface $attribute,
        ProductDimensionContentInterface $dimensionContent,
        string $text,
        string $valueKey = ProductAttributeValueInterface::DEFAULT_VALUE_KEY,
    ): ProductAttributeValue {
        $value = new ProductAttributeValue($dimensionContent, $attribute, $attribute->getKey(), valueKey: $valueKey);
        $value->setText($text);
        $this->entityManager->persist($value);

        return $value;
    }

    private function createMultiOptionsAttribute(): AttributeInterface
    {
        $attribute = $this->createAttribute('colours');
        $attribute->setType(AttributeInterface::TYPE_OPTION_MULTI);
        $attribute->addOption(new AttributeOption($attribute, 'red'));
        $attribute->addOption(new AttributeOption($attribute, 'blue'));
        $this->entityManager->flush();

        return $attribute;
    }

    /**
     * A row of an option_multi attribute: its value key is the uuid of its option.
     */
    private function createOptionValue(
        AttributeInterface $attribute,
        ProductDimensionContentInterface $dimensionContent,
        string $optionKey,
    ): ProductAttributeValue {
        $option = $attribute->getOption($optionKey);
        $this->assertNotNull($option);
        $value = new ProductAttributeValue($dimensionContent, $attribute, $attribute->getKey(), $option, $option->getUuid());
        $this->entityManager->persist($value);

        return $value;
    }

    public function testSecondValueWithTheSameValueKeyIsRejected(): void
    {
        $attribute = $this->createAttribute();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, 'Brass');
        $this->createValue($attribute, $dimensionContent, 'Steel');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->flush();
    }

    public function testValuesWithDifferentValueKeysAreAllowed(): void
    {
        $attribute = $this->createAttribute();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, '1', 'from');
        $this->createValue($attribute, $dimensionContent, '2', 'to');
        $this->entityManager->flush();

        $this->assertCount(2, $this->repository->findBy(['attribute' => $attribute]));
    }

    public function testAValueLongerThan255CharactersIsStoredInFull(): void
    {
        $text = \str_repeat("IEC 61076-2-103 · 10 mm²\n", 50);

        $attribute = $this->createAttribute();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, $text);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $results = $this->repository->findBy(['attribute' => $attribute]);

        $this->assertCount(1, $results);
        $this->assertSame($text, $results[0]->getText());
    }

    public function testTwoRowsOfOneOptionAreRejected(): void
    {
        $attribute = $this->createMultiOptionsAttribute();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createOptionValue($attribute, $dimensionContent, 'red');
        $this->createOptionValue($attribute, $dimensionContent, 'red');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->flush();
    }

    public function testRowsOfDifferentOptionsAreAllowed(): void
    {
        $attribute = $this->createMultiOptionsAttribute();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createOptionValue($attribute, $dimensionContent, 'red');
        $this->createOptionValue($attribute, $dimensionContent, 'blue');
        $this->entityManager->flush();

        $this->assertCount(2, $this->repository->findBy(['attribute' => $attribute]));
    }

    public function testRowsOfOptionsDifferingOnlyInCaseAreAllowedBecauseTheirValueKeysAreUuids(): void
    {
        $attribute = $this->createAttribute('sizes');
        $attribute->setType(AttributeInterface::TYPE_OPTION_MULTI);
        $attribute->addOption(new AttributeOption($attribute, 'XL'));
        $attribute->addOption(new AttributeOption($attribute, 'xl'));
        $this->entityManager->flush();
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createOptionValue($attribute, $dimensionContent, 'XL');
        $this->createOptionValue($attribute, $dimensionContent, 'xl');
        $this->entityManager->flush();

        $this->assertCount(2, $this->repository->findBy(['attribute' => $attribute]));
    }

    public function testTheSameValueKeyIsAllowedPerAttributeAndDimensionContent(): void
    {
        $attribute = $this->createAttribute('material');
        $otherAttribute = $this->createAttribute('finish');
        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        [, $otherDimensionContent] = $this->createProductWithDimensionContent(null, 'draft', 0);
        $this->createValue($attribute, $dimensionContent, 'Brass');
        $this->createValue($otherAttribute, $dimensionContent, 'Steel');
        $this->createValue($attribute, $otherDimensionContent, 'Copper');
        $this->entityManager->flush();

        $this->assertCount(2, $this->repository->findBy(['attribute' => $attribute]));
    }

    public function testFindByAttributeReturnsOnlyMatchingAttributeValues(): void
    {
        $attribute = $this->createAttribute('material');
        $otherAttribute = $this->createAttribute('finish');

        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, 'Brass');
        $this->createValue($otherAttribute, $dimensionContent, 'Steel');
        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $results = $this->repository->findBy(['attribute' => $attribute]);

        $this->assertCount(1, $results);
        $this->assertSame('Brass', $results[0]->getText());
    }

    public function testFindByAttributeUuidsReturnsOnlyValuesOfTheGivenAttributes(): void
    {
        $material = $this->createAttribute('material');
        $finish = $this->createAttribute('finish');
        $colour = $this->createAttribute('colour');

        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($material, $dimensionContent, 'Brass');
        $this->createValue($finish, $dimensionContent, 'Matt');
        $this->createValue($colour, $dimensionContent, 'Red');
        $this->entityManager->flush();
        $this->entityManager->clear();

        $results = $this->repository->findBy(['attributeUuids' => [$material->getUuid(), $colour->getUuid()]]);

        $texts = \array_map(static fn (ProductAttributeValueInterface $value): ?string => $value->getText(), $results);
        \sort($texts);
        $this->assertSame(['Brass', 'Red'], $texts);
    }

    public function testFindByProductReturnsOnlyValuesOfThatProduct(): void
    {
        $attribute = $this->createAttribute('material');

        [$product, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        [, $otherDimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, 'Brass');
        $this->createValue($attribute, $otherDimensionContent, 'Steel');
        $this->entityManager->flush();
        $this->entityManager->clear();

        $results = $this->repository->findBy(['product' => $product->getUuid()]);

        $this->assertCount(1, $results);
        $this->assertSame('Brass', $results[0]->getText());
    }

    public function testFindByStageFiltersOutDraftValues(): void
    {
        $attribute = $this->createAttribute();

        [, $liveContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $liveContent, 'Live Value');

        [, $draftContent] = $this->createProductWithDimensionContent(null, 'draft', 0);
        $this->createValue($attribute, $draftContent, 'Draft Value');

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $results = $this->repository->findBy(['attribute' => $attribute, 'stage' => 'live']);

        $this->assertCount(1, $results);
        $this->assertSame('Live Value', $results[0]->getText());
    }

    public function testFindByLocaleMatchesLocalizedAndUnlocalizedValues(): void
    {
        $attribute = $this->createAttribute();

        [, $enContent] = $this->createProductWithDimensionContent('en', 'live', 0);
        $this->createValue($attribute, $enContent, 'English Value');

        [, $deContent] = $this->createProductWithDimensionContent('de', 'live', 0);
        $this->createValue($attribute, $deContent, 'German Value');

        [, $unlocalizedContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $unlocalizedContent, 'Unlocalized Value');

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $results = $this->repository->findBy(['attribute' => $attribute, 'locale' => 'en']);

        $texts = \array_map(static fn (ProductAttributeValueInterface $value): ?string => $value->getText(), $results);
        \sort($texts);

        $this->assertSame(['English Value', 'Unlocalized Value'], $texts);
    }

    public function testFindByOnlyMatchesCurrentVersion(): void
    {
        $attribute = $this->createAttribute();

        [, $currentContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $currentContent, 'Current Version');

        [, $olderContent] = $this->createProductWithDimensionContent(null, 'live', 1);
        $this->createValue($attribute, $olderContent, 'Other Version');

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $results = $this->repository->findBy(['attribute' => $attribute]);

        $this->assertCount(1, $results);
        $this->assertSame('Current Version', $results[0]->getText());
    }

    public function testFindByWithoutFiltersReturnsAllValues(): void
    {
        $attribute = $this->createAttribute();

        [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
        $this->createValue($attribute, $dimensionContent, 'Any Value');

        $this->entityManager->flush();
        $this->entityManager->clear();

        $results = $this->repository->findBy();

        $this->assertNotEmpty($results);
    }

    public function testFindByOnEmptyDatabaseReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->repository->findBy());
    }

    public function testCountValuesOnEmptyDatabaseReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->repository->countValues());
    }

    public function testCountValuesGroupsIdenticalValuesMostCommonFirst(): void
    {
        $attribute = $this->createAttribute('material');

        foreach (['Brass', 'Steel', 'Brass', 'Brass', 'Steel', 'Zinc'] as $text) {
            [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
            $this->createValue($attribute, $dimensionContent, $text);
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $groups = $this->repository->countValues(['attribute' => $attribute, 'stage' => 'live']);

        $this->assertSame(
            [['Brass', 3], ['Steel', 2], ['Zinc', 1]],
            \array_map(static fn (array $group): array => [$group['value']->getText(), $group['count']], $groups),
        );
    }

    public function testCountValuesAppliesTheLimitAndTheStageFilter(): void
    {
        $attribute = $this->createAttribute('material');

        foreach ([['Brass', 'live'], ['Brass', 'live'], ['Steel', 'live'], ['Draft only', 'draft'], ['Draft only', 'draft'], ['Draft only', 'draft']] as [$text, $stage]) {
            [, $dimensionContent] = $this->createProductWithDimensionContent(null, $stage, 0);
            $this->createValue($attribute, $dimensionContent, $text);
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $groups = $this->repository->countValues(['attribute' => $attribute, 'stage' => 'live'], 1);

        $this->assertCount(1, $groups);
        $this->assertSame('Brass', $groups[0]['value']->getText());
        $this->assertSame(2, $groups[0]['count']);
    }

    public function testCountValuesGroupsOptionValuesByOptionAndSkipsEmptyValues(): void
    {
        $attribute = $this->createAttribute('color');
        $attribute->setType(AttributeInterface::TYPE_OPTION_SINGLE);
        $red = new AttributeOption($attribute, 'red');
        $red->addTranslation(new AttributeOptionTranslation($red, 'en', 'Red'));
        $blue = new AttributeOption($attribute, 'blue');
        $this->entityManager->persist($red);
        $this->entityManager->persist($blue);

        foreach ([$red, $red, $blue, null] as $option) {
            [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
            $value = new ProductAttributeValue($dimensionContent, $attribute, 'color');
            $value->setAttributeOption($option);
            $this->entityManager->persist($value);
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $groups = $this->repository->countValues(['attribute' => $attribute, 'stage' => 'live']);

        $this->assertSame(
            [['red', 2], ['blue', 1]],
            \array_map(static fn (array $group): array => [$group['value']->getAttributeOption()?->getKey(), $group['count']], $groups),
        );
    }

    public function testCountValuesRunsAFixedNumberOfSelectsRegardlessOfTheNumberOfValues(): void
    {
        $attribute = $this->createAttribute('material');

        foreach (\range(1, 30) as $i) {
            [, $dimensionContent] = $this->createProductWithDimensionContent(null, 'live', 0);
            $this->createValue($attribute, $dimensionContent, 'Value ' . ($i % 3));
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        $attribute = $this->entityManager->getRepository(Attribute::class)->find($attribute->getUuid());
        $this->assertNotNull($attribute);

        $before = $this->countSelectQueries();
        $this->repository->countValues(['attribute' => $attribute, 'stage' => 'live']);

        $this->assertLessThanOrEqual(2, $this->countSelectQueries() - $before, 'grouping and one representative load, not one query per value');
    }
}
