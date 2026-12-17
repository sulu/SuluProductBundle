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

namespace Sulu\Product\UserInterface\Controller\Admin;

use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Component\Rest\Exception\EntityNotFoundException;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilder;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilderFactoryInterface;
use Sulu\Component\Rest\ListBuilder\Doctrine\FieldDescriptor\DoctrineFieldDescriptorInterface;
use Sulu\Component\Rest\ListBuilder\ListBuilderInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Rest\ListBuilder\PaginatedRepresentation;
use Sulu\Component\Rest\RestHelperInterface;
use Sulu\Component\Security\SecuredControllerInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Model\DimensionContentCollection;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Messenger\Infrastructure\Symfony\Messenger\FlushMiddleware\EnableFlushStamp;
use Sulu\Product\Application\Message\ApplyWorkflowTransitionProductMessage;
use Sulu\Product\Application\Message\CopyLocaleProductMessage;
use Sulu\Product\Application\Message\CreateProductMessage;
use Sulu\Product\Application\Message\ModifyProductDocumentsMessage;
use Sulu\Product\Application\Message\ModifyProductMessage;
use Sulu\Product\Application\Message\RemoveProductMessage;
use Sulu\Product\Application\Message\RemoveProductTranslationMessage;
use Sulu\Product\Application\Message\RestoreProductVersionMessage;
use Sulu\Product\Domain\Exception\ProductNotFoundException;
use Sulu\Product\Domain\Exception\RequiredProductAttributeMissingException;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Webmozart\Assert\InvalidArgumentException;

/**
 * @internal
 *
 * @phpstan-import-type CreateProductMessageData from CreateProductMessage
 * @phpstan-import-type ModifyProductMessageData from ModifyProductMessage
 */
final class ProductController implements SecuredControllerInterface
{
    use HandleTrait;

    public function __construct(
        private ProductRepositoryInterface $productRepository,
        MessageBusInterface $messageBus,
        private NormalizerInterface $normalizer,
        private ContentManagerInterface $contentManager,
        private FieldDescriptorFactoryInterface $fieldDescriptorFactory,
        private DoctrineListBuilderFactoryInterface $listBuilderFactory,
        private RestHelperInterface $restHelper,
    ) {
        $this->messageBus = $messageBus;
    }

    /**
     * Lists every product with a route in the requested locale, which is what a product selection offers.
     * The admin product list passes `excludeVariants` instead: all products except variants, which are
     * edited through their parent's variants tab.
     */
    public function cgetAction(Request $request): Response
    {
        /** @var array<string, DoctrineFieldDescriptorInterface> $fieldDescriptors */
        $fieldDescriptors = $this->fieldDescriptorFactory->getFieldDescriptors(ProductInterface::LIST_KEY);

        /** @var DoctrineListBuilder $listBuilder */
        $listBuilder = $this->listBuilderFactory->create(ProductInterface::class);
        $listBuilder->setIdField($fieldDescriptors['id']);
        $this->restHelper->initializeListBuilder($listBuilder, $fieldDescriptors);
        // the publish indicator is rendered from these two, whether or not the list requests them
        $listBuilder->addSelectField($fieldDescriptors['published']);
        $listBuilder->addSelectField($fieldDescriptors['publishedState']);
        $listBuilder->setParameter('locale', $this->getLocale($request));

        if ($request->query->getBoolean('excludeVariants')) {
            $listBuilder->where(
                $fieldDescriptors['type'],
                ProductInterface::TYPE_VARIANT,
                ListBuilderInterface::WHERE_COMPARATOR_UNEQUAL,
            );
        } else {
            $listBuilder->where($fieldDescriptors['url'], null, ListBuilderInterface::WHERE_COMPARATOR_UNEQUAL);
        }

        $listRepresentation = new PaginatedRepresentation(
            $listBuilder->execute(),
            ProductInterface::RESOURCE_KEY,
            (int) $listBuilder->getCurrentPage(),
            (int) $listBuilder->getLimit(),
            $listBuilder->count(),
        );

        /** @var array{_embedded: array{products: array<int, array<string, mixed>>}} $list */
        $list = $listRepresentation->toArray();
        foreach ($list['_embedded'][ProductInterface::RESOURCE_KEY] as &$item) {
            // the admin expects a boolean, the list builder returns the raw workflow place
            $item['publishedState'] = WorkflowInterface::WORKFLOW_PLACE_PUBLISHED === ($item['publishedState'] ?? null);
        }

        return new JsonResponse($this->normalizer->normalize(
            $list,
            'json',
        ));
    }

