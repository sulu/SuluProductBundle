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

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Sulu\Bundle\ContactBundle\Entity\Contact;
use Sulu\Bundle\SecurityBundle\Entity\Permission;
use Sulu\Bundle\SecurityBundle\Entity\Role;
use Sulu\Bundle\SecurityBundle\Entity\User;
use Sulu\Bundle\SecurityBundle\Entity\UserRole;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Bundle\TrashBundle\Application\TrashManager\TrashManagerInterface;
use Sulu\Bundle\TrashBundle\Domain\Repository\TrashItemRepositoryInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\AttributeRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeFieldFactory;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\UserInterface\Controller\Admin\ProductVariantController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

#[CoversClass(ProductVariantController::class)]
class ProductVariantControllerTest extends SuluTestCase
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

    /**
     * Membership in $attributes is the family assignment; there is no separate "enabled" flag.
     *
     * @param array<string, array{required?: bool, mode?: string}> $attributes
     */
    private function createProductFamily(array $attributes = []): string
    {
        $normalized = [];
        foreach ($attributes as $attributeUuid => $entry) {
            $normalized[] = [
                'id' => $attributeUuid,
                'required' => $entry['required'] ?? false,
                'mode' => $entry['mode'] ?? 'shared',
            ];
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
                'attributes' => $normalized ?: null,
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
     * @param array<string, mixed> $attributes values for the family's required shared attributes, which create enforces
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

    private function createVariant(string $parentId, string $title = 'Variant', ?int $position = null): string
    {
        /** @var int $counter */
        static $counter = 0;
        ++$counter;

        $payload = [
            'locale' => 'en',
            'code' => 'VARIANT-' . $counter,
            'title' => $title,
            'url' => '/test-variant-' . $counter,
        ];

        if (null !== $position) {
            $payload['position'] = $position;
        }

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode($payload) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        return $id;
    }

    private function createAttribute(string $key, string $name, string $type = AttributeInterface::TYPE_TEXT_SINGLE_LINE, bool $localized = false): string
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
        $attribute->setType($type);
        $attribute->setLocalized($localized);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', $name));
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    private function createMultiOptionsAttribute(): string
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
        $attribute->setKey('colours');
        $attribute->setType(AttributeInterface::TYPE_OPTION_MULTI);
        $attribute->addTranslation(new AttributeTranslation($attribute, 'en', 'Colours'));
        foreach (['red' => 'Red', 'blue' => 'Blue', 'green' => 'Green'] as $key => $name) {
            $option = new AttributeOption($attribute, $key);
            $option->addTranslation(new AttributeOptionTranslation($option, 'en', $name));
            $attribute->addOption($option);
        }
        $attributeRepository->add($attribute);

        $em->flush();

        return $attribute->getUuid();
    }

    /**
     * @return string[]
     */
    private function getPersistedAttributeUuids(string $productId): array
    {
        $container = self::getContainer();
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        /** @var ContentManagerInterface $contentManager */
        $contentManager = $container->get(ContentManagerInterface::class);

        $dimensionAttributes = [
            'locale' => 'en',
            'stage' => DimensionContentInterface::STAGE_DRAFT,
        ];

        $product = $productRepository->getOneBy(
            ['uuid' => $productId],
            [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                    'dimensionAttributes' => $dimensionAttributes,
                ],
            ],
        );

        $dimensionContent = $contentManager->resolve($product, $dimensionAttributes);

        $uuids = [];
        foreach ($dimensionContent->getAttributes() as $attributeValue) {
            $uuids[] = $attributeValue->getAttribute()->getUuid();
        }

        return $uuids;
    }

    public function testPostCreatesVariantUnderParentAndIsExcludedFromMainList(): void
    {
        self::purgeDatabase();

        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([$axisUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'L'],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $childId = $data['id'];
        $this->assertIsString($childId);

        // The variant is a real child Product with `parent` set.
        $container = self::getContainer();
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $variant = $productRepository->getOneBy(['uuid' => $childId]);
        $this->assertInstanceOf(Product::class, $variant);
        $this->assertNotNull($variant->getParent());
        $this->assertSame($parentId, $variant->getParent()->getUuid());

        // ... and must never show up in the main product list.
        $this->client->request('GET', '/admin/api/products.json?excludeVariants=true&locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $listData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($listData);
        $this->assertIsArray($listData['_embedded']);
        $this->assertIsArray($listData['_embedded']['products']);
        $ids = \array_column($listData['_embedded']['products'], 'id');
        $this->assertContains($parentId, $ids);
        $this->assertNotContains($childId, $ids);
    }

    public function testPostRejectsVariantUnderNonVariantParent(): void
    {
        self::purgeDatabase();

        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Plain Product', ProductInterface::TYPE_PRODUCT);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'PLAIN-1',
                'title' => 'Should Fail',
            ]) ?: null,
        );

        $this->assertHttpStatusCode(409, $this->client->getResponse());
    }

    public function testGetOnParentProductReturnsPersistedType(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $variantParentId = $this->createProduct($familyId, 'Variant Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $simpleId = $this->createProduct($familyId, 'Simple Product', ProductInterface::TYPE_PRODUCT);

        $this->client->request('GET', '/admin/api/products/' . $variantParentId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variantData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variantData);
        $this->assertArrayHasKey('type', $variantData);
        $this->assertSame(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS, $variantData['type']);

        $this->client->request('GET', '/admin/api/products/' . $simpleId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $simpleData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($simpleData);
        $this->assertArrayHasKey('type', $simpleData);
        $this->assertSame(ProductInterface::TYPE_PRODUCT, $simpleData['type']);
    }

    public function testGetNotFound(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/non-existent-uuid.json?locale=en');
        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testGetWithMismatchedParentReturns404(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentA = $this->createProduct($familyId, 'Parent A');
        $parentB = $this->createProduct($familyId, 'Parent B', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantOfB = $this->createVariant($parentB, 'Variant of B');

        $this->client->request('GET', '/admin/api/products/' . $parentA . '/variants/' . $variantOfB . '.json?locale=en');
        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testPutWithMismatchedParentReturns404AndDoesNotReparent(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentA = $this->createProduct($familyId, 'Parent A');
        $parentB = $this->createProduct($familyId, 'Parent B', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantOfB = $this->createVariant($parentB, 'Variant of B');

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentA . '/variants/' . $variantOfB . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'VARIANT-HIJACK',
                'title' => 'Hijacked Variant',
            ]) ?: null,
        );
        $this->assertHttpStatusCode(404, $this->client->getResponse());

        // Data-integrity guard: the variant must still be parented to parentB (no silent re-parenting).
        $container = self::getContainer();
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $variant = $productRepository->getOneBy(['uuid' => $variantOfB]);
        $this->assertInstanceOf(Product::class, $variant);
        $this->assertNotNull($variant->getParent());
        $this->assertSame($parentB, $variant->getParent()->getUuid());
    }

    public function testDeleteWithMismatchedParentReturns404AndDoesNotDelete(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentA = $this->createProduct($familyId, 'Parent A');
        $parentB = $this->createProduct($familyId, 'Parent B', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantOfB = $this->createVariant($parentB, 'Variant of B');

        $this->client->request('DELETE', '/admin/api/products/' . $parentA . '/variants/' . $variantOfB . '.json?locale=en');
        $this->assertHttpStatusCode(404, $this->client->getResponse());

        // The variant must still exist, still parented to parentB.
        $this->client->request('GET', '/admin/api/products/' . $parentB . '/variants/' . $variantOfB . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testOverridableAttributeIsOptionalOnTheVariantAndKeptWhenSubmitted(): void
    {
        self::purgeDatabase();

        $overridableUuid = $this->createAttribute('color', 'Color');
        $familyId = $this->createProductFamily([$overridableUuid => ['required' => true, 'mode' => 'overridable']]);
        // Required on the product: the default every variant inherits.
        $parentId = $this->createProduct(
            $familyId,
            'Parent Product',
            ProductInterface::TYPE_PRODUCT_WITH_VARIANTS,
            [$overridableUuid => 'Red'],
        );

        // Not required on the variant: leaving it out stores nothing, so the variant inherits.
        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'CX3-INH', 'title' => 'Inheriting']) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $inheriting = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($inheriting);
        $this->assertIsString($inheriting['id']);
        $this->assertSame([], $this->getPersistedAttributeUuids($inheriting['id']));

        // A submitted override is kept on the variant.
        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-OVR',
                'title' => 'Overriding',
                'attributes' => [$overridableUuid => 'Blue'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $overriding = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($overriding);
        $this->assertIsString($overriding['id']);
        $this->assertSame([$overridableUuid], $this->getPersistedAttributeUuids($overriding['id']));
        $this->assertIsArray($overriding['attributes']);
        $this->assertSame('Blue', $overriding['attributes'][$overridableUuid]);
    }

    public function testOverridableAttributeShowsParentValueAndFollowsTheOverrideFlag(): void
    {
        self::purgeDatabase();

        $uuid = $this->createAttribute('weight', 'Weight');
        $flag = AttributeFieldFactory::overrideKey($uuid);
        $familyId = $this->createProductFamily([$uuid => ['required' => false, 'mode' => 'overridable']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS, [$uuid => 'Red']);

        // A flag that is off stores nothing, the read shows the parent's value and the flag off.
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en', 'code' => 'FLAG-1', 'title' => 'Flagged',
            'attributes' => [$uuid => 'Red', $flag => false],
        ]) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsString($variant['id']);
        $this->assertIsArray($variant['attributes']);
        $this->assertSame([], $this->getPersistedAttributeUuids($variant['id']));
        $this->assertSame('Red', $variant['attributes'][$uuid]);
        $this->assertFalse($variant['attributes'][$flag]);

        // A flag that is on stores the value and reads back on.
        $this->client->request('PUT', '/admin/api/products/' . $parentId . '/variants/' . $variant['id'] . '.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en', 'code' => 'FLAG-1', 'title' => 'Flagged',
            'attributes' => [$uuid => 'Blue', $flag => true],
        ]) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsString($variant['id']);
        $this->assertIsArray($variant['attributes']);
        $this->assertSame([$uuid], $this->getPersistedAttributeUuids($variant['id']));
        $this->assertSame('Blue', $variant['attributes'][$uuid]);
        $this->assertTrue($variant['attributes'][$flag]);

        // Turning it off again deletes the override even though the old value is still submitted.
        $this->client->request('PUT', '/admin/api/products/' . $parentId . '/variants/' . $variant['id'] . '.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en', 'code' => 'FLAG-1', 'title' => 'Flagged',
            'attributes' => [$uuid => 'Blue', $flag => false],
        ]) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsString($variant['id']);
        $this->assertIsArray($variant['attributes']);
        $this->assertSame([], $this->getPersistedAttributeUuids($variant['id']));
        $this->assertSame('Red', $variant['attributes'][$uuid]);
        $this->assertFalse($variant['attributes'][$flag]);
    }

    public function testOverridableLocalizedAttributeShowsTheParentsLocalizedValue(): void
    {
        self::purgeDatabase();

        $uuid = $this->createAttribute('description', 'Description', AttributeInterface::TYPE_TEXT_SINGLE_LINE, true);
        $familyId = $this->createProductFamily([$uuid => ['required' => false, 'mode' => 'overridable']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS, [$uuid => 'Rot']);

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en', 'code' => 'LOC-1', 'title' => 'Localized',
        ]) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsString($variant['id']);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variant['id'] . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsArray($variant['attributes']);
        $this->assertSame('Rot', $variant['attributes'][$uuid]);
        $this->assertFalse($variant['attributes'][AttributeFieldFactory::overrideKey($uuid)]);
    }

    public function testOverridableAttributesWithoutAReadableParentValueAreNotInherited(): void
    {
        self::purgeDatabase();

        $textUuid = $this->createAttribute('material', 'Material');
        $emptyUuid = $this->createAttribute('flag', 'Flag', AttributeInterface::TYPE_BOOLEAN);
        $legacyUuid = $this->createAttribute('legacy', 'Legacy');
        $familyId = $this->createProductFamily([
            $textUuid => ['mode' => 'overridable'],
            $emptyUuid => ['mode' => 'overridable'],
            $legacyUuid => ['mode' => 'overridable'],
        ]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS, [
            $textUuid => 'Brass',
            $emptyUuid => true,
            $legacyUuid => 'Old',
        ]);

        // A stored value that no longer reads back: an empty number, and a type that is not registered anymore.
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->getConnection()->executeStatement('UPDATE pr_product_attribute_values SET number = NULL WHERE attributeUuid = ?', [$emptyUuid]);
        $em->getConnection()->executeStatement('UPDATE pr_attributes SET type = ? WHERE uuid = ?', ['removed_type', $legacyUuid]);
        $em->clear();

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en', 'code' => 'GAP-1', 'title' => 'Gaps',
        ]) ?: null);
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsString($variant['id']);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variant['id'] . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variant);
        $this->assertIsArray($variant['attributes']);
        $this->assertSame('Brass', $variant['attributes'][$textUuid]);
        $this->assertNull($variant['attributes'][$emptyUuid]);
        $this->assertNull($variant['attributes'][$legacyUuid]);
    }

    public function testInheritedAttributesAreStrippedOnWriteAndNeverReturnedOnVariantRead(): void
    {
        self::purgeDatabase();

        $sharedUuid = $this->createAttribute('color', 'Color');
        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([
            $sharedUuid => ['mode' => 'shared'],
            $axisUuid => ['mode' => 'variant_specific'],
        ]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        // The parent carries the shared (non-variant) attribute value.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Parent Product',
                'attributes' => [$sharedUuid => 'Red'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        // The variant is created with only its own axis value; a shared value submitted
        // alongside it (e.g. via the raw API) must never be persisted on the variant.
        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'L', $sharedUuid => 'Green'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        // The inherited attribute submitted on create must not be persisted on the variant.
        $this->assertSame([$axisUuid], $this->getPersistedAttributeUuids($childId));

        // The shared attribute is never merged in from the parent for display.
        $this->assertIsArray($created['attributes']);
        $this->assertSame('L', $created['attributes'][$axisUuid]);
        $this->assertNull($created['attributes'][$sharedUuid]);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $fetched = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($fetched);
        $this->assertIsArray($fetched['attributes']);
        $this->assertSame('L', $fetched['attributes'][$axisUuid]);
        $this->assertNull($fetched['attributes'][$sharedUuid]);

        // PUT attempting to submit the shared attribute must also be stripped.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'XL', $sharedUuid => 'Blue'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $updated = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($updated);

        $this->assertSame([$axisUuid], $this->getPersistedAttributeUuids($childId));

        $this->assertIsArray($updated['attributes']);
        $this->assertSame('XL', $updated['attributes'][$axisUuid]);
        $this->assertNull($updated['attributes'][$sharedUuid]);

        // The parent's own value is untouched by anything submitted on the variant.
        $this->client->request('GET', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $parentFetched = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($parentFetched);
        $this->assertIsArray($parentFetched['attributes']);
        $this->assertSame('Red', $parentFetched['attributes'][$sharedUuid]);
    }

    public function testCgetListsVariantsOfParent(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $otherParentId = $this->createProduct($familyId, 'Other Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'CX3-RD-L', 'title' => 'Variant L']) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];

        $this->client->request(
            'POST',
            '/admin/api/products/' . $otherParentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'CX3-BL-L', 'title' => 'Other Variant']) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($list);
        $this->assertIsArray($list['_embedded']);
        $this->assertIsArray($list['_embedded']['product_variants']);
        $ids = \array_column($list['_embedded']['product_variants'], 'id');
        $this->assertContains($childId, $ids);
        $this->assertCount(1, $ids);

        // The rewritten cget goes through the Doctrine ListBuilder / PaginatedRepresentation,
        // so the payload carries pagination metadata (not just a bare `_embedded` collection).
        $this->assertSame(1, $list['total']);
        $this->assertSame(1, $list['page']);
        $this->assertIsInt($list['limit']);
        $this->assertArrayHasKey('pages', $list);

        $row = $list['_embedded']['product_variants'][0];
        $this->assertIsArray($row);
        $this->assertSame('CX3-RD-L', $row['code']);
        $this->assertArrayHasKey('status', $row);
        $this->assertSame('Variant L', $row['name']);
    }

    public function testCgetOrdersVariantsByPositionByDefault(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $third = $this->createVariant($parentId, 'Third', 3);
        $first = $this->createVariant($parentId, 'First', 1);
        $second = $this->createVariant($parentId, 'Second', 2);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertSame([$first, $second, $third], $this->getListedVariantIds());
    }

    public function testCgetLetsAnExplicitSortReplaceThePositionDefault(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->createVariant($parentId, 'Third', 3);
        $this->createVariant($parentId, 'First', 1);
        $this->createVariant($parentId, 'Second', 2);

        $this->client->request(
            'GET',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en&sortBy=name&sortOrder=desc',
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($list);
        $this->assertIsArray($list['_embedded']);
        $this->assertIsArray($list['_embedded']['product_variants']);
        $names = \array_column($list['_embedded']['product_variants'], 'name');

        $this->assertSame(['Third', 'Second', 'First'], $names);
    }

    public function testCgetExposesThePositionColumn(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->createVariant($parentId, 'Only', 7);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($list);
        $this->assertIsArray($list['_embedded']);
        $this->assertIsArray($list['_embedded']['product_variants']);
        $row = $list['_embedded']['product_variants'][0];
        $this->assertIsArray($row);

        $this->assertSame(7, $row['position']);
    }

    public function testCgetExposesPublishAndGhostIndicators(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $publishedId = $this->createVariant($parentId, 'Published', 1);
        $draftId = $this->createVariant($parentId, 'Draft', 2);

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $publishedId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=en&fields=name');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $rows = $this->getListedVariantRows();

        $this->assertTrue($rows[$publishedId]['publishedState']);
        $this->assertNotNull($rows[$publishedId]['published']);
        $this->assertNull($rows[$publishedId]['ghostLocale']);
        $this->assertFalse($rows[$draftId]['publishedState']);
        $this->assertNull($rows[$draftId]['published']);

        // untranslated variants fall back to their ghost locale
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=de&fields=name');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $rows = $this->getListedVariantRows();

        $this->assertSame('en', $rows[$publishedId]['ghostLocale']);
        $this->assertFalse($rows[$publishedId]['publishedState']);
        $this->assertSame('Published', $rows[$publishedId]['name']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getListedVariantRows(): array
    {
        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($list);
        $this->assertIsArray($list['_embedded']);
        $this->assertIsArray($list['_embedded']['product_variants']);

        /** @var array<string, array<string, mixed>> $rows */
        $rows = \array_column($list['_embedded']['product_variants'], null, 'id');

        return $rows;
    }

    /**
     * @return string[]
     */
    private function getListedVariantIds(): array
    {
        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($list);
        $this->assertIsArray($list['_embedded']);
        $this->assertIsArray($list['_embedded']['product_variants']);

        /** @var string[] $ids */
        $ids = \array_column($list['_embedded']['product_variants'], 'id');

        return $ids;
    }

    public function testDelete(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'CX3-RD-L', 'title' => 'Variant L']) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en');
        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testRestoringADeletedVariantKeepsItsParent(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        // Restoring is normally a separate HTTP request with a fresh EntityManager; reboot the
        // kernel to avoid a stale identity map from the DELETE flush breaking the restore's flush
        // (same trick as sulu/sulu's own TagTrashItemHandlerTest).
        self::ensureKernelShutdown();
        self::bootKernel();

        $container = self::getContainer();
        /** @var TrashItemRepositoryInterface $trashItemRepository */
        $trashItemRepository = $container->get(TrashItemRepositoryInterface::class);
        $trashItem = $trashItemRepository->getOneBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $variantId,
        ]);

        /** @var TrashManagerInterface $trashManager */
        $trashManager = $container->get(TrashManagerInterface::class);
        $trashManager->restore($trashItem);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $entityManager->flush();

        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $restored = $productRepository->getOneBy(['uuid' => $variantId]);
        $this->assertInstanceOf(Product::class, $restored);
        $this->assertNotNull($restored->getParent());
        $this->assertSame($parentId, $restored->getParent()->getUuid());
    }

    /**
     * `type` is identity-owned (not on the dimension content) — trash restore must round-trip it
     * or a restored variant-parent silently loses its Variants tab.
     */
    public function testRestoringADeletedVariantParentKeepsItsType(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Variant Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        // Same identity-map reason as testRestoringADeletedVariantKeepsItsParent. Recreate the
        // client instead of calling bootKernel() directly — createAuthenticatedClient() boots
        // its own kernel and a second explicit boot is rejected by WebTestCase::createClient().
        self::ensureKernelShutdown();
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );

        $container = self::getContainer();
        /** @var TrashItemRepositoryInterface $trashItemRepository */
        $trashItemRepository = $container->get(TrashItemRepositoryInterface::class);
        $trashItem = $trashItemRepository->getOneBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $parentId,
        ]);

        /** @var TrashManagerInterface $trashManager */
        $trashManager = $container->get(TrashManagerInterface::class);
        $trashManager->restore($trashItem);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $entityManager->flush();

        // Assert through the admin API — never through $product->getType() directly.
        $this->client->request('GET', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('type', $data);
        $this->assertSame(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS, $data['type']);
    }

    public function testRestoringADeletedParentBringsBackItsVariants(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $firstVariantId = $this->createVariant($parentId, 'Variant L', 0);
        $secondVariantId = $this->createVariant($parentId, 'Variant XL', 1);

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $firstVariantId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $variantData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($variantData);
        $this->assertIsString($variantData['url'] ?? null);
        $variantUrl = $variantData['url'];

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        // Same identity-map reason as testRestoringADeletedVariantParentKeepsItsType.
        self::ensureKernelShutdown();
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $firstVariantId . '.json?locale=en');
        $this->assertHttpStatusCode(404, $this->client->getResponse());

        // The variants ride on the parent's trash item instead of getting their own.
        /** @var TrashItemRepositoryInterface $trashItemRepository */
        $trashItemRepository = self::getContainer()->get(TrashItemRepositoryInterface::class);
        $this->assertNull($trashItemRepository->findOneBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $firstVariantId,
        ]));
        $parentTrashItem = $trashItemRepository->getOneBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $parentId,
        ]);

        $this->client->request('POST', '/admin/api/trash-items/' . $parentTrashItem->getId() . '?action=restore');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertSame(
            ['id' => $parentId, 'locale' => 'en'],
            \json_decode((string) $this->client->getResponse()->getContent(), true),
        );

        foreach ([$firstVariantId => ['Variant L', 0], $secondVariantId => ['Variant XL', 1]] as $variantId => [$title, $position]) {
            $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
            $this->assertHttpStatusCode(200, $this->client->getResponse());
            $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
            $this->assertIsArray($data);
            $this->assertSame($title, $data['title'] ?? null);
            $this->assertSame($position, $data['position'] ?? null);
        }

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertSame($firstVariantId, $connection->fetchOne(
            'SELECT resource_id FROM ro_routes WHERE resource_key = ? AND slug = ?',
            [ProductInterface::RESOURCE_KEY, $variantUrl],
        ));
    }

    public function testDeletingParentRemovesTheVariantsRoutes(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $countRoutes = static function() use ($connection, $variantId): int {
            $count = $connection->fetchOne(
                'SELECT COUNT(*) FROM ro_routes WHERE resource_key = ? AND resource_id = ?',
                [ProductInterface::RESOURCE_KEY, $variantId],
            );
            self::assertIsNumeric($count);

            return (int) $count;
        };
        $this->assertGreaterThan(0, $countRoutes());

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        $this->assertSame(0, $countRoutes());
    }

    public function testRestoringAVariantWhoseParentIsGoneIsRefused(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());
        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '.json?locale=en');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        /** @var TrashItemRepositoryInterface $trashItemRepository */
        $trashItemRepository = self::getContainer()->get(TrashItemRepositoryInterface::class);
        $trashItem = $trashItemRepository->getOneBy([
            'resourceKey' => ProductInterface::RESOURCE_KEY,
            'resourceId' => $variantId,
        ]);

        $this->client->request('POST', '/admin/api/trash-items/' . $trashItem->getId() . '?action=restore');
        $this->assertHttpStatusCode(409, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('This variant cannot be restored because its parent product no longer exists. Restore the parent product first.', $data['detail'] ?? null);
    }

    public function testPostTriggerPublishesAndUnpublishesTheVariantOnly(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $siblingId = $this->createVariant($parentId, 'Variant M');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertTrue($data['publishedState']);

        $this->assertTrue($this->getVariantPublishedState($parentId, $variantId));
        $this->assertFalse($this->getVariantPublishedState($parentId, $siblingId));

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=unpublish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
        $this->assertTrue($this->getProductPublishedState($parentId));
    }

    public function testRemovingTheProductTranslationUnpublishesItsVariants(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '.json?locale=en&deleteLocale=true');
        $this->assertHttpStatusCode(204, $this->client->getResponse());

        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
    }

    public function testPostTriggerPublishingAVariantOfAnUnpublishedProductReturns409(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');

        $this->assertHttpStatusCode(409, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('A variant can only be published while its product is published in locale "en".', $data['detail']);
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
    }

    public function testPostTriggerRejectsAnUnsupportedAction(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=restore');

        $this->assertHttpStatusCode(400, $this->client->getResponse());
    }

    public function testPostTriggerUnpublishingANeverPublishedVariantReturns409(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=unpublish');

        $this->assertHttpStatusCode(409, $this->client->getResponse());
    }

    public function testPostTriggerWithMismatchedParentReturns404AndDoesNotPublish(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $otherParentId = $this->createProduct($familyId, 'Other', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $otherParentId . '/variants/' . $variantId . '.json?locale=en&action=publish');

        $this->assertHttpStatusCode(404, $this->client->getResponse());
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
    }

    public function testPutWithPublishActionSavesAndPublishesTheVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $this->publishProduct($parentId);

        $this->saveVariant('PUT', $parentId, $variantId, 'publish', 'Variant XL');

        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = $this->getResponseData();
        $this->assertTrue($data['publishedState']);
        $this->assertSame('Variant XL', $data['title']);
        $this->assertTrue($this->getVariantPublishedState($parentId, $variantId));
    }

    public function testPostWithPublishActionCreatesAndPublishesTheVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $this->publishProduct($parentId);

        $this->saveVariant('POST', $parentId, null, 'publish', 'Variant L');

        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = $this->getResponseData();
        $this->assertTrue($data['publishedState']);
        $this->assertIsString($data['id']);
        $this->assertTrue($this->getVariantPublishedState($parentId, $data['id']));
    }

    public function testSavingWithDraftActionDoesNotPublishTheVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $this->publishProduct($parentId);

        $this->saveVariant('PUT', $parentId, $variantId, 'draft', 'Variant XL');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertFalse($this->getResponseData()['publishedState']);

        $this->saveVariant('POST', $parentId, null, 'draft', 'Variant M');
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $this->assertFalse($this->getResponseData()['publishedState']);
    }

    public function testSavingWithAnUnknownActionReturns400AndWritesNothing(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->saveVariant('PUT', $parentId, $variantId, 'unpublish', 'Variant XL');
        $this->assertHttpStatusCode(400, $this->client->getResponse());
        $this->assertSame('Unsupported action "unpublish", expected one of "draft", "publish", "request_for_review", "request_for_review_draft".', $this->getResponseData()['detail']);

        $this->saveVariant('POST', $parentId, null, 'bogus', 'Variant M');
        $this->assertHttpStatusCode(400, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $this->assertSame('Variant L', $this->getResponseData()['title']);
        $this->assertSame(1, $this->countVariants($parentId));
    }

    public function testPostWithPublishActionUnderAnUnpublishedProductReturns409AndCreatesNoVariant(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->saveVariant('POST', $parentId, null, 'publish', 'Variant L');

        $this->assertHttpStatusCode(409, $this->client->getResponse());
        $this->assertSame(
            'A variant can only be published while its product is published in locale "en".',
            $this->getResponseData()['detail'],
        );
        $this->assertSame(0, $this->countVariants($parentId));
    }

    public function testPutWithPublishActionUnderAnUnpublishedProductReturns409AndSavesNothing(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->saveVariant('PUT', $parentId, $variantId, 'publish', 'Variant XL');

        $this->assertHttpStatusCode(409, $this->client->getResponse());
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $this->assertSame('Variant L', $this->getResponseData()['title']);
    }

    public function testPostTriggerRemoveDraftRevertsTheDraftToTheLiveContent(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $this->publishProduct($parentId);
        $this->saveVariant('PUT', $parentId, $variantId, 'publish', 'Variant L');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->saveVariant('PUT', $parentId, $variantId, 'draft', 'Variant draft');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->assertSame('Variant draft', $this->getResponseData()['title']);

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=remove_draft');

        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = $this->getResponseData();
        $this->assertSame('Variant L', $data['title']);
        $this->assertTrue($data['publishedState']);
    }

    /**
     * @param 'POST'|'PUT' $method
     */
    #[DataProvider('provideSaveMethods')]
    public function testSaveAndPublishWithoutLivePermissionIsForbidden(string $method): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $this->publishProduct($parentId);
        $this->loginAsUserWithoutLivePermission();

        $this->saveVariant($method, $parentId, 'PUT' === $method ? $variantId : null, 'publish', 'Variant renamed');

        $this->assertHttpStatusCode(403, $this->client->getResponse());
        $this->assertSame(1, $this->countVariants($parentId));
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $data = $this->getResponseData();
        $this->assertSame('Variant L', $data['title']);
        $this->assertFalse($data['publishedState']);
    }

    /**
     * @return iterable<string, array{'POST'|'PUT'}>
     */
    public static function provideSaveMethods(): iterable
    {
        yield 'create' => ['POST'];
        yield 'update' => ['PUT'];
    }

    #[DataProvider('provideLiveTransitions')]
    public function testPostTriggerWithoutLivePermissionIsForbidden(string $transition): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $this->publishProduct($parentId);
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->saveVariant('PUT', $parentId, $variantId, 'draft', 'Variant draft');
        $this->loginAsUserWithoutLivePermission();

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=' . $transition);

        $this->assertHttpStatusCode(403, $this->client->getResponse());
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $data = $this->getResponseData();
        $this->assertSame('Variant draft', $data['title']);
        $this->assertNotNull($data['published'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLiveTransitions(): iterable
    {
        yield 'publish' => ['publish'];
        yield 'unpublish' => ['unpublish'];
        yield 'remove draft' => ['remove_draft'];
    }

    private function loginAsUserWithoutLivePermission(): void
    {
        $this->createUserWithPermissions('variant_editor', 112); // VIEW, ADD and EDIT

        self::ensureKernelShutdown();
        $this->client = $this->createAuthenticatedClient([], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'PHP_AUTH_USER' => 'variant_editor',
            'PHP_AUTH_PW' => 'test',
        ]);
    }

    private function createUserWithPermissions(string $username, int $permissions): void
    {
        $entityManager = self::getEntityManager();

        $role = new Role();
        $role->setName('Limited Role');
        $role->setSystem('Sulu');
        $entityManager->persist($role);

        $permission = new Permission();
        $permission->setRole($role);
        $permission->setPermissions($permissions);
        $permission->setContext(ProductAdmin::SECURITY_CONTEXT);
        $entityManager->persist($permission);

        $contact = new Contact();
        $contact->setFirstName('Limited');
        $contact->setLastName('User');
        $entityManager->persist($contact);

        $user = new User();
        $user->setUsername($username);
        $user->setSalt('');
        $user->setLocale('en');
        $user->setEmail($username . '@test.com');
        $user->setContact($contact);
        /** @var PasswordHasherFactoryInterface $passwordHasherFactory */
        $passwordHasherFactory = self::getContainer()->get('security.password_hasher_factory');
        $user->setPassword($passwordHasherFactory->getPasswordHasher($user)->hash('test'));
        $entityManager->persist($user);

        $userRole = new UserRole();
        $userRole->setRole($role);
        $userRole->setUser($user);
        $userRole->setLocale((string) \json_encode(['en']));
        $user->addUserRole($userRole);
        $entityManager->persist($userRole);

        $entityManager->flush();
        $entityManager->clear();
    }

    private function publishProduct(string $productId): void
    {
        $this->client->request('POST', '/admin/api/products/' . $productId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    /**
     * @param 'POST'|'PUT' $method
     */
    private function saveVariant(string $method, string $parentId, ?string $variantId, string $action, string $title): void
    {
        $this->client->request(
            $method,
            '/admin/api/products/' . $parentId . '/variants' . (null === $variantId ? '' : '/' . $variantId) . '.json?locale=en&action=' . $action,
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CODE-' . \uniqid(),
                'title' => $title,
                'url' => '/variant-' . \uniqid(),
            ]) ?: null,
        );
    }

    /**
     * @return array<mixed>
     */
    private function getResponseData(): array
    {
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);

        return $data;
    }

    private function countVariants(string $parentId): int
    {
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        return \count($this->getListedVariantIds());
    }

    public function testVariantCreateAndModifyDoNotRequireInheritedNonVariantAttribute(): void
    {
        self::purgeDatabase();

        $sharedUuid = $this->createAttribute('color', 'Color');
        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([
            $sharedUuid => ['required' => true, 'mode' => 'shared'],
            $axisUuid => ['mode' => 'variant_specific'],
        ]);
        // The parent carries the required shared (non-variant) attribute value.
        $parentId = $this->createProduct(
            $familyId,
            'Parent Product',
            ProductInterface::TYPE_PRODUCT_WITH_VARIANTS,
            [$sharedUuid => 'Red'],
        );

        // Creating a variant with only its own axis value must succeed, even
        // though the family has a required non-variant attribute the variant
        // itself never carries (it is inherited from the parent).
        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'L'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        // Modifying the variant, again with only its own axis value, must
        // also succeed.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'XL'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testSimpleProductStillRequiresRequiredNonVariantAttribute(): void
    {
        self::purgeDatabase();

        $sharedUuid = $this->createAttribute('color', 'Color');
        $familyId = $this->createProductFamily([
            $sharedUuid => ['required' => true, 'mode' => 'shared'],
        ]);
        $parentId = $this->createProduct($familyId, 'Simple Product', attributes: [$sharedUuid => 'Red']);

        // A non-variant (parent/simple) product must still be rejected when the
        // required attribute is missing; the variant exemption must not weaken
        // this check.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Simple Product',
                'attributes' => [$sharedUuid => null],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(422, $this->client->getResponse());
    }

    public function testParentWithRequiredVariantAttributeIsSavable(): void
    {
        self::purgeDatabase();

        // the axis is only rendered on the variant overlay, so the parent cannot satisfy it
        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([
            $axisUuid => ['required' => true, 'mode' => 'variant_specific'],
        ]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Parent Product',
                'attributes' => [],
            ]) ?: null,
        );

        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testPostVariantEnforcesRequiredAttributeWhenKeyIsAbsentFromRequest(): void
    {
        self::purgeDatabase();

        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([
            $axisUuid => ['required' => true, 'mode' => 'variant_specific'],
        ]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
            ]) ?: null,
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(422, $response);
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey(
            'detail',
            $data,
            'an untouched overlay field posts no `attributes` key, and the required axis attribute must still be enforced',
        );

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-M',
                'title' => 'Variant M',
                'attributes' => [$axisUuid => 'M'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
    }

    public function testPostVariantWithInvalidAttributeTypeReturns400(): void
    {
        self::purgeDatabase();

        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([
            $axisUuid => ['required' => false, 'mode' => 'variant_specific'],
        ]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-S',
                'title' => 'Variant S',
                'attributes' => [$axisUuid => 12345],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testVariantPersistsDetailsFields(): void
    {
        self::purgeDatabase();

        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'details' => ['shortDescription' => '<p>Variant blurb</p>'],
            ]) ?: null,
        );

        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request(
            'GET',
            '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en',
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['details']);
        $this->assertSame('<p>Variant blurb</p>', $data['details']['shortDescription']);
    }

    public function testCreatingAVariantLeavesTheParentPublished(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->createVariant($parentId, 'Variant L');

        $this->assertTrue($this->getProductPublishedState($parentId));
    }

    public function testClientSubmittedTypeIsIgnored(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'type' => 'bogus-type',
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        $container = self::getContainer();
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $container->get(ProductRepositoryInterface::class);
        $variant = $productRepository->getOneBy(['uuid' => $childId]);
        $this->assertInstanceOf(Product::class, $variant);
        $this->assertSame(ProductInterface::TYPE_VARIANT, $variant->getType());

        // ... and a PUT attempting the same must also be ignored.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'type' => 'bogus-type',
            ]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $variant = $productRepository->getOneBy(['uuid' => $childId]);
        $this->assertInstanceOf(Product::class, $variant);
        $this->assertSame(ProductInterface::TYPE_VARIANT, $variant->getType());
    }

    public function testPublishingParentLeavesItsVariantsUnpublished(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertTrue($this->getProductPublishedState($parentId));
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
    }

    public function testUnpublishingParentUnpublishesItsVariants(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');
        $unpublishedVariantId = $this->createVariant($parentId, 'Variant XL');

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=unpublish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertFalse($this->getProductPublishedState($parentId));
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
        $this->assertFalse($this->getVariantPublishedState($parentId, $unpublishedVariantId));

        // publishing the product again leaves its variants unpublished
        $this->client->request('POST', '/admin/api/products/' . $parentId . '.json?locale=en&action=publish');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertTrue($this->getProductPublishedState($parentId));
        $this->assertFalse($this->getVariantPublishedState($parentId, $variantId));
    }

    private function getProductPublishedState(string $productId): bool
    {
        $this->client->request('GET', '/admin/api/products/' . $productId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsBool($data['publishedState']);

        return $data['publishedState'];
    }

    private function getVariantPublishedState(string $parentId, string $variantId): bool
    {
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsBool($data['publishedState']);

        return $data['publishedState'];
    }

    /**
     * A plain locale mismatch (GET with a locale the variant was never translated into) does not
     * reach this branch — Sulu's ghost-locale fallback still resolves content via the always-present
     * unlocalized dimension content row (see testCgetExposesPublishAndGhostIndicators).
     * ContentNotFoundException is only raised once every dimension content row is gone, so — mirroring
     * ProductControllerTest::testGetReturnsTemplateOnlyWhenContentMissing() — the rows are deleted directly.
     */
    public function testGetReturnsTemplateOnlyWhenVariantContentMissing(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $variantId = $this->createVariant($parentId, 'Variant L');

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->createQuery('DELETE FROM ' . ProductDimensionContent::class . ' pdc WHERE pdc.product = (SELECT p FROM ' . Product::class . ' p WHERE p.uuid = :uuid)')
            ->setParameter('uuid', $variantId)
            ->execute();
        $em->clear();

        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $variantId . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);
        $this->assertSame(
            ['template' => ProductInterface::TEMPLATE_TYPE],
            \json_decode((string) $response->getContent(), true),
        );
    }

    public function testPostWithNonExistentParentReturns404(): void
    {
        self::purgeDatabase();

        $this->client->request(
            'POST',
            '/admin/api/products/non-existent-uuid/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'X-1', 'title' => 'Should Fail']) ?: null,
        );

        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testPutWithNonExistentVariantIdReturns404(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/non-existent-uuid.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'X-1', 'title' => 'Should Fail']) ?: null,
        );

        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testDeleteWithNonExistentVariantIdReturns404(): void
    {
        self::purgeDatabase();
        $familyId = $this->createProductFamily();
        $parentId = $this->createProduct($familyId, type: ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request('DELETE', '/admin/api/products/' . $parentId . '/variants/non-existent-uuid.json?locale=en');

        $this->assertHttpStatusCode(404, $this->client->getResponse());
    }

    public function testPutClearingRequiredVariantAttributeReturns422(): void
    {
        self::purgeDatabase();

        $axisUuid = $this->createAttribute('size', 'Size');
        $familyId = $this->createProductFamily([$axisUuid => ['required' => true, 'mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'L'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        // Explicitly clearing the required axis attribute's value must be rejected.
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => null],
            ]) ?: null,
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(422, $response);
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPutWithInvalidAttributeValueReturns400(): void
    {
        self::purgeDatabase();

        $axisUuid = $this->createAttribute('weight', 'Weight', AttributeInterface::TYPE_NUMBER);
        $familyId = $this->createProductFamily([$axisUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => '10'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'CX3-RD-L',
                'title' => 'Variant L',
                'attributes' => [$axisUuid => 'not-a-number'],
            ]) ?: null,
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);
        $this->assertSame(
            ['detail' => 'Invalid attribute value provided.'],
            \json_decode((string) $response->getContent(), true),
        );
    }

    public function testRangeAxisAttributeRoundTripsAsAnObject(): void
    {
        self::purgeDatabase();

        $rangeUuid = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE);
        $familyId = $this->createProductFamily([$rangeUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);

        $this->assertNull($this->getVariantAttribute($parentId, $childId, $rangeUuid));

        $this->putVariantAttribute($parentId, $childId, $rangeUuid, ['from' => -20, 'to' => 60]);
        $this->assertEquals(['from' => -20.0, 'to' => 60.0], $this->getVariantAttribute($parentId, $childId, $rangeUuid));

        $this->putVariantAttribute($parentId, $childId, $rangeUuid, ['from' => 5]);
        $this->assertEquals(['from' => 5.0, 'to' => null], $this->getVariantAttribute($parentId, $childId, $rangeUuid));

        $this->putVariantAttribute($parentId, $childId, $rangeUuid, ['to' => 7.5]);
        $this->assertEquals(['from' => null, 'to' => 7.5], $this->getVariantAttribute($parentId, $childId, $rangeUuid));
    }

    public function testRangeAxisAttributeIsReturnedWhenCreatingTheVariant(): void
    {
        self::purgeDatabase();

        $rangeUuid = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE);
        $familyId = $this->createProductFamily([$rangeUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'RANGE-1',
                'title' => 'Variant',
                'attributes' => [$rangeUuid => ['from' => 1, 'to' => 2]],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $this->assertIsArray($created['attributes']);
        $this->assertEquals(['from' => 1.0, 'to' => 2.0], $created['attributes'][$rangeUuid]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideEmptyRanges(): iterable
    {
        yield 'null' => [null];
        yield 'an empty object' => [[]];
        yield 'both bounds null' => [['from' => null, 'to' => null]];
    }

    #[DataProvider('provideEmptyRanges')]
    public function testEmptyRangeClearsTheVariantAttribute(mixed $empty): void
    {
        self::purgeDatabase();

        $rangeUuid = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE);
        $familyId = $this->createProductFamily([$rangeUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);

        $this->putVariantAttribute($parentId, $childId, $rangeUuid, ['from' => 1, 'to' => 2]);
        $this->putVariantAttribute($parentId, $childId, $rangeUuid, $empty);

        $this->assertNull($this->getVariantAttribute($parentId, $childId, $rangeUuid));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidRanges(): iterable
    {
        yield 'a non-numeric bound' => [['from' => 'low', 'to' => 5]];
        yield 'an unknown field' => [['foo' => 1]];
        yield 'a plain number' => [5];
    }

    #[DataProvider('provideInvalidRanges')]
    public function testInvalidRangeOfAVariantReturns400AndKeepsTheValue(mixed $invalid): void
    {
        self::purgeDatabase();

        $rangeUuid = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE);
        $familyId = $this->createProductFamily([$rangeUuid => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);
        $this->putVariantAttribute($parentId, $childId, $rangeUuid, ['from' => 1, 'to' => 2]);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$rangeUuid => $invalid]]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);
        $this->assertSame(
            ['detail' => 'Invalid attribute value provided.'],
            \json_decode((string) $response->getContent(), true),
        );
        $this->assertEquals(['from' => 1.0, 'to' => 2.0], $this->getVariantAttribute($parentId, $childId, $rangeUuid));
    }

    public function testRequiredRangeAxisAttributeNeedsAtLeastOneBound(): void
    {
        self::purgeDatabase();

        $rangeUuid = $this->createAttribute('temperature', 'Temperature', AttributeInterface::TYPE_NUMBER_RANGE);
        $familyId = $this->createProductFamily([$rangeUuid => ['required' => true, 'mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'RANGE-1',
                'title' => 'Variant',
                'attributes' => [$rangeUuid => ['from' => null, 'to' => null]],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(422, $this->client->getResponse());

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'RANGE-2',
                'title' => 'Variant',
                'attributes' => [$rangeUuid => ['to' => 3]],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        foreach ([null, [], ['from' => null, 'to' => null]] as $empty) {
            $this->client->request(
                'PUT',
                '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'attributes' => [$rangeUuid => $empty]]) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $this->assertEquals(['from' => null, 'to' => 3.0], $this->getVariantAttribute($parentId, $childId, $rangeUuid));
    }

    public function testMultiOptionsAxisAttributeRoundTripsAsAListStoredOneRowPerOption(): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);

        $this->assertNull($this->getVariantAttribute($parentId, $childId, $attributeId));

        $this->putVariantAttribute($parentId, $childId, $attributeId, ['red', 'blue']);
        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getVariantAttribute($parentId, $childId, $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($childId, $attributeId));

        $this->putVariantAttribute($parentId, $childId, $attributeId, ['blue', 'green']);
        $this->assertEqualsCanonicalizing(['blue', 'green'], $this->getVariantAttribute($parentId, $childId, $attributeId));
        $this->assertSame(['blue', 'green'], $this->getStoredMultiOptionKeys($childId, $attributeId));
    }

    public function testMultiOptionsAxisAttributeIsReturnedWhenCreatingTheVariant(): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'MULTI-1',
                'title' => 'Variant',
                'attributes' => [$attributeId => ['red', 'green']],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $this->assertIsArray($created['attributes']);
        $this->assertEqualsCanonicalizing(['red', 'green'], $created['attributes'][$attributeId]);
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
    public function testEmptyMultiOptionsClearsTheVariantAttribute(mixed $empty): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);

        $this->putVariantAttribute($parentId, $childId, $attributeId, ['red', 'blue']);
        $this->putVariantAttribute($parentId, $childId, $attributeId, $empty);

        $this->assertNull($this->getVariantAttribute($parentId, $childId, $attributeId));
        $this->assertSame([], $this->getStoredMultiOptionKeys($childId, $attributeId));
    }

    public function testMultiOptionsOfAVariantStoresDuplicatesOnce(): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);

        $this->putVariantAttribute($parentId, $childId, $attributeId, ['red', 'blue', 'red']);

        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getVariantAttribute($parentId, $childId, $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($childId, $attributeId));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidMultiOptions(): iterable
    {
        yield 'an unknown option' => [['red', 'purple']];
        yield 'a string' => ['red'];
        yield 'an object' => [['a' => 'red']];
        yield 'a number in the list' => [[1]];
    }

    #[DataProvider('provideInvalidMultiOptions')]
    public function testInvalidMultiOptionsOfAVariantReturns400AndKeepsTheValue(mixed $invalid): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);
        $childId = $this->createVariant($parentId);
        $this->putVariantAttribute($parentId, $childId, $attributeId, ['red', 'blue']);

        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $invalid]]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(400, $response);
        $this->assertSame(
            ['detail' => 'Invalid attribute value provided.'],
            \json_decode((string) $response->getContent(), true),
        );
        $this->assertEqualsCanonicalizing(['red', 'blue'], $this->getVariantAttribute($parentId, $childId, $attributeId));
        $this->assertSame(['blue', 'red'], $this->getStoredMultiOptionKeys($childId, $attributeId));
    }

    public function testRequiredMultiOptionsAxisAttributeNeedsAtLeastOneSelectedOption(): void
    {
        self::purgeDatabase();

        $attributeId = $this->createMultiOptionsAttribute();
        $familyId = $this->createProductFamily([$attributeId => ['required' => true, 'mode' => 'variant_specific']]);
        $parentId = $this->createProduct($familyId, 'Parent Product', ProductInterface::TYPE_PRODUCT_WITH_VARIANTS);

        foreach ([[$attributeId => []], [$attributeId => null]] as $attributes) {
            $this->client->request(
                'POST',
                '/admin/api/products/' . $parentId . '/variants.json?locale=en',
                [],
                [],
                [],
                \json_encode([
                    'locale' => 'en',
                    'code' => 'MULTI-1',
                    'title' => 'Variant',
                    'attributes' => $attributes,
                ]) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'code' => 'MULTI-2',
                'title' => 'Variant',
                'attributes' => [$attributeId => ['green']],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $created = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($created);
        $childId = $created['id'];
        $this->assertIsString($childId);

        foreach ([null, []] as $empty) {
            $this->client->request(
                'PUT',
                '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'attributes' => [$attributeId => $empty]]) ?: null,
            );
            $this->assertHttpStatusCode(422, $this->client->getResponse());
        }

        $this->assertSame(['green'], $this->getVariantAttribute($parentId, $childId, $attributeId));

        $this->putVariantAttribute($parentId, $childId, $attributeId, ['blue']);
        $this->assertSame(['blue'], $this->getVariantAttribute($parentId, $childId, $attributeId));
    }

    /**
     * The option keys of the draft rows stored for the attribute, sorted; every row is named by the uuid of its option.
     *
     * @return list<string>
     */
    private function getStoredMultiOptionKeys(string $productId, string $attributeId): array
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
            ->setParameter('uuid', $productId)
            ->setParameter('stage', DimensionContentInterface::STAGE_DRAFT)
            ->setParameter('attributeId', $attributeId)
            ->orderBy('attributeOption.key')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            $this->assertSame($row['optionUuid'], $row['valueKey']);
        }

        return \array_column($rows, 'optionKey');
    }

    private function putVariantAttribute(string $parentId, string $childId, string $attributeUuid, mixed $value): void
    {
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'attributes' => [$attributeUuid => $value]]) ?: null,
        );
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    private function getVariantAttribute(string $parentId, string $childId, string $attributeUuid): mixed
    {
        $this->client->request('GET', '/admin/api/products/' . $parentId . '/variants/' . $childId . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertIsArray($data['attributes']);

        return $data['attributes'][$attributeUuid] ?? null;
    }

    /**
     * `resolveFamily()` throws a plain `\RuntimeException` — surfaced as a 500 — when the parent
     * was never assigned a product family (`productFamily` omitted at creation).
     */
    public function testPostVariantUnderParentWithNoProductFamilyReturns500(): void
    {
        self::purgeDatabase();

        $this->client->request(
            'POST',
            '/admin/api/products.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'title' => 'Orphan Parent',
                'url' => '/orphan-parent',
                'type' => ProductInterface::TYPE_PRODUCT_WITH_VARIANTS,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $parentId = $data['id'];
        $this->assertIsString($parentId);

        $this->client->request(
            'POST',
            '/admin/api/products/' . $parentId . '/variants.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'code' => 'ORPHAN-1', 'title' => 'Should Fail']) ?: null,
        );

        $this->assertHttpStatusCode(500, $this->client->getResponse());
    }
}
