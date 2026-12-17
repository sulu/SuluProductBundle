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

use PHPUnit\Framework\Attributes\CoversClass;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Content\Domain\Model\DimensionContentCollection;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Tests\Functional\Traits\CreateMediaTrait;
use Sulu\Product\Application\Mapper\ProductDocumentsMapper;
use Sulu\Product\Application\Message\ModifyProductDocumentsMessage;
use Sulu\Product\Application\MessageHandler\ModifyProductDocumentsMessageHandler;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductDocumentsDataMapper;
use Sulu\Product\UserInterface\Controller\Admin\ProductController;
use Sulu\Product\UserInterface\Controller\Admin\ProductMediaController;
use Sulu\Product\UserInterface\Controller\Admin\ProductVariantController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

#[CoversClass(ProductMediaController::class)]
#[CoversClass(ProductController::class)]
#[CoversClass(ProductVariantController::class)]
#[CoversClass(ModifyProductDocumentsMessageHandler::class)]
#[CoversClass(ModifyProductDocumentsMessage::class)]
#[CoversClass(ProductDocumentsMapper::class)]
#[CoversClass(ProductDocumentsDataMapper::class)]
final class ProductDocumentsTest extends SuluTestCase
{
    use CreateMediaTrait;

    private KernelBrowser $client;

