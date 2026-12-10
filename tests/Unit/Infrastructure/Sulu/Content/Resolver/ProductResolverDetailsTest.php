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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Content\Resolver;

use PHPUnit\Framework\Attributes\CoversClass;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadataLoaderInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Infrastructure\Sulu\Content\PropertyResolver\MediaSelectionPropertyResolver;
use Sulu\Bundle\MediaBundle\Infrastructure\Sulu\Content\PropertyResolver\SingleMediaSelectionPropertyResolver;
use Sulu\Bundle\MediaBundle\Infrastructure\Sulu\Content\ResourceLoader\MediaResourceLoader;
use Sulu\Content\Application\ContentResolver\Value\ContentView;
use Sulu\Content\Application\ContentResolver\Value\ResolvableResource;
use Sulu\Content\Application\MetadataResolver\MetadataResolver;
use Sulu\Content\Application\PropertyResolver\PropertyResolverProvider;
use Sulu\Content\Application\PropertyResolver\Resolver\DefaultPropertyResolver;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductFamily;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Content\Resolver\ProductResolver;
use Sulu\Route\Domain\Model\Route;

#[CoversClass(ProductResolver::class)]
class ProductResolverDetailsTest extends ProductResolverTestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<FormMetadataLoaderInterface> */
    private ObjectProphecy $formMetadataLoader;

    private ProductResolver $resolver;

    protected function setUp(): void
    {
        $this->formMetadataLoader = $this->prophesize(FormMetadataLoaderInterface::class);
        $this->formMetadataLoader->getMetadata(Argument::cetera())->willReturn(null);

        // real property resolvers, selected by each field's XML type
        $metadataResolver = new MetadataResolver(
            new PropertyResolverProvider(new \ArrayIterator([
                'default' => new DefaultPropertyResolver(),
                'single_media_selection' => new SingleMediaSelectionPropertyResolver(),
                'media_selection' => new MediaSelectionPropertyResolver(),
            ])),
        );

        $this->resolver = $this->createResolver(
            formMetadataLoader: $this->formMetadataLoader->reveal(),
            metadataResolver: $metadataResolver,
        );
    }

    /**
     * @param array<string, string> $fields field name => type
     */
    private function givenFormMetadata(array $fields): void
    {
        $items = [];
        foreach ($fields as $name => $type) {
            $field = new FieldMetadata($name);
            $field->setType($type);
            $items[$name] = $field;
        }

        $formMetadata = new FormMetadata();
        $formMetadata->setKey(ProductInterface::FORM_KEY);
        $formMetadata->setItems($items);

        $this->formMetadataLoader->getMetadata(ProductInterface::FORM_KEY, Argument::type('string'), [])
            ->willReturn($formMetadata);
    }

    private function media(int $id): MediaInterface
    {
        $media = $this->prophesize(MediaInterface::class);
        $media->getId()->willReturn($id);

        return $media->reveal();
    }

    private function makeDimensionContent(mixed $details = []): ProductDimensionContent
    {
        $dimensionContent = new ProductDimensionContent(new Product());
        $dimensionContent->setLocale('en');
        /** @var array<string, mixed> $details */
        $dimensionContent->setDetailsData($details);

        return $dimensionContent;
    }

    /**
     * @return array<mixed, mixed>
     */
    private function resolveProduct(ProductDimensionContent $dimensionContent): array
    {
        $result = $this->resolver->resolve($dimensionContent);
        self::assertInstanceOf(ContentView::class, $result);

        $content = $result->getContent();
        self::assertIsArray($content);

        return $content;
    }

    private function contentViewAt(ProductDimensionContent $dimensionContent, string $key): ContentView
    {
        $view = $this->resolveProduct($dimensionContent)[$key];
        self::assertInstanceOf(ContentView::class, $view);

        return $view;
    }

    public function testReturnsNullForNonProductDimensionContent(): void
    {
        $other = $this->prophesize(DimensionContentInterface::class);

        self::assertNull($this->resolver->resolve($other->reveal()));
    }

    public function testResolvesEntityOwnedFields(): void
    {
        $family = new ProductFamily('fam-uuid');
        $family->setKey('fam-key');

        $dc = $this->makeDimensionContent();
        $dc->setCode('SKU-1');
        $dc->setExternalIdentifier('EXT-1');
        $dc->setProductFamily($family);
        $dc->setStatus('available');
        $dc->setTitle('NC3FXX');
        $dc->setRoute(new Route(ProductInterface::RESOURCE_KEY, 'product-uuid', 'en', '/product/nc3fxx'));

        self::assertSame('NC3FXX', $this->contentViewAt($dc, 'title')->getContent());
        self::assertSame('/product/nc3fxx', $this->contentViewAt($dc, 'url')->getContent());
        self::assertSame('SKU-1', $this->contentViewAt($dc, 'code')->getContent());
        self::assertSame('EXT-1', $this->contentViewAt($dc, 'externalIdentifier')->getContent());
        self::assertSame('available', $this->contentViewAt($dc, 'status')->getContent());

        $familyData = $this->contentViewAt($dc, 'productFamily')->getContent();
        self::assertIsArray($familyData);
        self::assertSame(['uuid', 'key', 'externalIdentifier', 'name', 'image'], \array_keys($familyData));
        self::assertSame('fam-uuid', $familyData['uuid']);
        self::assertSame('fam-key', $familyData['key']);
        self::assertNull($familyData['name']);
        self::assertInstanceOf(ContentView::class, $familyData['image']);
        self::assertNull($familyData['image']->getContent());
    }

    /**
     * Core loads the family image as a media, so it arrives with its formats and tags the page. The
     * image belongs to the family, so the product does not reference it.
     */
    public function testResolvesTheFamilyImageAsMediaWithCacheTagButNoReference(): void
    {
        $image = $this->createStub(MediaInterface::class);
        $image->method('getId')->willReturn(5);

        $family = new ProductFamily();
        $family->setKey('fam-key');
        $family->setImage($image);

        $dc = $this->makeDimensionContent();
        $dc->setProductFamily($family);

        $familyData = $this->contentViewAt($dc, 'productFamily')->getContent();
        self::assertIsArray($familyData);
        $imageView = $familyData['image'];
        self::assertInstanceOf(ContentView::class, $imageView);

        $resource = $imageView->getContent();
        self::assertInstanceOf(ResolvableResource::class, $resource);
        self::assertSame(5, $resource->getId());
        self::assertSame(MediaResourceLoader::getKey(), $resource->getResourceLoaderKey());
        self::assertSame(MediaInterface::RESOURCE_KEY, $resource->getResourceKey());
        self::assertSame([], $imageView->getReferences());
    }

    public function testResolvesNullEntityOwnedFields(): void
    {
        $dc = $this->makeDimensionContent();

        self::assertNull($this->contentViewAt($dc, 'code')->getContent());
        self::assertNull($this->contentViewAt($dc, 'externalIdentifier')->getContent());
        self::assertNull($this->contentViewAt($dc, 'productFamily')->getContent());
        // status is non-nullable and defaults to "available"
        self::assertSame('available', $this->contentViewAt($dc, 'status')->getContent());
    }

    /** A project's own `product_details.xml` field is addressable as `product.<field>`. */
    public function testAProjectDeclaredDetailsFieldIsRequestableByAReference(): void
    {
        $this->givenFormMetadata(['details/customField' => 'text_line']);

        $dc = $this->makeDimensionContent(['customField' => 'from-project']);

        $content = $this->resolveContent($dc, ['custom' => 'product.customField'], $this->resolver);

        self::assertArrayHasKey('custom', $content);
        $view = $content['custom'];
        self::assertInstanceOf(ContentView::class, $view);
        self::assertSame('from-project', $view->getContent());
    }

    public function testADetailsFieldAReferenceDidNotAskForIsNeverResolved(): void
    {
        $this->givenFormMetadata([
            'details/otherField' => 'text_line',
            'details/customField' => 'text_line',
        ]);

        $dc = $this->makeDimensionContent(['otherField' => 'y', 'customField' => 'x']);

        $content = $this->resolveContent($dc, ['custom' => 'product.customField'], $this->resolver);

        self::assertArrayNotHasKey('otherField', $content);
    }

    /** A card shows a picture and a teaser, so a reference gets both without asking for them. */
    public function testImageAndShortDescriptionAreResolvedWithoutBeingAskedFor(): void
    {
        $this->givenFormMetadata([
            'details/image' => 'single_media_selection',
            'details/shortDescription' => 'text_editor',
            'details/customField' => 'text_line',
        ]);

        $dc = $this->makeDimensionContent([
            'image' => ['id' => 7],
            'shortDescription' => '<p>hi</p>',
            'customField' => 'x',
        ]);

        $content = $this->resolveContent($dc, ['custom' => 'product.customField'], $this->resolver);

        self::assertArrayHasKey('image', $content);
        self::assertArrayHasKey('shortDescription', $content);

        $shortDescription = $content['shortDescription'];
        self::assertInstanceOf(ContentView::class, $shortDescription);
        self::assertSame('<p>hi</p>', $shortDescription->getContent());
    }

    /** A project whose template drops them resolves without them rather than failing. */
    public function testDefaultDetailsFieldsTheTemplateDoesNotDeclareAreSkipped(): void
    {
        $this->givenFormMetadata(['details/customField' => 'text_line']);

        $dc = $this->makeDimensionContent(['customField' => 'x']);

        $content = $this->resolveContent($dc, ['custom' => 'product.customField'], $this->resolver);

        self::assertArrayNotHasKey('image', $content);
        self::assertArrayNotHasKey('shortDescription', $content);
    }

    public function testResolvesBucketFieldByItsXmlType(): void
    {
        $this->givenFormMetadata(['details/shortDescription' => 'text_editor']);

        $dc = $this->makeDimensionContent(['shortDescription' => '<p>hi</p>']);

        self::assertSame('<p>hi</p>', $this->contentViewAt($dc, 'shortDescription')->getContent());
    }

    public function testProjectDetailsFieldOverridesCollidingEntityField(): void
    {
        // a project's details/<field> overrides a colliding entity-field name
        $this->givenFormMetadata(['details/status' => 'text_line']);

        $dc = $this->makeDimensionContent(['status' => 'from-details']);
        $dc->setStatus('available');

        self::assertSame('from-details', $this->contentViewAt($dc, 'status')->getContent());
    }

    public function testResolvesImageThroughSingleMediaSelectionPropertyResolver(): void
    {
        $this->givenFormMetadata(['details/image' => 'single_media_selection']);

        // {"id": 5} stored verbatim reaches the resolver as the array it expects
        $dc = $this->makeDimensionContent(['image' => ['id' => 5]]);

        $resolvable = $this->contentViewAt($dc, 'image')->getContent();

        self::assertInstanceOf(ResolvableResource::class, $resolvable);
        self::assertSame(5, $resolvable->getId());
        self::assertSame(MediaResourceLoader::getKey(), $resolvable->getResourceLoaderKey());
        self::assertSame(MediaInterface::RESOURCE_KEY, $resolvable->getResourceKey());
        self::assertSame(-50, $resolvable->getPriority());
    }

    public function testResolvesEmptyImage(): void
    {
        $this->givenFormMetadata(['details/image' => 'single_media_selection']);

        $imageView = $this->contentViewAt($this->makeDimensionContent(), 'image');

        self::assertNull($imageView->getContent());
        self::assertNull($imageView->getView()['id']);
    }

    public function testResolvesDocumentsOfTheProductThroughMediaSelectionPropertyResolver(): void
    {
        $dc = $this->makeDimensionContent();
        $dc->getResource()->addMedia($this->media(9));
        $dc->getResource()->addMedia($this->media(7));

        $resolvables = $this->contentViewAt($dc, 'documents')->getContent();
        self::assertIsArray($resolvables);
        self::assertCount(2, $resolvables);

        $first = $resolvables[0];
        $second = $resolvables[1];
        self::assertInstanceOf(ResolvableResource::class, $first);
        self::assertInstanceOf(ResolvableResource::class, $second);

        self::assertSame(7, $first->getId());
        self::assertSame(9, $second->getId());
        self::assertSame(MediaResourceLoader::getKey(), $first->getResourceLoaderKey());
        self::assertSame(MediaInterface::RESOURCE_KEY, $first->getResourceKey());
    }

    public function testResolvesEmptyDocuments(): void
    {
        $documentsView = $this->contentViewAt($this->makeDimensionContent(), 'documents');

        self::assertSame([], $documentsView->getContent());
    }

    public function testDocumentsAreOnlyResolvedWhenRequested(): void
    {
        $dc = $this->makeDimensionContent();
        $dc->getResource()->addMedia($this->media(7));

        $content = $this->resolver->resolve($dc, ['title' => 'title']);

        self::assertInstanceOf(ContentView::class, $content);
        self::assertIsArray($content->getContent());
        self::assertArrayNotHasKey('documents', $content->getContent());
    }

    public function testDocumentsInTheDetailsDataAreNotResolved(): void
    {
        $dc = $this->makeDimensionContent(['documents' => ['ids' => [5]]]);

        self::assertSame([], $this->contentViewAt($dc, 'documents')->getContent());
    }

    public function testResolvesProjectDefinedBucketField(): void
    {
        $this->givenFormMetadata(['details/datasheet' => 'single_media_selection']);

        $dc = $this->makeDimensionContent(['datasheet' => ['id' => 77]]);

        $resolvable = $this->contentViewAt($dc, 'datasheet')->getContent();

        self::assertInstanceOf(ResolvableResource::class, $resolvable);
        self::assertSame(77, $resolvable->getId());
    }

    public function testIgnoresFormPropertiesOutsideTheDetailsBucket(): void
    {
        $this->givenFormMetadata([
            'title' => 'text_line',
            'details' => 'text_line',
            'details/shortDescription' => 'text_editor',
        ]);

        $dimensionContent = $this->makeDimensionContent(['shortDescription' => '<p>hi</p>']);
        $dimensionContent->setTitle('NC3FXX');

        $content = $this->resolveProduct($dimensionContent);

        self::assertArrayHasKey('shortDescription', $content);
        self::assertArrayNotHasKey('details', $content);
        self::assertInstanceOf(ContentView::class, $content['title']);
        self::assertSame('NC3FXX', $content['title']->getContent(), 'the title is the entity field, not the form property');
    }

    public function testResolvesWithoutDetailsWhenFormMetadataIsMissing(): void
    {
        // no givenFormMetadata() — the loader returns null for an unknown form
        $dc = $this->makeDimensionContent(['shortDescription' => '<p>hi</p>']);
        $dc->setCode('SKU-1');

        $content = $this->resolveProduct($dc);

        self::assertArrayNotHasKey('shortDescription', $content);
        self::assertArrayHasKey('code', $content);
    }
}
