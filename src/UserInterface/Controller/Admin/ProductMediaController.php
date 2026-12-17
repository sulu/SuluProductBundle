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

use Sulu\Bundle\MediaBundle\Media\ListBuilderFactory\MediaListBuilderFactory;
use Sulu\Bundle\MediaBundle\Media\ListRepresentationFactory\MediaListRepresentationFactory;
use Sulu\Component\Rest\Exception\EntityNotFoundException;
use Sulu\Component\Rest\ListBuilder\Doctrine\FieldDescriptor\DoctrineFieldDescriptor;
use Sulu\Component\Rest\ListBuilder\Doctrine\FieldDescriptor\DoctrineJoinDescriptor;
use Sulu\Component\Rest\ListBuilder\FieldDescriptorInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Security\Authentication\UserInterface;
use Sulu\Component\Security\SecuredControllerInterface;
use Sulu\Content\Domain\Model\DimensionContentCollection;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Messenger\Infrastructure\Symfony\Messenger\FlushMiddleware\EnableFlushStamp;
use Sulu\Product\Application\Message\ModifyProductDocumentsMessage;
use Sulu\Product\Domain\Exception\ProductNotFoundException;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The draft documents of a product, listed on its Documents tab. The product is passed as `contactId` because the
 * `sulu_contact.add_media` and `sulu_contact.delete_media` toolbar actions of the contact bundle read that list option.
 *
 * @internal
 */
final class ProductMediaController implements SecuredControllerInterface
{
    private const MEDIA_ENTITY_KEY = 'product_media';

    private const DOCUMENTS_DIMENSION = ['locale' => null, 'stage' => DimensionContentInterface::STAGE_DRAFT];

    /**
     * @param class-string $productClass
     * @param class-string $dimensionContentClass
     * @param class-string $mediaClass
     */
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private MessageBusInterface $messageBus,
        private TokenStorageInterface $tokenStorage,
        private MediaListBuilderFactory $mediaListBuilderFactory,
        private MediaListRepresentationFactory $mediaListRepresentationFactory,
        private FieldDescriptorFactoryInterface $fieldDescriptorFactory,
        private string $productClass,
        private string $dimensionContentClass,
        private string $mediaClass,
    ) {
    }

    public function cgetAction(Request $request): Response
    {
        $productUuid = (string) $request->query->get('contactId', '');

        try {
            $this->productRepository->getOneBy(['uuid' => $productUuid]);
        } catch (ProductNotFoundException $e) {
            $exception = new EntityNotFoundException($e->getModel(), $productUuid, $e);

            return new JsonResponse($exception->toArray(), 404);
        }

        /** @var UserInterface $user */
        $user = $this->tokenStorage->getToken()?->getUser();

        $fieldDescriptors = $this->fieldDescriptorFactory->getFieldDescriptors('media');
        $fieldDescriptors['contactId'] = new DoctrineFieldDescriptor(
            'uuid',
            'contactId',
            $this->productClass,
            null,
            [
                $this->productClass => new DoctrineJoinDescriptor(
                    $this->productClass,
                    $this->productClass,
                    $this->productClass . '.uuid = :contactId',
                ),
                $this->dimensionContentClass => new DoctrineJoinDescriptor(
                    $this->dimensionContentClass,
                    $this->productClass . '.dimensionContents',
                    $this->dimensionContentClass . '.locale IS NULL AND ' . $this->dimensionContentClass . '.stage = :stage AND '
                    . $this->dimensionContentClass . '.version = :version',
                ),
                self::MEDIA_ENTITY_KEY => new DoctrineJoinDescriptor(
                    self::MEDIA_ENTITY_KEY,
                    $this->dimensionContentClass . '.documents',
                    self::MEDIA_ENTITY_KEY . '.id = ' . $this->mediaClass . '.id',
                    DoctrineJoinDescriptor::JOIN_METHOD_INNER,
                ),
            ],
            FieldDescriptorInterface::VISIBILITY_NEVER,
            FieldDescriptorInterface::SEARCHABILITY_NEVER,
        );

        $listBuilder = $this->mediaListBuilderFactory->getListBuilder(
            $fieldDescriptors,
            $user,
            [],
            !$request->query->get('sortBy'),
            null,
        );
        $listBuilder->setParameter('contactId', $productUuid);
        $listBuilder->setParameter('stage', DimensionContentInterface::STAGE_DRAFT);
        $listBuilder->setParameter('version', DimensionContentInterface::CURRENT_VERSION);
        $listBuilder->where($fieldDescriptors['contactId'], $productUuid);

        $listRepresentation = $this->mediaListRepresentationFactory->getListRepresentation(
            $listBuilder,
            $user->getLocale(),
            self::MEDIA_ENTITY_KEY,
            'sulu_product.get_product_medias',
            $request->query->all(),
        );

        return new JsonResponse($listRepresentation->toArray());
    }

    public function deleteAction(Request $request, int $id): Response
    {
        $productUuid = (string) $request->query->get('contactId', '');

        try {
            $product = $this->productRepository->getOneBy(['uuid' => $productUuid], [
                ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => ['selects' => [], 'dimensionAttributes' => self::DOCUMENTS_DIMENSION],
            ]);
        } catch (ProductNotFoundException $e) {
            $exception = new EntityNotFoundException($e->getModel(), $productUuid, $e);

            return new JsonResponse($exception->toArray(), 404);
        }

        $dimensionContent = (new DimensionContentCollection($product->getDimensionContents(), [], ProductDimensionContent::class))
            ->getDimensionContent(self::DOCUMENTS_DIMENSION);
        $currentMediaIds = $dimensionContent instanceof ProductDimensionContentInterface ? $dimensionContent->getDocumentIds() : [];
        $mediaIds = \array_values(\array_diff($currentMediaIds, [$id]));

        if (\count($mediaIds) === \count($currentMediaIds)) {
            $exception = new EntityNotFoundException($this->mediaClass, $id);

            return new JsonResponse($exception->toArray(), 404);
        }

        $this->messageBus->dispatch(
            new Envelope(new ModifyProductDocumentsMessage($productUuid, $mediaIds), [new EnableFlushStamp()]),
        );

        return new Response('', 204);
    }

    public function getSecurityContext(): string
    {
        return ProductAdmin::SECURITY_CONTEXT;
    }

    public function getLocale(Request $request): string
    {
        return $request->query->getString('locale', $request->getLocale());
    }
}