    private int $counter = 0;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::purgeDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    public function testAddingMediasShowsThemOnTheProductAndInTheList(): void
    {
        $id = $this->createProduct();
        [$first, $second] = [$this->createMediaId(), $this->createMediaId()];

        $response = $this->patch($id, [$second, $first]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame(['id' => $id, 'medias' => [$first, $second]], $response);
        $this->assertSame([$first, $second], $this->getProduct($id)['medias']);
        $this->assertEqualsCanonicalizing([$first, $second], $this->listedMediaIds($id));
    }

    public function testPatchingReplacesTheMedias(): void
    {
        $id = $this->createProduct();
        [$first, $second, $third] = [$this->createMediaId(), $this->createMediaId(), $this->createMediaId()];
        $this->patch($id, [$first, $second]);

        $response = $this->patch($id, [$second, $third]);

        $this->assertSame([$second, $third], $response['medias']);
        $this->assertEqualsCanonicalizing([$second, $third], $this->listedMediaIds($id));
    }

    public function testTheListOnlyShowsTheMediasOfItsProduct(): void
    {
        $id = $this->createProduct();
        $other = $this->createProduct();
        [$mine, $theirs] = [$this->createMediaId(), $this->createMediaId()];
        $this->patch($id, [$mine]);
        $this->patch($other, [$theirs]);

        $this->assertSame([$mine], $this->listedMediaIds($id));
    }

    public function testRemovingAMediaTakesItOffTheProduct(): void
    {
        $id = $this->createProduct();
        [$first, $second] = [$this->createMediaId(), $this->createMediaId()];
        $this->patch($id, [$first, $second]);

        $this->client->request('DELETE', '/admin/api/product-medias/' . $first . '.json?contactId=' . $id);

        $this->assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->assertSame([$second], $this->getProduct($id)['medias']);
    }

    public function testRemovingAMediaThatIsNotOnTheProductIsNotFound(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();

        $this->client->request('DELETE', '/admin/api/product-medias/' . $media . '.json?contactId=' . $id);

        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testRemovingThePublishedDocumentsEmptiesTheList(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->patch($id, [$media]);
        $this->put($id, [], 'publish');

        $this->client->request('DELETE', '/admin/api/product-medias/' . $media . '.json?contactId=' . $id);

        $this->assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->assertSame([], $this->listedMediaIds($id));
        $this->assertSame([], $this->getProduct($id)['medias']);
        $this->assertSame([$media], $this->documentIdsOfStage($id, DimensionContentInterface::STAGE_LIVE));
    }

    public function testTheListAndTheRemovalOfAnUnknownProductAreNotFound(): void
    {
        $unknown = '01234567-0123-7123-8123-0123456789ab';

        $this->client->request('GET', '/admin/api/product-medias.json?contactId=' . $unknown . '&locale=en');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('DELETE', '/admin/api/product-medias/1.json?contactId=' . $unknown);
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testPatchingAnUnknownProductIsNotFound(): void
    {
        $this->patch('01234567-0123-7123-8123-0123456789ab', []);

        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testPatchingAMediaThatDoesNotExistIsNotFound(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->patch($id, [$media]);

        $this->patch($id, [$media, 999999]);

        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->assertSame([$media], $this->getProduct($id)['medias']);
    }

    public function testPatchingMediasThatAreNotAListOfIdsIsABadRequest(): void
    {
        $id = $this->createProduct();

        $this->client->request('PATCH', '/admin/api/products/' . $id . '.json', [], [], [], \json_encode(['medias' => 'one']) ?: null);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->patch($id, ['one']);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testTheDocumentsAreStillSetThroughTheDetailsOfASave(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();

        $this->put($id, ['details' => ['shortDescription' => '<p>Hi</p>', 'documents' => ['ids' => [$media]]]]);

        $product = $this->getProduct($id);
        $this->assertSame([$media], $product['medias']);
        $this->assertSame(['shortDescription' => '<p>Hi</p>'], $product['details']);
    }

    public function testSavingTheDetailsKeepsTheDocumentsOfTheTab(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->patch($id, [$media]);

        $this->put($id, ['details' => ['shortDescription' => '<p>Hi</p>'], 'medias' => []]);

        $this->assertSame([$media], $this->getProduct($id)['medias']);
    }

    public function testTheDocumentsGoLiveWithThePublish(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->put($id, [], 'publish');

        $this->patch($id, [$media]);

        $this->assertSame([], $this->documentIdsOfStage($id, DimensionContentInterface::STAGE_LIVE));
        $this->assertSame('draft', $this->getProduct($id)['workflowPlace']);

        $this->put($id, [], 'publish');

        $this->assertSame([$media], $this->documentIdsOfStage($id, DimensionContentInterface::STAGE_LIVE));
        $this->assertSame([$media], $this->documentIdsOfStage($id, DimensionContentInterface::STAGE_DRAFT));
    }

    public function testPatchingGivesEveryLocaleChangesToPublish(): void
    {
        $id = $this->createProduct();
        $this->put($id, [], 'publish');
        $this->put($id, ['url' => '/documents-product-de-' . $this->counter], 'publish', 'de');

        $this->patch($id, [$this->createMediaId()]);

        $this->assertSame('draft', $this->getProduct($id)['workflowPlace']);
        $this->assertSame('draft', $this->getProduct($id, 'de')['workflowPlace']);
    }

    public function testAnEmptyListInTheDetailsRemovesTheDocuments(): void
    {
        $id = $this->createProduct();
        $this->patch($id, [$this->createMediaId()]);

        $this->put($id, ['details' => ['documents' => ['ids' => []]]]);

        $this->assertSame([], $this->getProduct($id)['medias']);
    }

    public function testAVariantTakesItsDocumentsWithoutTheParentInTheUrl(): void
    {
        $parent = $this->createProduct('product_with_variants');
        $variant = $this->createVariant($parent);
        $media = $this->createMediaId();

        $this->client->request('PATCH', '/admin/api/products/-/variants/' . $variant . '.json', [], [], [], \json_encode(['medias' => [$media]]) ?: null);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame(['id' => $variant, 'medias' => [$media]], \json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->assertSame([$media], $this->listedMediaIds($variant));
        $this->assertSame([], $this->getProduct($parent)['medias']);
    }

    public function testAVariantIsLoadedWithoutTheParentInTheUrl(): void
    {
        $parent = $this->createProduct('product_with_variants');
        $variant = $this->createVariant($parent);

        $this->client->request('GET', '/admin/api/products/-/variants/' . $variant . '.json?locale=en');

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame($variant, $data['id']);
        $this->assertSame([], $data['medias']);

        $this->client->request('GET', '/admin/api/products/-/variants/' . $parent . '.json?locale=en');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testAVariantPatchTakesTheSameListAsAProduct(): void
    {
        $parent = $this->createProduct('product_with_variants');
        $variant = $this->createVariant($parent);

        $this->client->request('PATCH', '/admin/api/products/-/variants/' . $variant . '.json', [], [], [], \json_encode(['medias' => [999999]]) ?: null);
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('PATCH', '/admin/api/products/-/variants/' . $variant . '.json', [], [], [], \json_encode(['medias' => ['one']]) ?: null);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testPatchingWithoutMediasIsABadRequestAndKeepsTheDocuments(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->patch($id, [$media]);

        $this->client->request('PATCH', '/admin/api/products/' . $id . '.json', [], [], [], \json_encode(['title' => 'Other']) ?: null);

        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
        $this->assertSame([$media], $this->getProduct($id)['medias']);
    }

    public function testALocaleWithoutContentStillCarriesTheDocuments(): void
    {
        $id = $this->createProduct();
        $media = $this->createMediaId();
        $this->patch($id, [$media]);

        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=de');

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame([$media], $data['medias']);
    }

    private function createMediaId(): int
    {
        $media = self::createMedia(self::createCollection());
        self::getEntityManager()->flush();

        return $media->getId();
    }

    private function createProduct(string $type = 'product'): string
    {
        ++$this->counter;

        $this->client->request('POST', '/admin/api/product-families.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'name' => 'Family',
            'key' => \uniqid('family-'),
        ]) ?: null);
        /** @var array{id: string} $family */
        $family = \json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request('POST', '/admin/api/products.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'title' => 'Product ' . $this->counter,
            'url' => 'product_with_variants' === $type ? null : '/documents-product-' . $this->counter,
            'productFamily' => $family['id'],
            'type' => $type,
        ]) ?: null);
        $this->assertSame(201, $this->client->getResponse()->getStatusCode());
        /** @var array{id: string} $product */
        $product = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return $product['id'];
    }

    private function createVariant(string $parentId): string
    {
        ++$this->counter;

        $this->client->request('POST', '/admin/api/products/' . $parentId . '/variants.json?locale=en', [], [], [], \json_encode([
            'locale' => 'en',
            'title' => 'Variant ' . $this->counter,
            'code' => 'DOC-V-' . $this->counter,
            'url' => '/documents-variant-' . $this->counter,
        ]) ?: null);
        $this->assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        /** @var array{id: string} $variant */
        $variant = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return $variant['id'];
    }

    /**
     * @param array<array-key, mixed> $mediaIds
     *
     * @return array<string, mixed>
     */
    private function patch(string $id, array $mediaIds): array
    {
        $this->client->request('PATCH', '/admin/api/products/' . $id . '.json', [], [], [], \json_encode(['medias' => $mediaIds]) ?: null);

        /** @var array<string, mixed> */
        return \json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function put(string $id, array $data, string $action = 'draft', string $locale = 'en'): void
    {
        $this->client->request(
            'PUT',
            '/admin/api/products/' . $id . '.json?locale=' . $locale . '&action=' . $action,
            [],
            [],
            [],
            \json_encode(['locale' => $locale, 'title' => 'Product'] + $data) ?: null,
        );
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function getProduct(string $id, string $locale = 'en'): array
    {
        $this->client->request('GET', '/admin/api/products/' . $id . '.json?locale=' . $locale);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        /** @var array<string, mixed> */
        return \json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /**
     * @return int[]
     */
    private function documentIdsOfStage(string $id, string $stage): array
    {
        self::getEntityManager()->clear();
        /** @var ProductRepositoryInterface $repository */
        $repository = self::getContainer()->get('sulu_product.product_repository');

        $dimensionContent = (new DimensionContentCollection($repository->getOneBy(['uuid' => $id])->getDimensionContents(), [], ProductDimensionContent::class))
            ->getDimensionContent(['locale' => null, 'stage' => $stage]);

        return $dimensionContent instanceof ProductDimensionContentInterface ? $dimensionContent->getDocumentIds() : [];
    }

    /**
     * @return int[]
     */
    private function listedMediaIds(string $id): array
    {
        $this->client->request('GET', '/admin/api/product-medias.json?contactId=' . $id . '&locale=en');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        /** @var array{_embedded: array{product_media: list<array{id: int}>}} $list */
        $list = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return \array_map(static fn (array $media): int => $media['id'], $list['_embedded']['product_media']);
    }
}