    public function getAction(Request $request, string $id): Response
    {
        $locale = $this->getLocale($request);
        $dimensionAttributes = [
            'locale' => $locale,
            'stage' => DimensionContentInterface::STAGE_DRAFT,
        ];

        try {
            $product = $this->productRepository->getOneBy(
                ['uuid' => $id],
                [
                    ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                        'dimensionAttributes' => $dimensionAttributes,
                        'selects' => [DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true],
                    ],
                    ProductRepositoryInterface::SELECT_PRODUCT_FAMILY => true,
                ],
            );
        } catch (ProductNotFoundException $e) {
            $exception = new EntityNotFoundException($e->getModel(), $id, $e);

            return new JsonResponse($exception->toArray(), 404);
        }

        try {
            $dimensionContent = $this->contentManager->resolve($product, $dimensionAttributes);
        } catch (ContentNotFoundException) {
            // the documents belong to no locale, and the Documents tab adds to them
            $unlocalizedDraft = (new DimensionContentCollection($product->getDimensionContents(), [], ProductDimensionContent::class))
                ->getDimensionContent(['locale' => null, 'stage' => DimensionContentInterface::STAGE_DRAFT]);

            return new JsonResponse([
                'template' => ProductInterface::TEMPLATE_TYPE,
                'medias' => $unlocalizedDraft instanceof ProductDimensionContentInterface ? $unlocalizedDraft->getDocumentIds() : [],
            ]);
        }

        $normalizedContent = $this->contentManager->normalize($dimensionContent);

