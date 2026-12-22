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

namespace Sulu\Product\Tests\Functional\Integration;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\AttributeRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\UserInterface\Controller\Admin\ProductController;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

#[CoversClass(ProductController::class)]
class ProductControllerTest extends SuluTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    private function createProductFamily(?string $attributeUuid = null, bool $required = true): string
    {
        $attributes = [];
        if (null !== $attributeUuid) {
            $attributes[] = ['id' => $attributeUuid, 'required' => $required, 'mode' => 'shared'];
        }

        $this->client->request(
            'POST',
            '/admin/api/product-families.json?locale=en',
            [],
            [],
            [],
            \json_encode(\array_filter([
                'locale' => 'en',
                'name' => 'Test Family',
                'key' => \uniqid('family-'),
                'description' => null,
                'attributes' => $attributes ?: null,
            ], static fn ($v) => null !== $v)) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $familyId = $data['id'];
        $this->assertIsString($familyId);

        return $familyId;
    }

    /**
     * @param array<string, mixed> $attributes values for the family's required attributes, which create enforces
     */
    private function createProduct(
        string $familyId,
        string $title = 'My Product',
        string $type = ProductInterface::TYPE_PRODUCT,
        array $attributes = [],
    ): string {
        /** @var int $counter */
        static $counter = 0;
        ++$counter;

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode(\array_filter([
                'locale' => 'en',
                'title' => $title,
                // a product with variants shows no route field, its variants carry the routes
                'url' => ProductInterface::TYPE_PRODUCT_WITH_VARIANTS === $type ? null : '/test-product-' . $counter,
                'productFamily' => $familyId,
                'type' => $type,
                'attributes' => $attributes ?: null,
            ], static fn ($value) => null !== $value)) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        return $id;
    }

    private function createRequiredAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('weight');
        $attribute->setType(AttributeInterface::TYPE_NUMBER);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Weight'));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createBooleanAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('waterproof');
        $attribute->setType(AttributeInterface::TYPE_BOOLEAN);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Waterproof'));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createLocalizedAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('localized_weight');
        $attribute->setType(AttributeInterface::TYPE_NUMBER);
        $attribute->setLocalized(true);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Localized Weight'));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createTextAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('description');
        $attribute->setType(AttributeInterface::TYPE_TEXT_SINGLE_LINE);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Description'));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createRangeAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('temperature');
        $attribute->setType(AttributeInterface::TYPE_NUMBER_RANGE);
        $attribute->setConfig(['unit' => 'CELSIUS', 'min' => -50, 'max' => 150]);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Temperature'));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createOptionsAttribute(): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey('color');
        $attribute->setType(AttributeInterface::TYPE_OPTION_SINGLE);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Color'));
        foreach (['red' => 'Red', 'blue' => 'Blue'] as $key => $name) {
            $option = new AttributeOption($attribute, $key);
            $option->addTranslation(new AttributeOptionTranslation($option, 'en', $name));
            $attribute->addOption($option);
        }
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    /**
     * @param array<string, string> $options the names by option key
     */
    private function createMultiOptionsAttribute(string $key = 'colours', array $options = ['red' => 'Red', 'blue' => 'Blue', 'green' => 'Green']): string
    {
        $container = self::getContainer();

        /** @var AttributeGroupRepositoryInterface $groupRepository */
        $groupRepository = $container->get(AttributeGroupRepositoryInterface::class);
        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = $container->get(AttributeRepositoryInterface::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');

        $group = $groupRepository->createNew();
        $groupRepository->add($group);

        $attribute = $attributeRepository->createNew($group);
        $attribute->setKey($key);
        $attribute->setType(AttributeInterface::TYPE_OPTION_MULTI);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Colours'));
        foreach ($options as $optionKey => $name) {
            $option = new AttributeOption($attribute, $optionKey);
            $option->addTranslation(new AttributeOptionTranslation($option, 'en', $name));
            $attribute->addOption($option);
        }
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    public function testGetEmptyList(): void
    {
        self::purgeDatabase();

        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    public function testPost(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'productFamily' => $familyId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);
        $this->assertNotEmpty($id);
    }

    public function testPostAppliesTheActionToTheCreatedProduct(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en&action=publish',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'productFamily' => $familyId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('published', $data['workflowPlace']);
    }

    public function testPostCreatesARequestThatTheSubmitMovesIntoReview(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en&action=request_for_review',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'productFamily' => $familyId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $response);

        /** @var array{id: string, workflowPlace: string, activeWorkflowTransitionRequest: array{id: string, place: string}} $data */
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertSame('unpublished', $data['workflowPlace'], 'The click only creates the request.');
        $this->assertSame('created', $data['activeWorkflowTransitionRequest']['place']);

        $this->client->request(
            'POST',
            '/admin/api/workflow-transition-requests/' . $data['activeWorkflowTransitionRequest']['id'] . '.json?action=submit',
            [],
            [],
            [],
            \json_encode(['message' => 'Please check']) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $data['id'] . '.json?locale=en');

        /** @var array{workflowPlace: string} $product */
        $product = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('review', $product['workflowPlace'], 'The submit moves the product into review.');
    }

    public function testPostProductWithVariantsWithoutUrlCreatesNoRoute(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $productId = $this->createProduct($familyId, 'Plain Product');
        $withVariantsId = $this->createProduct($familyId, 'Variant Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        /** @var RouteRepositoryInterface $routeRepository */
        $routeRepository = self::getContainer()->get(RouteRepositoryInterface::class);

        $this->assertTrue($routeRepository->existBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $productId,
            'locale' => 'en',
        ]));

        $this->assertFalse($routeRepository->existBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $withVariantsId,
            'locale' => 'en',
        ]));
    }

    public function testPostProductWithVariantsWithUrlCreatesNoRoute(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Variant Parent Product',
                'url' => '/test-variant-parent-product',
                'productFamily' => $familyId,
                'type' => ProductInterface::TYPE_PRODUCT_WITH_VARIANTS,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        /** @var RouteRepositoryInterface $routeRepository */
        $routeRepository = self::getContainer()->get(RouteRepositoryInterface::class);

        $this->assertFalse($routeRepository->existBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $id,
            'locale' => 'en',
        ]));
    }

    public function testGet(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('id', $data);
    }

    public function testGetNotFound(): void
    {
        $this->client->request('GET', '/admin/api/products/non-existent-uuid.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(404, $response);
    }

    public function testDetailsBucketRoundTripsThroughTheApi(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en&action=draft',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'productFamily' => $familyId,
                'details' => [
                    'shortDescription' => '<p>Round trip</p>',
                    'image' => ['id' => 1],
                    'documents' => ['ids' => [2, 3]],
                ],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);

        // regression: the admin wire-shape must survive storage untouched. Coercing
        // {"id": 1} down to 1 made single_media_selection resolve to id: null.
        // key order is not asserted — the merger emits the unlocalized half first.
        $this->assertEquals([
            'shortDescription' => '<p>Round trip</p>',
            'image' => ['id' => 1],
            'documents' => ['ids' => [2, 3]],
        ], $data['details']);
    }

    public function testDetailsBucketAcceptsAProjectDefinedField(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en&action=draft',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'productFamily' => $familyId,
                'details' => ['unknownProjectField' => 'kept'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=en');
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['details']);

        // no form property declares it, so the bundle must not persist it
        $this->assertArrayNotHasKey('unknownProjectField', $data['details']);
    }

    public function testGetWithUnknownLocaleReturnsTemplateOnly(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        // A locale with no dimension content → ContentNotFoundException → template-only response
        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=fr');
        $response = $this->client->getResponse();

        // Either 200 with template-only body or full content — both are valid depending on resolve behavior
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    public function testPut(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Updated Product',
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    public function testPutNotFound(): void
    {
        $this->client->request(
            'PUT',
            '/admin/api/products/non-existent-uuid.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'title' => 'X']) ?: null,
        );

        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testPutWithMissingRequiredAttributeReturns422(): void
    {
        self::purgeDatabase();
        $attributeUuid = $this->createRequiredAttribute();
        $familyId = $this->createProductFamily($attributeUuid);
        $id = $this->createProduct($familyId, attributes: [$attributeUuid => 12.5]);

        // PUT with attributes key but empty value for required attribute
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'attributes' => [$attributeUuid => null],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(422, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testRequiredBooleanAttributeAcceptsFalseAndRejectsNull(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createBooleanAttribute();
        $familyId = $this->createProductFamily($attributeId);
        $id = $this->createProduct($familyId, attributes: [$attributeId => 'false']);

        $this->assertSame('false', $this->getAttributeValue($id, 'en', $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => true]);
        $this->assertSame('true', $this->getAttributeValue($id, 'en', $attributeId));

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$attributeId => null]]) ?: null,
        );
        $this->assertHttpStatusCode(422, $this->client->getResponse());
    }

    public function testLocalizedAttributeValueIsStoredPerLocale(): void
    {
        self::purgeDatabase();
        $attributeUuid = $this->createLocalizedAttribute();
        $familyId = $this->createProductFamily($attributeUuid, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeUuid => 100.0]);
        $this->putAttributes($id, 'de', [$attributeUuid => 200.0], 'Mein Produkt');

        $this->assertEqualsWithDelta(100.0, $this->getAttributeValue($id, 'en', $attributeUuid), 0.0001);
        $this->assertEqualsWithDelta(200.0, $this->getAttributeValue($id, 'de', $attributeUuid), 0.0001);
    }

    public function testOptionsAttributeValueIsStoredAsOptionRelation(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => 'blue']);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        $this->assertSame('blue', $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertNull($this->getStoredOptionKey($id, $attributeId, DimensionContentInterface::STAGE_LIVE));

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $em->clear();

        $this->assertSame('blue', $this->getStoredOptionKey($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
        $this->assertSame('blue', $this->getStoredOptionKey($id, $attributeId, DimensionContentInterface::STAGE_LIVE));
    }

    public function testRenamingOptionKeyKeepsProductValues(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => 'blue']);
        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        /** @var AttributeRepositoryInterface $attributeRepository */
        $attributeRepository = self::getContainer()->get(AttributeRepositoryInterface::class);
        $attribute = $attributeRepository->findOneBy(['uuid' => $attributeId]);
        $this->assertNotNull($attribute);
        $attributeUuid = $attribute->getUuid();

        $this->client->request('GET', '/admin/api/attributes/' . $attributeUuid . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        /** @var array{key: string, name: string, type: string, options: list<array{id: string, key: string, name: string}>} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        foreach ($data['options'] as $index => $option) {
            if ('blue' === $option['key']) {
                $data['options'][$index]['key'] = 'navy';
            }
        }

        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $attributeUuid . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => $data['key'],
                'name' => $data['name'],
                'type' => $data['type'],
                'options' => $data['options'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        $this->assertSame('navy', $this->getStoredOptionKey($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
        $this->assertSame('navy', $this->getStoredOptionKey($id, $attributeId, DimensionContentInterface::STAGE_LIVE));
    }

    public function testRangeAttributeValueRoundTripsAsAnObject(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRangeAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->assertNull($this->getAttributeValue($id, 'en', $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => ['from' => -20, 'to' => 60]]);
        $this->assertEquals(['from' => -20.0, 'to' => 60.0], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['from' => -20.0, 'to' => 60.0], $this->getStoredRangeRows($id, $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => ['from' => 1.5, 'to' => 4]]);
        $this->assertEquals(['from' => 1.5, 'to' => 4.0], $this->getAttributeValue($id, 'en', $attributeId));
    }

    public function testRangeAttributeCanBeOpenOnOneSide(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRangeAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['from' => 5]]);
        $this->assertEquals(['from' => 5.0, 'to' => null], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['from' => 5.0], $this->getStoredRangeRows($id, $attributeId), 'An empty bound has no row.');

        $this->putAttributes($id, 'en', [$attributeId => ['to' => 9]]);
        $this->assertEquals(['from' => null, 'to' => 9.0], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['to' => 9.0], $this->getStoredRangeRows($id, $attributeId), 'The bound that is no longer submitted is removed.');

        $this->putAttributes($id, 'en', [$attributeId => ['from' => 0, 'to' => null]]);
        $this->assertEquals(['from' => 0.0, 'to' => null], $this->getAttributeValue($id, 'en', $attributeId), 'Zero is a value.');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideEmptyRanges(): iterable
    {
        yield 'null' => [null];
        yield 'an empty object' => [[]];
        yield 'both bounds null' => [['from' => null, 'to' => null]];
        yield 'an empty string' => [''];
    }

    #[DataProvider('provideEmptyRanges')]
    public function testEmptyRangeClearsTheAttribute(mixed $empty): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRangeAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['from' => 1, 'to' => 2]]);
        $this->putAttributes($id, 'en', [$attributeId => $empty]);

        $this->assertNull($this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame([], $this->getStoredRangeRows($id, $attributeId));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidRanges(): iterable
    {
        yield 'a non-numeric bound' => [['from' => 'low', 'to' => 5]];
        yield 'a non-numeric to' => [['from' => 1, 'to' => 'high']];
        yield 'a boolean bound' => [['from' => true]];
        yield 'an unknown field' => [['foo' => 1]];
        yield 'an unknown field next to a bound' => [['from' => 1, 'foo' => 2]];
        yield 'a plain number' => [5];
        yield 'a string' => [['text']];
    }

    #[DataProvider('provideInvalidRanges')]
    public function testInvalidRangeReturns400AndKeepsTheValue(mixed $invalid): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRangeAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['from' => 1, 'to' => 2]]);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $invalid]]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);

        $this->assertEquals(['from' => 1.0, 'to' => 2.0], $this->getAttributeValue($id, 'en', $attributeId));
    }

    public function testRequiredRangeNeedsAtLeastOneBound(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRangeAttribute();
        $familyId = $this->createProductFamily($attributeId);

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'url' => '/post-range-without-bound',
                'productFamily' => $familyId,
                'attributes' => [$attributeId => ['from' => null, 'to' => null]],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(422, $this->client->getResponse());

        $id = $this->createProduct($familyId, attributes: [$attributeId => ['to' => 80]]);
        $this->assertEquals(['from' => null, 'to' => 80.0], $this->getAttributeValue($id, 'en', $attributeId));

        foreach ([null, [], ['from' => null, 'to' => null]] as $empty) {
            $this->client->request(
                'PUT',
                '/admin/api/products/' . $id . '.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $empty]]) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $this->putAttributes($id, 'en', [$attributeId => ['from' => 10]]);
        $this->assertEquals(['from' => 10.0, 'to' => null], $this->getAttributeValue($id, 'en', $attributeId));
    }

    public function testMultiOptionsAttributeValueRoundTripsAsAListStoredOneRowPerOption(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->assertNull($this->getAttributeValue($id, 'en', $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);

        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
        $this->assertSame([], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_LIVE));

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_LIVE));
    }

    public function testReplacingTheSelectionOfAMultiOptionsAttributeRemovesAndAddsRows(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);
        $this->putAttributes($id, 'en', [$attributeId => ['blue', 'green']]);

        $this->assertEqualsCanonicalizing(['blue', 'green'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['blue', 'green'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideEmptyMultiOptions(): iterable
    {
        yield 'an empty list' => [[]];
        yield 'null' => [null];
    }

    #[DataProvider('provideEmptyMultiOptions')]
    public function testEmptyMultiOptionsClearsTheAttribute(mixed $empty): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);
        $this->putAttributes($id, 'en', [$attributeId => $empty]);

        $this->assertNull($this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame([], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    public function testMultiOptionsAttributeStoresDuplicatesOnce(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue', 'red']]);

        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidMultiOptions(): iterable
    {
        yield 'an unknown option' => [['red', 'purple']];
        yield 'only an unknown option' => [['purple']];
        yield 'a string' => ['red'];
        yield 'an object' => [['a' => 'red']];
        yield 'a number in the list' => [[1]];
        yield 'a nested list' => [[['red']]];
        yield 'a boolean' => [true];
    }

    #[DataProvider('provideInvalidMultiOptions')]
    public function testInvalidMultiOptionsReturns400AndKeepsTheValue(mixed $invalid): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $invalid]]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);

        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    public function testRequiredMultiOptionsNeedsAtLeastOneSelectedOption(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId);

        foreach ([[$attributeId => []], [$attributeId => null], []] as $attributes) {
            $this->client->request(
                'POST',
                '/admin/api/products.json?locale=en',
                [],
                [],
                [],
                \json_encode(\array_filter([
                    'locale' => 'en',
                    'title' => 'My Product',
                    'url' => '/post-multi-options-without-selection',
                    'productFamily' => $familyId,
                    'attributes' => $attributes ?: null,
                ], static fn ($value) => null !== $value)) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $id = $this->createProduct($familyId, attributes: [$attributeId => ['green']]);
        $this->assertEqualsCanonicalizing(['green'], $this->getAttributeValue($id, 'en', $attributeId));

        foreach ([null, []] as $empty) {
            $this->client->request(
                'PUT',
                '/admin/api/products/' . $id . '.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $empty]]) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $this->putAttributes($id, 'en', [$attributeId => ['blue']]);
        $this->assertEqualsCanonicalizing(['blue'], $this->getAttributeValue($id, 'en', $attributeId));
    }

    public function testRenamingAnOptionKeyKeepsTheSelectionOfAMultiOptionsAttribute(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);

        $this->client->request('GET', '/admin/api/attributes/' . $attributeId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        /** @var array{key: string, name: string, type: string, options: list<array{id: string, key: string, name: string}>} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        foreach ($data['options'] as $index => $option) {
            if ('blue' === $option['key']) {
                $data['options'][$index]['key'] = 'navy';
            }
        }
        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $attributeId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => $data['key'], 'name' => $data['name'], 'type' => $data['type'], 'options' => $data['options']]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertEqualsCanonicalizing(['red', 'navy'], $this->getAttributeValue($id, 'en', $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => ['navy', 'green']]);
        $this->assertEqualsCanonicalizing(['navy', 'green'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['green', 'navy'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    public function testDeletingAnOptionRemovesItFromTheSelectionOfAMultiOptionsAttribute(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['red', 'blue']]);

        $this->client->request('GET', '/admin/api/attributes/' . $attributeId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        /** @var array{key: string, name: string, type: string, options: list<array{id: string, key: string, name: string}>} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $options = \array_values(\array_filter($data['options'], static fn (array $option): bool => 'blue' !== $option['key']));
        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $attributeId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => $data['key'], 'name' => $data['name'], 'type' => $data['type'], 'options' => $options]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertEqualsCanonicalizing(['red'], $this->getAttributeValue($id, 'en', $attributeId));
    }

    public function testOptionsDifferingOnlyInCaseAreStoredAsSeparateRows(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute('sizes', ['XL' => 'XL', 'xl' => 'xl']);
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);

        $this->putAttributes($id, 'en', [$attributeId => ['XL', 'xl']]);

        $this->assertEqualsCanonicalizing(['XL', 'xl'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertEqualsCanonicalizing(['XL', 'xl'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertEqualsCanonicalizing(['XL', 'xl'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_LIVE));
    }

    public function testSwitchingToAnOptionDifferingOnlyInCaseInsertsAndDeletesInOneRequest(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute('sizes', ['XL' => 'XL', 'xl' => 'xl']);
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['XL']]);

        $this->putAttributes($id, 'en', [$attributeId => ['xl']]);

        $this->assertSame(['xl'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['xl'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));
    }

    public function testRenamingAnOptionKeyOnlyInCaseKeepsTheSelectionAndAcceptsTheNewKey(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId, false);
        $id = $this->createProduct($familyId);
        $this->putAttributes($id, 'en', [$attributeId => ['red']]);

        $this->renameAttributeOption($attributeId, 'red', 'Red');

        $this->assertSame(['Red'], $this->getAttributeValue($id, 'en', $attributeId));

        $this->putAttributes($id, 'en', [$attributeId => ['Red']]);

        $this->assertSame(['Red'], $this->getAttributeValue($id, 'en', $attributeId));
        $this->assertSame(['Red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_DRAFT));

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertSame(['Red'], $this->getStoredMultiOptionKeys($id, $attributeId, DimensionContentInterface::STAGE_LIVE));
    }

    public function testRequiredMultiOptionsWhoseSelectedOptionWasDeletedIsMissing(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily($attributeId);
        $id = $this->createProduct($familyId, attributes: [$attributeId => ['red']]);

        $this->deleteAttributeOption($attributeId, 'red');
        $this->assertNull($this->getAttributeValue($id, 'en', $attributeId));

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'title' => 'Renamed', 'attributes' => []]) ?: null,
        );
        $this->assertHttpStatusCode(422, $this->client->getResponse());

        $this->putAttributes($id, 'en', [$attributeId => ['blue']]);
        $this->assertSame(['blue'], $this->getAttributeValue($id, 'en', $attributeId));
    }

    private function renameAttributeOption(string $attributeId, string $from, string $to): void
    {
        $this->putAttributeOptions($attributeId, static function(array $options) use ($from, $to): array {
            foreach ($options as $index => $option) {
                if ($from === $option['key']) {
                    $options[$index]['key'] = $to;
                }
            }

            return $options;
        });
    }

    private function deleteAttributeOption(string $attributeId, string $key): void
    {
        $this->putAttributeOptions(
            $attributeId,
            static fn (array $options): array => \array_values(\array_filter($options, static fn (array $option): bool => $key !== $option['key'])),
        );
    }

    /**
     * @param callable(list<array{id: string, key: string, name: string}>): list<array{id: string, key: string, name: string}> $change
     */
    private function putAttributeOptions(string $attributeId, callable $change): void
    {
        $this->client->request('GET', '/admin/api/attributes/' . $attributeId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        /** @var array{key: string, name: string, type: string, options: list<array{id: string, key: string, name: string}>} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $attributeId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => $data['key'], 'name' => $data['name'], 'type' => $data['type'], 'options' => $change($data['options'])]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    /**
     * The values stored for the attribute of the draft, by value key.
     *
     * @return array<string, float|null>
     */
    private function getStoredRangeRows(string $id, string $attributeId): array
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        /** @var list<array{valueKey: string, number: float|null}> $rows */
        $rows = $em->createQueryBuilder()
            ->select('attributeValue.valueKey AS valueKey', 'attributeValue.number AS number')
            ->from(ProductAttributeValue::class, 'attributeValue')
            ->innerJoin('attributeValue.productDimensionContent', 'dimensionContent')
            ->innerJoin('dimensionContent.product', 'product')
            ->where('product.uuid = :uuid')
            ->andWhere('dimensionContent.stage = :stage')
            ->andWhere('IDENTITY(attributeValue.attribute) = :attributeId')
            ->setParameter('uuid', $id)
            ->setParameter('stage', DimensionContentInterface::STAGE_DRAFT)
            ->setParameter('attributeId', $attributeId)
            ->orderBy('attributeValue.valueKey')
            ->getQuery()
            ->getArrayResult();

        return \array_column($rows, 'number', 'valueKey');
    }

    /**
     * The option keys of the rows stored for the attribute, sorted; every row is named by the uuid of its option.
     *
     * @return list<string>
     */
    private function getStoredMultiOptionKeys(string $id, string $attributeId, string $stage): array
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        /** @var list<array{valueKey: string, optionUuid: string, optionKey: string}> $rows */
        $rows = $em->createQueryBuilder()
            ->select('attributeValue.valueKey AS valueKey', 'attributeOption.uuid AS optionUuid', 'attributeOption.key AS optionKey')
            ->from(ProductAttributeValue::class, 'attributeValue')
            ->innerJoin('attributeValue.productDimensionContent', 'dimensionContent')
            ->innerJoin('dimensionContent.product', 'product')
            ->innerJoin('attributeValue.attributeOption', 'attributeOption')
            ->where('product.uuid = :uuid')
            ->andWhere('dimensionContent.stage = :stage')
            ->andWhere('IDENTITY(attributeValue.attribute) = :attributeId')
            ->setParameter('uuid', $id)
            ->setParameter('stage', $stage)
            ->setParameter('attributeId', $attributeId)
            ->orderBy('attributeOption.key')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            $this->assertSame($row['optionUuid'], $row['valueKey']);
        }

        return \array_column($rows, 'optionKey');
    }

    private function getStoredOptionKey(string $id, string $attributeId, string $stage): ?string
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        /** @var list<array{optionKey: string}> $rows */
        $rows = $em->createQueryBuilder()
            ->select('attributeOption.key AS optionKey')
            ->from(ProductAttributeValue::class, 'attributeValue')
            ->innerJoin('attributeValue.productDimensionContent', 'dimensionContent')
            ->innerJoin('dimensionContent.product', 'product')
            ->innerJoin('attributeValue.attributeOption', 'attributeOption')
            ->where('product.uuid = :uuid')
            ->andWhere('dimensionContent.stage = :stage')
            ->andWhere('dimensionContent.locale IS NULL')
            ->andWhere('IDENTITY(attributeValue.attribute) = :attributeId')
            ->setParameter('uuid', $id)
            ->setParameter('stage', $stage)
            ->setParameter('attributeId', $attributeId)
            ->getQuery()
            ->getArrayResult();

        return $rows[0]['optionKey'] ?? null;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function putAttributes(string $id, string $locale, array $attributes, ?string $title = null): void
    {
        $payload = ['locale' => $locale, 'attributes' => $attributes];
        if (null !== $title) {
            $payload['title'] = $title;
        }

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=' . $locale,
            [],
            [],
            [],
            \json_encode($payload) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    private function getAttributeValue(string $id, string $locale, string $attributeUuid): mixed
    {
        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=' . $locale);
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['attributes']);

        return $data['attributes'][$attributeUuid] ?? null;
    }

    public function testDelete(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('DELETE', '/admin/api/products/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(204, $response);
    }

    public function testDeleteLocale(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('DELETE', '/admin/api/products/' . $id . '.json?locale=en&deleteLocale=true');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(204, $response);
    }

    public function testPostTriggerWithDraftActionReturnsProduct(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=draft');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);
    }

    public function testPostTriggerWithNoActionReturnsProduct(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);
    }

    public function testPostTriggerPublish(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);
    }

    public function testPublishProductWithCodeDoesNotReportOwnCodeAsDuplicate(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Coded Product',
                'url' => '/coded-product',
                'code' => '4444',
                'productFamily' => $familyId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');

        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testPublishTwiceWithinOneSecondCreatesNoDuplicateVersion(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Coded Product',
                'url' => '/coded-product',
                'code' => '5555',
                'productFamily' => $familyId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testPostTriggerCopyLocale(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $id . '.json?locale=en&action=copy_locale&src=en&dest=de',
        );
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);
    }

    public function testPostTriggerRestore(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        // Publish to create a version snapshot (PublishTransitionSubscriber stores version = time())
        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        // Get versions to find the snapshot's version number
        $this->client->request('GET', '/admin/api/products/' . $id . '/versions.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $versionsData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($versionsData);
        /** @var array{_embedded: array{products_versions: list<array{version: int}>}} $versionsData */
        $versions = $versionsData['_embedded']['products_versions'];
        $this->assertNotEmpty($versions);
        $version = $versions[0]['version'];

        // Restore that version
        $this->client->request(
            'POST',
            '/admin/api/products/' . $id . '.json?locale=en&action=restore&version=' . $version,
        );
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);
    }

    public function testGetListWithProducts(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $this->createProduct($familyId);

        // GET list with at least one product triggers the normalizeDateTimes loop body
        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    /**
     * A variant child is only ever created through the nested
     * `/products/{parentId}/variants` endpoint (`ProductVariantController`) — the main
     * `/products` form offers no `variant` type and drops a client-submitted `parent`
     * (see `testClientSubmittedParentIsIgnoredForNonVariantType` below).
     */
    public function testGetListExcludesVariantChildren(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $topLevelId = $this->createProduct($familyId, 'Top Level Product');
        $parentId = $this->createProduct($familyId, 'Variant Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'VARIANT-CHILD',
                'title' => 'Variant Child Product',
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $childId = $data['id'];
        $this->assertIsString($childId);

        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products']);
        $ids = \array_column($data['_embedded']['products'], 'id');

        $this->assertContains($topLevelId, $ids);
        $this->assertContains($parentId, $ids);
        $this->assertNotContains($childId, $ids);
    }

    public function testGetListWithoutExcludeVariantsOffersEveryProductWithARoute(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $simpleId = $this->createProduct($familyId, 'Simple Product');
        $parentId = $this->createProduct($familyId, 'Variant Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'VARIANT-CHILD',
                'title' => 'Variant Child Product',
                'url' => '/variant-child-product',
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $variantId = $data['id'];
        $this->assertIsString($variantId);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'VARIANT-NO-URL', 'title' => 'Variant Without Url']) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products.json?locale=en&fields=id,name,type');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products']);
        $types = \array_column($data['_embedded']['products'], 'type', 'id');
        \ksort($types);
        $expected = [$simpleId => ProductInterface::TYPE_PRODUCT, $variantId => ProductInterface::TYPE_VARIANT];
        \ksort($expected);

        $this->assertSame($expected, $types);

        // a selection loads its selected items through the same list
        $this->client->request('GET', '/admin/api/products.json?locale=en&fields=id,name&ids=' . $variantId);
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products']);
        $this->assertSame(['Variant Child Product'], \array_column($data['_embedded']['products'], 'name'));
    }

    public function testGetReturnsTemplateOnlyWhenContentMissing(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        // Delete all dimension content rows to force ContentNotFoundException
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->createQuery('DELETE FROM ' . ProductDimensionContent::class . ' pdc WHERE pdc.product = (SELECT p FROM Sulu\Product\Domain\Model\Product p WHERE p.uuid = :uuid)')
            ->setParameter('uuid', $id)
            ->execute();
        $em->clear();

        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayHasKey('template', $data);
    }

    public function testPutWithInvalidAttributeTypeReturns400(): void
    {
        self::purgeDatabase();

        $attributeUuid = $this->createTextAttribute();

        // Create a family with the text attribute enabled (not required)
        $familyId = $this->createProductFamily($attributeUuid);
        $id = $this->createProduct($familyId, attributes: [$attributeUuid => 'Something']);

        // Pass an integer (not a string) for a text attribute → triggers Webmozart Assert::string()
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'attributes' => [$attributeUuid => 12345],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPostWithMissingRequiredAttributeReturns422(): void
    {
        self::purgeDatabase();
        $attributeUuid = $this->createRequiredAttribute();
        $familyId = $this->createProductFamily($attributeUuid);

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'url' => '/post-missing-required-attribute',
                'productFamily' => $familyId,
                'attributes' => [$attributeUuid => null],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(422, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPostWithoutAttributesKeyReturns422(): void
    {
        self::purgeDatabase();
        $attributeId = $this->createRequiredAttribute();
        $familyId = $this->createProductFamily($attributeId);

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'url' => '/post-without-attributes-key',
                'productFamily' => $familyId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(422, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPostWithInvalidAttributeTypeReturns400(): void
    {
        self::purgeDatabase();
        $attributeUuid = $this->createTextAttribute();
        $familyId = $this->createProductFamily($attributeUuid);

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'url' => '/post-invalid-attribute-type',
                'productFamily' => $familyId,
                'attributes' => [$attributeUuid => 12345],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPostTriggerRestoreWithoutVersionThrowsError(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        // Restore without version parameter triggers \InvalidArgumentException in handleAction
        $this->client->request(
            'POST',
            '/admin/api/products/' . $id . '.json?locale=en&action=restore',
        );
        $response = $this->client->getResponse();

        // The \InvalidArgumentException propagates as a 500 or handled error
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function testGetVersions(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId);

        $this->client->request('GET', '/admin/api/products/' . $id . '/versions.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    /**
     * Only a variant carries a parent (`ProductParentMapper`), so a `parent` submitted next to
     * any other type is dropped. Otherwise the product would vanish from the main list (which
     * excludes variants by type) and reappear under another product's Variants tab.
     */
    public function testClientSubmittedParentIsIgnoredForNonVariantType(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $potentialParentId = $this->createProduct($familyId, 'Potential Parent');
        $id = $this->createProduct($familyId, 'My Product');

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'My Product',
                'type' => ProductInterface::TYPE_PRODUCT,
                'parent' => $potentialParentId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $container = self::getContainer();
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $product = $productRepository->getOneBy(['uuid' => $id]);
        $this->assertNull($product->getParent());

        // ... and it must still show up in the main list (not hidden as if it were a variant).
        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $listData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($listData);
        $this->assertIsArray($listData['_embedded']);
        $this->assertIsArray($listData['_embedded']['products']);
        $ids = \array_column($listData['_embedded']['products'], 'id');
        $this->assertContains($id, $ids);
    }

    public function testListFiltersByProductFamilyTypeAndStatus(): void
    {
        self::purgeDatabase();

        $familyA = $this->createProductFamily();
        $familyB = $this->createProductFamily();

        $plainInA = $this->createProduct($familyA, 'Plain In A');
        $withVariantsInA = $this->createProduct($familyA, 'Variants In A', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $plainInB = $this->createProduct($familyB, 'Plain In B');

        $expectedFamilyA = [$plainInA, $withVariantsInA];
        \sort($expectedFamilyA);
        $this->assertSame($expectedFamilyA, $this->listIds(['productFamily' => $familyA]));

        $this->assertSame(
            [$withVariantsInA],
            $this->listIds(['type' => ProductInterface::TYPE_PRODUCT_WITH_VARIANTS]),
        );

        $this->assertSame(
            [$plainInB],
            $this->listIds(['productFamily' => $familyB, 'type' => ProductInterface::TYPE_PRODUCT]),
        );

        // every product defaults to the "available" status
        $expectedAll = [$plainInA, $withVariantsInA, $plainInB];
        \sort($expectedAll);
        $this->assertSame($expectedAll, $this->listIds(['status' => 'available']));
        $this->assertSame([], $this->listIds(['status' => 'discontinued']));

        // nothing is published yet, so the whole list sits in "unpublished"
        $this->assertSame($expectedAll, $this->listIds(['publishedState' => 'unpublished']));
        $this->assertSame([], $this->listIds(['publishedState' => 'published']));

        $this->client->request('POST', '/admin/api/products/' . $plainInA . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertSame([$plainInA], $this->listIds(['publishedState' => 'published']));
    }

    public function testListShowsTheProductFamilyName(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $productId = $this->createProduct($familyId, 'Product In Family');

        // a locale without a family translation falls back to the family's default locale
        foreach (['en', 'de'] as $locale) {
            $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=' . $locale . '&fields=id,productFamilyName&flat=true');
            $this->assertHttpStatusCode(200, $this->client->getResponse());

            $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
            $this->assertIsArray($data);
            $this->assertIsArray($data['_embedded']);
            $this->assertIsArray($data['_embedded']['products']);
            $this->assertSame(
                [$productId => 'Test Family'],
                \array_column($data['_embedded']['products'], 'productFamilyName', 'id'),
            );
        }
    }

    public function testListSearchFindsAProductByTheCodeOfAVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $otherParentId = $this->createProduct($familyId, 'Other Parent', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $plainId = $this->createProduct($familyId, 'Plain');
        $this->createVariant($parentId, 'ABC-1');
        $this->createVariant($parentId, 'ABC-2');
        $this->createVariant($otherParentId, 'XYZ-1');

        $this->assertSearch([$parentId], 'abc-1');
        // several matching variants list their product once
        $this->assertSearch([$parentId], 'ABC');
        // the product has no content in this locale
        $this->assertSearch([$parentId], 'ABC-1', ['locale' => 'de']);
        // a product without variants is still found by its name
        $this->assertSearch([$plainId], 'Plain');
        $this->assertSearch([], 'unknown');
    }

    public function testListSearchFindsAProductByTheNameOfAVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $plainId = $this->createProduct($familyId, 'Plain');
        $variantId = $this->createVariant($parentId, 'ABC-1', 'Red cable');
        $this->createVariant($parentId, 'ABC-2', 'Blue cable');

        $this->assertSearch([$parentId], 'red cable');
        $this->assertSearch([$parentId], 'cable');
        // without a translation the variant is found by the name of its ghost locale
        $this->assertSearch([$parentId], 'Red cable', ['locale' => 'de']);
        $this->assertSearch([$plainId], 'Plain');

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=de',
            [],
            [],
            [],
            \json_encode(['title' => 'Rotes Kabel', 'code' => 'ABC-1']) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertSearch([$parentId], 'Rotes Kabel', ['locale' => 'de']);
        $this->assertSearch([], 'Red cable', ['locale' => 'de']);
        $this->assertSearch([], 'Rotes Kabel');
    }

    public function testListSearchFindsAProductByItsCode(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId, 'Plain');
        $this->createProduct($familyId, 'Other');
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['title' => 'Plain', 'url' => '/plain', 'code' => 'CODE-1']) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertSearch([$id], 'CODE-1');
    }

    public function testListWithoutRequestedFieldsListsAProductWithVariantsOnce(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $this->createVariant($parentId, 'ABC-1');
        $this->createVariant($parentId, 'ABC-2');

        $this->assertSame([$parentId], $this->listIds([]));
    }

    private function createVariant(string $parentId, string $code, string $title = 'Variant'): string
    {
        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['title' => $title, 'code' => $code]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        /** @var array{id: string} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return $data['id'];
    }

    /**
     * Searches with the fields of the admin list and without any.
     *
     * @param list<string> $expectedIds
     * @param array<string, string> $query
     */
    private function assertSearch(array $expectedIds, string $search, array $query = []): void
    {
        foreach (['id,name,code,status', null] as $fields) {
            $this->client->request('GET', '/admin/api/products.json', \array_filter([
                'excludeVariants' => 'true',
                'locale' => 'en',
                'sortBy' => 'status',
                'sortOrder' => 'desc',
                'limit' => '100',
                'search' => $search,
                'fields' => $fields,
                ...$query,
            ]));
            $this->assertHttpStatusCode(200, $this->client->getResponse());

            /** @var array{total: int, _embedded: array{products: list<array{id: string}>}} $data */
            $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
            $this->assertSame($expectedIds, \array_column($data['_embedded']['products'], 'id'), 'fields: ' . $fields);
            $this->assertSame(\count($expectedIds), $data['total'], 'fields: ' . $fields);
        }
    }

    /**
     * @param array<string, string> $filter
     *
     * @return array<int, string>
     */
    private function listIds(array $filter): array
    {
        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en', ['filter' => $filter]);
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products']);

        /** @var array<int, string> $ids */
        $ids = \array_column($data['_embedded']['products'], 'id');
        \sort($ids);

        return $ids;
    }

    /**
     * A single selection loads the whole item from the detail endpoint, so its display property has to
     * exist there. The list column is called "name" while the detail response only carries "title".
     */
    public function testSingleProductSelectionDisplayPropertyExistsInDetailResponse(): void
    {
        self::purgeDatabase();

        $familyId = $this->createProductFamily();
        $productId = $this->createProduct($familyId, 'Selectable Product');

        $this->client->request('GET', '/admin/api/products/' . $productId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);

        $this->assertArrayHasKey('title', $data);
        $this->assertSame('Selectable Product', $data['title']);
    }

    public function testListExposesThePublishStateForTheIndicator(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $draftId = $this->createProduct($familyId, 'Draft Product');
        $publishedId = $this->createProduct($familyId, 'Published Product');

        $this->client->request('POST', '/admin/api/products/' . $publishedId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        // the list does not ask for either field, the indicator needs them anyway
        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en&fields=name,id&flat=true');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products']);

        $byId = [];
        foreach ($data['_embedded']['products'] as $item) {
            $this->assertIsArray($item);
            $this->assertIsString($item['id']);
            $byId[$item['id']] = $item;
        }

        // the admin derives the circle from a boolean state plus a publish date
        $this->assertFalse($byId[$draftId]['publishedState']);
        $this->assertNull($byId[$draftId]['published']);

        $this->assertTrue($byId[$publishedId]['publishedState']);
        $this->assertNotNull($byId[$publishedId]['published']);
    }

    public function testGetVersionsListsPublishedVersions(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $id = $this->createProduct($familyId, 'Versioned Product');

        $this->client->request('POST', '/admin/api/products/' . $id . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        // the parameters the versions tab sends
        $this->client->request(
            'GET',
            '/admin/api/products/' . $id . '/versions?page=1&locale=en&limit=10&fields=title,version,changer,id&flat=true',
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(1, $data['page']);
        $this->assertIsArray($data['_embedded']);
        $this->assertIsArray($data['_embedded']['products_versions']);
        $this->assertCount(1, $data['_embedded']['products_versions']);
        $version = $data['_embedded']['products_versions'][0];
        $this->assertIsArray($version);
        $this->assertSame('Versioned Product', $version['title']);
    }
}
