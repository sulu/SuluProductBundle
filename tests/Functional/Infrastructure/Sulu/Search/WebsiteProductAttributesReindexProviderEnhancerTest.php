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

namespace Sulu\Product\Tests\Functional\Infrastructure\Sulu\Search;

use CmsIg\Seal\EngineInterface;
use CmsIg\Seal\Reindex\ReindexConfig;
use CmsIg\Seal\Reindex\ReindexProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\AttributeRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class WebsiteProductAttributesReindexProviderEnhancerTest extends SuluTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );
    }

    public function testAVariantInheritsTheSharedValuesOfItsParent(): void
    {
        self::purgeDatabase();

        // `note` is localized and `weight`/`colour` are not, so values land on both the localized
        // and the unlocalized dimension content row.
        $weightId = $this->createAttribute('weight', 'Weight', AttributeInterface::TYPE_NUMBER, false);
        $colourId = $this->createAttribute('colour', 'Colour', AttributeInterface::TYPE_OPTION_SINGLE, false, ['red' => 'Red', 'blue' => 'Blue']);
        $noteId = $this->createAttribute('note', 'Note', AttributeInterface::TYPE_TEXT_SINGLE_LINE, true);

        $familyId = $this->createProductFamily([
            $weightId => [],
            $colourId => ['mode' => 'variant_specific'],
            $noteId => [],
        ]);
        $parentId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $this->putAttributes($parentId, [$weightId => 2.5, $noteId => 'Gold plated']);
        $redId = $this->createVariant($parentId);
        $this->putVariantAttributes($parentId, $redId, [$colourId => 'red']);
        $blueId = $this->createVariant($parentId);
        $this->putVariantAttributes($parentId, $blueId, [$colourId => 'blue']);
        $this->publish($parentId);
        $this->publishVariant($parentId, $redId);
        $this->publishVariant($parentId, $blueId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        // A variant shows its own axis value plus the parent's shared values.
        $red = $engine->getDocument('website', 'products__' . $redId . '__en');
        $redProduct = $red['product'];
        $this->assertIsArray($redProduct);
        $this->assertSame(['weight' => [2.5]], $redProduct['attributes_numeric_values']);
        $this->assertIsArray($redProduct['attributes_text_values']);
        $this->assertSame(['colour:red'], $redProduct['attributes_text_values'], 'A text attribute is not filterable.');
        $this->assertIsArray($red['content']);
        $this->assertContains('Colour: Red', $red['content'], 'The option label, not its key, is searchable.');
        $this->assertNotContains('Colour: Blue', $red['content']);
        $this->assertContains('Note: Gold plated', $red['content']);
        $this->assertContains('Weight: 2.5', $red['content']);

        $blue = $engine->getDocument('website', 'products__' . $blueId . '__en');
        $blueProduct = $blue['product'];
        $this->assertIsArray($blueProduct);
        $this->assertIsArray($blueProduct['attributes_text_values']);
        $this->assertContains('colour:blue', $blueProduct['attributes_text_values']);
        $this->assertNotContains('colour:red', $blueProduct['attributes_text_values']);
    }

    public function testProductWithoutVariantsShowsOnlyItsOwnValues(): void
    {
        self::purgeDatabase();

        $weightId = $this->createAttribute('weight', 'Weight', AttributeInterface::TYPE_NUMBER, false);
        $resistanceId = $this->createAttribute('resistance', 'Resistance', AttributeInterface::TYPE_NUMBER, false, [], ['unit' => 'OHM']);
        $sinceId = $this->createAttribute('since', 'Since', AttributeInterface::TYPE_DATE, false);
        $noteId = $this->createAttribute('note', 'Note', AttributeInterface::TYPE_TEXT_SINGLE_LINE, true);

        $familyId = $this->createProductFamily([
            $weightId => [],
            $resistanceId => [],
            $sinceId => [],
            $noteId => [],
        ]);
        $firstId = $this->createProduct($familyId, 'First', ProductInterface::TYPE_PRODUCT, [
            'image' => ['id' => 42],
            'shortDescription' => '<p>Gold plated</p><p>Contacts &amp; shell</p>',
        ], ['description' => 'Excerpt text']);
        $this->putAttributes($firstId, [$weightId => 1.5, $resistanceId => 5, $sinceId => '2024-03-01', $noteId => 'First note']);
        $secondId = $this->createProduct($familyId, 'Second', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($secondId, [$weightId => 3.0]);
        $this->publish($firstId);
        $this->publish($secondId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $first = $engine->getDocument('website', 'products__' . $firstId . '__en');
        $firstProduct = $first['product'];
        $this->assertIsArray($firstProduct);
        $this->assertIsArray($firstProduct['attributes_numeric_values']);
        $this->assertSame([1.5], $firstProduct['attributes_numeric_values']['weight']);
        $this->assertSame([5.0], $firstProduct['attributes_numeric_values']['resistance']);
        $this->assertSame([], $firstProduct['attributes_text_values']);
        $this->assertIsArray($first['content']);
        $this->assertContains('Note: First note', $first['content']);
        $this->assertContains('Weight: 1.5', $first['content']);
        $this->assertContains('Resistance: 5 Ω', $first['content'], 'A number is shown with the symbol of the attribute\'s unit.');
        $this->assertContains('Since: 2024-03-01', $first['content'], 'A date is shown as the admin shows it, not as its timestamp.');
        $this->assertContains('Excerpt text', $first['content'], 'The details are appended to the content of the enhancers before.');
        $this->assertContains("Gold plated\nContacts & shell", $first['content'], 'The short description is rich text, converted like an editor field.');
        $this->assertSame('42', $first['mediaId'], 'Without a template or excerpt image, the details image is used.');

        $second = $engine->getDocument('website', 'products__' . $secondId . '__en');
        $secondProduct = $second['product'];
        $this->assertIsArray($secondProduct);
        $this->assertSame(['weight' => [3.0]], $secondProduct['attributes_numeric_values']);
        $this->assertSame([], $secondProduct['attributes_text_values']);
        $this->assertIsArray($second['content']);
        $this->assertNotContains('Note: First note', $second['content']);
    }

    public function testANonFilterableAttributeIsOnlySearchable(): void
    {
        self::purgeDatabase();

        $weightId = $this->createAttribute('weight', 'Weight', AttributeInterface::TYPE_NUMBER, false, [], [], false);
        $colourId = $this->createAttribute('colour', 'Colour', AttributeInterface::TYPE_OPTION_SINGLE, false, ['red' => 'Red'], [], false);
        $familyId = $this->createProductFamily([$weightId => [], $colourId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$weightId => 2.5, $colourId => 'red']);
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertSame([], $product['attributes_numeric_values']);
        $this->assertSame([], $product['attributes_text_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Weight: 2.5', $document['content']);
        $this->assertContains('Colour: Red', $document['content']);
    }

    public function testMultiOptionsAddsAFilterValuePerSelectedOptionAndTheirNamesToTheContent(): void
    {
        self::purgeDatabase();

        $coloursId = $this->createAttribute('colours', 'Colours', AttributeInterface::TYPE_OPTION_MULTI, false, ['red' => 'Red', 'blue' => 'Blue', 'green' => 'Green']);
        $familyId = $this->createProductFamily([$coloursId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $otherId = $this->createProduct($familyId, 'Wire', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$coloursId => ['red', 'blue']]);
        $this->putAttributes($otherId, [$coloursId => ['green']]);
        $this->publish($productId);
        $this->publish($otherId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertIsArray($product['attributes_text_values']);
        $this->assertEqualsCanonicalizing(['colours:red', 'colours:blue'], $product['attributes_text_values']);
        $this->assertSame([], $product['attributes_numeric_values']);
        $this->assertIsArray($document['content']);
        $this->assertTrue(
            \in_array('Colours: Red, Blue', $document['content'], true) || \in_array('Colours: Blue, Red', $document['content'], true),
            'The option names, not their keys, are searchable.',
        );

        $other = $engine->getDocument('website', 'products__' . $otherId . '__en');
        $otherProduct = $other['product'];
        $this->assertIsArray($otherProduct);
        $this->assertSame(['colours:green'], $otherProduct['attributes_text_values']);
        $this->assertIsArray($other['content']);
        $this->assertContains('Colours: Green', $other['content']);
    }

    public function testANonFilterableMultiOptionsIsOnlySearchable(): void
    {
        self::purgeDatabase();

        $coloursId = $this->createAttribute('colours', 'Colours', AttributeInterface::TYPE_OPTION_MULTI, false, ['red' => 'Red', 'blue' => 'Blue'], [], false);
        $familyId = $this->createProductFamily([$coloursId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$coloursId => ['blue']]);
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertSame([], $product['attributes_text_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Colours: Blue', $document['content']);
    }

    public function testAMultiOptionsRowWithoutAnOptionIsIgnored(): void
    {
        self::purgeDatabase();

        $coloursId = $this->createAttribute('colours', 'Colours', AttributeInterface::TYPE_OPTION_MULTI, false, ['red' => 'Red', 'blue' => 'Blue']);
        $familyId = $this->createProductFamily([$coloursId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$coloursId => ['red', 'blue']]);
        // The row of an option that was deleted keeps its value key, the option's uuid, but has no option.
        $blueOptionUuid = self::getEntityManager()->createQueryBuilder()
            ->select('attributeOption.uuid')
            ->from(AttributeOption::class, 'attributeOption')
            ->where('attributeOption.key = :key')
            ->setParameter('key', 'blue')
            ->getQuery()
            ->getSingleScalarResult();
        self::getEntityManager()->createQueryBuilder()
            ->update(ProductAttributeValue::class, 'value')
            ->set('value.attributeOption', ':noOption')
            ->where('value.valueKey = :valueKey')
            ->setParameter('noOption', null)
            ->setParameter('valueKey', $blueOptionUuid)
            ->getQuery()
            ->execute();
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertSame(['colours:red'], $product['attributes_text_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Colours: Red', $document['content']);
    }

    public function testAFilterableRangeAddsItsBoundsToTheFilterField(): void
    {
        self::purgeDatabase();

        $temperatureId = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE, false, [], ['unit' => 'CELSIUS']);
        $lengthId = $this->createAttribute('length', 'Length', AttributeInterface::TYPE_NUMBER_RANGE, false, [], ['min' => 0, 'max' => 100]);
        $familyId = $this->createProductFamily([$temperatureId => [], $lengthId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$temperatureId => ['from' => -20, 'to' => 60], $lengthId => ['from' => 1.5]]);
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertEquals(['temperature' => [-20.0, 60.0], 'length' => [1.5, 100.0]], $product['attributes_numeric_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Temperature: -20 – 60 °C', $document['content']);
        $this->assertContains('Length: ≥ 1.5', $document['content'], 'The content keeps the open side.');
    }

    public function testANonFilterableRangeIsOnlySearchable(): void
    {
        self::purgeDatabase();

        $temperatureId = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE, false, [], ['unit' => 'CELSIUS'], false);
        $lengthId = $this->createAttribute('length', 'Length', AttributeInterface::TYPE_NUMBER_RANGE, false, [], [], false);
        $familyId = $this->createProductFamily([$temperatureId => [], $lengthId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$temperatureId => ['from' => -20, 'to' => 60], $lengthId => ['from' => 1.5]]);
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertSame([], $product['attributes_numeric_values']);
        $this->assertSame([], $product['attributes_text_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Temperature: -20 – 60 °C', $document['content']);
        $this->assertContains('Length: ≥ 1.5', $document['content']);
    }

    public function testABooleanAddsItsLabelOnlyWhenTrue(): void
    {
        self::purgeDatabase();

        $waterproofId = $this->createAttribute('waterproof', 'Waterproof', AttributeInterface::TYPE_BOOLEAN, false);
        $dimmableId = $this->createAttribute('dimmable', 'Dimmable', AttributeInterface::TYPE_BOOLEAN, false);
        $fragileId = $this->createAttribute('fragile', 'Fragile', AttributeInterface::TYPE_BOOLEAN, false, [], [], false);
        $familyId = $this->createProductFamily([$waterproofId => [], $dimmableId => [], $fragileId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$waterproofId => 'true', $dimmableId => 'false', $fragileId => 'true']);
        $this->publish($productId);

        /** @var EngineInterface $engine */
        $engine = self::getContainer()->get('cmsig_seal.engine.default');

        $document = $engine->getDocument('website', 'products__' . $productId . '__en');
        $product = $document['product'];
        $this->assertIsArray($product);
        $this->assertSame(['waterproof:true', 'dimmable:false'], $product['attributes_text_values']);
        $this->assertIsArray($document['content']);
        $this->assertContains('Waterproof', $document['content']);
        $this->assertContains('Fragile', $document['content'], 'A non-filterable boolean is still searchable.');
        $this->assertNotContains('Dimmable', $document['content']);
    }

    public function testASecondReindexInTheSameProcessReadsTheCurrentValues(): void
    {
        self::purgeDatabase();

        $weightId = $this->createAttribute('weight', 'Weight', AttributeInterface::TYPE_NUMBER, false);
        $familyId = $this->createProductFamily([$weightId => []]);
        $productId = $this->createProduct($familyId, 'Cable', ProductInterface::TYPE_PRODUCT);
        $this->putAttributes($productId, [$weightId => 2.5]);
        $this->publish($productId);

        /** @var ReindexProviderInterface $provider */
        $provider = self::getContainer()->get('sulu_product.website_product_reindex_provider');
        $reindexConfig = ReindexConfig::create()
            ->withIndex('website')
            ->withIdentifiers(['products__' . $productId . '__en']);

        $this->assertSame(['weight' => [2.5]], $this->numericValues($provider, $reindexConfig));

        self::getEntityManager()->createQueryBuilder()
            ->update(ProductAttributeValue::class, 'value')
            ->set('value.number', ':number')
            ->setParameter('number', 4.0)
            ->getQuery()
            ->execute();

        $this->assertSame(['weight' => [4.0]], $this->numericValues($provider, $reindexConfig));
    }

    /**
     * @return array<mixed>
     */
    private function numericValues(ReindexProviderInterface $provider, ReindexConfig $reindexConfig): array
    {
        $documents = \iterator_to_array($provider->provide($reindexConfig), false);
        $this->assertCount(1, $documents);
        $product = $documents[0]['product'] ?? null;
        $this->assertIsArray($product);
        $numericValues = $product['attributes_numeric_values'];
        $this->assertIsArray($numericValues);

        return $numericValues;
    }

    /**
     * @param array<string, string> $options option key => english name
     * @param array<string, mixed> $config
     */
    private function createAttribute(string $key, string $name, string $type, bool $localized, array $options = [], array $config = [], bool $filterable = true): string
    {
        $container = self::getContainer();
        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey($key);
        $attribute->setType($type);
        $attribute->setLocalized($localized);
        $attribute->setConfig($config);
        $attribute->setFilterable($filterable && AttributeInterface::TYPE_TEXT_SINGLE_LINE !== $type);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', $name));
        foreach ($options as $optionKey => $optionName) {
            $option = new AttributeOption($attribute, $optionKey);
            $option->addTranslation(new AttributeOptionTranslation($option, 'en', $optionName));
            $attribute->addOption($option);
        }
        $attributeRepository->add($attribute);
        $entityManager->flush();

        return $attribute->getUuid();
    }

    /**
     * @param array<string, array{required?: bool, mode?: string}> $attributes keyed by attribute id
     */
    private function createProductFamily(array $attributes = []): string
    {
        $normalized = [];
        foreach ($attributes as $attributeId => $entry) {
            $normalized[] = [
                'id' => $attributeId,
                'required' => $entry['required'] ?? false,
                'mode' => $entry['mode'] ?? 'shared',
            ];
        }

        $this->client->request('POST', '/admin/api/product-families.json?locale=en', [], [], [], \json_encode(\array_filter([
            'locale' => 'en',
            'name' => 'Test Family',
            'key' => \uniqid('family-'),
            'attributes' => $normalized ?: null,
        ], static fn ($value) => null !== $value)) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $familyId = $data['id'];
        $this->assertIsString($familyId);

        return $familyId;
    }

    /**
     * @param array<string, mixed> $details
     * @param array<string, mixed> $excerpt
     */
    private function createProduct(string $familyId, string $title, string $type, array $details = [], array $excerpt = []): string
    {
        /** @var int $counter */
        static $counter = 0;
        ++$counter;

        $this->client->request('POST', '/admin/api/products.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'title' => $title,
            'url' => '/attribute-product-' . $counter,
            'productFamily' => $familyId,
            'type' => $type,
        ] + ([] !== $details ? ['details' => $details] : []) + ([] !== $excerpt ? ['excerpt' => $excerpt] : [])) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        return $id;
    }

    private function createVariant(string $parentId): string
    {
        /** @var int $counter */
        static $counter = 0;
        ++$counter;

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'code' => 'ATTRIBUTE-VARIANT-' . $counter,
            'title' => 'Variant ' . $counter,
            'url' => '/attribute-variant-' . $counter,
        ]) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        return $id;
    }

    /**
     * @param array<string, mixed> $attributes attribute id => value
     */
    private function putAttributes(string $id, array $attributes): void
    {
        $this->client->request('PUT', '/admin/api/products/' . $id . '.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'attributes' => $attributes,
        ]) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    /**
     * @param array<string, mixed> $attributes attribute id => value
     */
    private function putVariantAttributes(string $parentId, string $id, array $attributes): void
    {
        $this->client->request('PUT', '/admin/api/products/' . $parentId . '/variants/' . $id . '.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'attributes' => $attributes,
        ]) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    private function publish(string $id): void
    {
        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    private function publishVariant(string $parentId, string $variantId): void
    {
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }
}