        return new JsonResponse($this->normalizer->normalize(
            $normalizedContent,
            'json',
            ['sulu_admin' => true, 'sulu_admin_product' => true, 'sulu_admin_product_content' => true],
        ));
    }

    public function postAction(Request $request): Response
    {
        $submitted = $request->request->all();
        $attributes = $submitted['attributes'] ?? [];

        // `attributes` is always sent: the mapper skips an absent key, which would let an
        // untouched required attribute through.
        /** @var CreateProductMessageData $data */
        $data = \array_replace(
            $submitted,
            [
                'attributes' => \is_array($attributes) ? $attributes : [],
                'locale' => $this->getLocale($request),
            ],
        );

        $message = new CreateProductMessage($data);

        try {
            /** @var ProductInterface $product */
            $product = $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } catch (RequiredProductAttributeMissingException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['detail' => 'Invalid attribute value provided.'], 400);
        }

        $this->handleAction($request, $product->getUuid());

        $response = $this->getAction($request, $product->getUuid());
        $response->setStatusCode(201);

        return $response;
    }

    public function putAction(Request $request, string $id): Response
    {
        $submitted = $request->request->all();
        // The Documents tab sets them, a form still open in another browser tab would bring back its own copy.
        unset($submitted['medias']);

        /** @var ModifyProductMessageData $data */
        $data = \array_replace($submitted, ['locale' => $this->getLocale($request)]);

        $message = new ModifyProductMessage(['uuid' => $id], $data);

        try {
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } catch (ProductNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        } catch (RequiredProductAttributeMissingException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['detail' => 'Invalid attribute value provided.'], 400);
        }

        $this->handleAction($request, $id);

        return $this->getAction($request, $id);
    }

    /**
     * Replaces the draft documents of the product with `medias`, the list of media ids the
     * `sulu_contact.add_media` toolbar action of the Documents tab sends. Publishing takes them live.
     */
    public function patchAction(Request $request, string $id): Response
    {
        $mediaIds = $request->request->all()['medias'] ?? null;

        if (!\is_array($mediaIds)) {
            return new JsonResponse(['detail' => 'The "medias" must be a list of media ids.'], 400);
        }

        try {
            /** @var ProductDimensionContentInterface $dimensionContent */
            $dimensionContent = $this->handle(new Envelope(new ModifyProductDocumentsMessage($id, $mediaIds), [new EnableFlushStamp()]));
        } catch (ProductNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        } catch (MediaNotFoundException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 404);
        } catch (InvalidArgumentException) {
            return new JsonResponse(['detail' => 'The "medias" must be a list of media ids.'], 400);
        }

        return new JsonResponse(['id' => $id, 'medias' => $dimensionContent->getDocumentIds()]);
    }

    public function deleteAction(Request $request, string $id): Response
    {
        $deleteLocale = $request->query->getBoolean('deleteLocale', false);
        $locale = $this->getLocale($request);

        if ($deleteLocale) {
            $message = new RemoveProductTranslationMessage(['uuid' => $id], $locale);
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } else {
            $message = new RemoveProductMessage(['uuid' => $id], $locale);
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        }

        return new Response('', 204);
    }

    public function postTriggerAction(Request $request, string $id): Response
    {
        $this->handleAction($request, $id);

        return $this->getAction($request, $id);
    }

    public function getVersionsAction(Request $request, string $id): JsonResponse
    {
        $locale = $this->getLocale($request);

        /** @var DoctrineFieldDescriptorInterface[] $fieldDescriptors */
        $fieldDescriptors = $this->fieldDescriptorFactory->getFieldDescriptors(ProductInterface::LIST_KEY_VERSIONS);
        /** @var DoctrineListBuilder $listBuilder */
        $listBuilder = $this->listBuilderFactory->create(ProductInterface::class);
        $listBuilder->setParameter('locale', $locale);
        $listBuilder->setParameter('id', $id);
        $listBuilder->setIdField($fieldDescriptors['id']);
        $listBuilder->sort($fieldDescriptors['version'], 'DESC');
        $this->restHelper->initializeListBuilder($listBuilder, $fieldDescriptors);

        $result = $listBuilder->execute();
        $listRepresentation = new PaginatedRepresentation(
            $result,
            ProductInterface::LIST_KEY_VERSIONS,
            (int) $listBuilder->getCurrentPage(),
            (int) $listBuilder->getLimit(),
            $listBuilder->count(),
        );

        return new JsonResponse(
            $this->normalizer->normalize($listRepresentation->toArray(), 'json'),
        );
    }

    public function getSecurityContext(): string
    {
        return ProductAdmin::SECURITY_CONTEXT;
    }

    public function getLocale(Request $request): string
    {
        return $request->query->getString('locale', $request->getLocale());
    }

    private function handleAction(Request $request, string $uuid): void
    {
        $action = $request->query->get('action');

        if (!$action || 'draft' === $action) {
            return;
        }

        if ('copy_locale' === $action) {
            $message = new CopyLocaleProductMessage(
                ['uuid' => $uuid],
                (string) $request->query->get('src'),
                (string) $request->query->get('dest'),
            );
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));

            return;
        }

        if ('restore' === $action) {
            $version = (int) $request->query->get('version');
            if (!$version) {
                throw new \InvalidArgumentException('The "version" query parameter is required for restoring a version.');
            }
            $message = new RestoreProductVersionMessage(
                ['uuid' => $uuid],
                $version,
                $this->getLocale($request),
                $request->query->all(),
            );
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));

            return;
        }

        $message = new ApplyWorkflowTransitionProductMessage(
            ['uuid' => $uuid],
            $this->getLocale($request),
            $action,
        );
        $this->handle(new Envelope($message, [new EnableFlushStamp()]));
    }
}
