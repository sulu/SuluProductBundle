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

use Sulu\Component\Rest\Exception\EntityNotFoundException;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilder;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilderFactoryInterface;
use Sulu\Component\Rest\ListBuilder\Doctrine\FieldDescriptor\DoctrineFieldDescriptorInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Rest\ListBuilder\PaginatedRepresentation;
use Sulu\Component\Rest\RestHelperInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Component\Security\SecuredControllerInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Exception\UnavailableContentTransitionException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Messenger\Infrastructure\Symfony\Messenger\FlushMiddleware\EnableFlushStamp;
use Sulu\Product\Application\Attribute\AttributeValueConverterInterface;
use Sulu\Product\Application\Message\ApplyWorkflowTransitionProductMessage;
use Sulu\Product\Application\Message\CreateProductMessage;
use Sulu\Product\Application\Message\ModifyProductMediasMessage;
use Sulu\Product\Application\Message\ModifyProductMessage;
use Sulu\Product\Application\Message\RemoveProductMessage;
use Sulu\Product\Domain\Exception\ProductMediaNotFoundException;
use Sulu\Product\Domain\Exception\ProductNotFoundException;
use Sulu\Product\Domain\Exception\RequiredProductAttributeMissingException;
use Sulu\Product\Domain\Model\ProductFamilyInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\ProductAttributeValueRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductFamilyRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Domain\Value\ProductFamilyAttributeModeEnum;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeFieldFactory;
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
 * Admin CRUD for variants (children with `parent` set) of a product.
 *
 * @internal
 *
 * @phpstan-import-type CreateProductMessageData from CreateProductMessage
 * @phpstan-import-type ModifyProductMessageData from ModifyProductMessage
 */
final class ProductVariantController implements SecuredControllerInterface
{
    use HandleTrait;

    /**
     * The default of `{parentId}` in the routes of a single variant, for a request that knows only the variant.
     */
    private const NO_PARENT = '-';

    private const SAVE_ACTIONS = [
        'draft',
        WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW,
        WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW_DRAFT,
    ];

    private const TRIGGER_ACTIONS = [
        WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_REMOVE_DRAFT,
        WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW,
        WorkflowInterface::WORKFLOW_TRANSITION_REQUEST_FOR_REVIEW_DRAFT,
        WorkflowInterface::WORKFLOW_TRANSITION_CANCEL_REVIEW,
        WorkflowInterface::WORKFLOW_TRANSITION_CANCEL_REVIEW_DRAFT,
        WorkflowInterface::WORKFLOW_TRANSITION_REJECT,
        WorkflowInterface::WORKFLOW_TRANSITION_REJECT_DRAFT,
    ];

    /**
     * The content workflow guards publish itself, because an approved request stands in for the live permission there.
     */
    private const LIVE_TRIGGER_ACTIONS = [
        WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_REMOVE_DRAFT,
    ];

    public function __construct(
        private ProductRepositoryInterface $productRepository,
        MessageBusInterface $messageBus,
        private NormalizerInterface $normalizer,
        private ContentManagerInterface $contentManager,
        private ProductFamilyRepositoryInterface $productFamilyRepository,
        private FieldDescriptorFactoryInterface $fieldDescriptorFactory,
        private DoctrineListBuilderFactoryInterface $listBuilderFactory,
        private RestHelperInterface $restHelper,
        private ProductAttributeValueRepositoryInterface $productAttributeValueRepository,
        private AttributeValueConverterInterface $attributeValueConverter,
        private SecurityCheckerInterface $securityChecker,
    ) {
        $this->messageBus = $messageBus;
    }

    public function cgetAction(Request $request, string $parentId): Response
    {
        $locale = $this->getLocale($request);

        /** @var DoctrineFieldDescriptorInterface[] $fieldDescriptors */
        $fieldDescriptors = $this->fieldDescriptorFactory->getFieldDescriptors(ProductInterface::LIST_KEY_VARIANTS);

        /** @var DoctrineListBuilder $listBuilder */
        $listBuilder = $this->listBuilderFactory->create(ProductInterface::class);
        $listBuilder->setIdField($fieldDescriptors['id']);
        $this->restHelper->initializeListBuilder($listBuilder, $fieldDescriptors);
        // the publish and ghost indicators are rendered from these, whether or not the list requests them
        $listBuilder->addSelectField($fieldDescriptors['published']);
        $listBuilder->addSelectField($fieldDescriptors['publishedState']);
        $listBuilder->addSelectField($fieldDescriptors['workflowPlace']);
        $listBuilder->addSelectField($fieldDescriptors['ghostLocale']);
        $listBuilder->setParameter('locale', $locale);
        $listBuilder->where($fieldDescriptors['parent'], $parentId);

        if (null === $request->query->get('sortBy')) {
            $listBuilder->sort($fieldDescriptors['position']);
            $listBuilder->sort($fieldDescriptors['id']);
        }

        $listRepresentation = new PaginatedRepresentation(
            $listBuilder->execute(),
            ProductInterface::LIST_KEY_VARIANTS,
            (int) $listBuilder->getCurrentPage(),
            (int) $listBuilder->getLimit(),
            $listBuilder->count(),
        );

        /** @var array{_embedded: array{product_variants: array<int, array<string, mixed>>}} $list */
        $list = $listRepresentation->toArray();
        foreach ($list['_embedded'][ProductInterface::LIST_KEY_VARIANTS] as &$item) {
            // the admin expects a boolean, the list builder returns the raw workflow place
            $item['publishedState'] = WorkflowInterface::WORKFLOW_PLACE_PUBLISHED === ($item['publishedState'] ?? null);
        }

        return new JsonResponse($this->normalizer->normalize($list, 'json'));
    }

    public function getAction(Request $request, string $parentId, string $id): Response
    {
        return $this->renderVariant($request, $parentId, $id);
    }

    /**
     * @param ProductFamilyInterface|null $family the parent's family when the caller already loaded it
     */
    private function renderVariant(Request $request, string $parentId, string $id, ?ProductFamilyInterface $family = null): Response
    {
        $locale = $this->getLocale($request);
        $dimensionAttributes = [
            'locale' => $locale,
            'stage' => DimensionContentInterface::STAGE_DRAFT,
        ];

        try {
            $variant = $this->productRepository->getOneBy(
                ['uuid' => $id],
                [
                    ProductRepositoryInterface::SELECT_PRODUCT_CONTENT => [
                        'dimensionAttributes' => $dimensionAttributes,
                        'selects' => [DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true],
                    ],
                ],
            );
        } catch (ProductNotFoundException $e) {
            $exception = new EntityNotFoundException($e->getModel(), $id, $e);

            return new JsonResponse($exception->toArray(), 404);
        }

        // The resource tabs of the Documents tab load the variant without its parent, see `defaults` of the route.
        if (self::NO_PARENT === $parentId) {
            $parentId = $variant->getParent()?->getUuid() ?? $parentId;
        }

        if ($parentId !== $variant->getParent()?->getUuid()) {
            $exception = new EntityNotFoundException(ProductInterface::class, $id);

            return new JsonResponse($exception->toArray(), 404);
        }

        try {
            $dimensionContent = $this->contentManager->resolve($variant, $dimensionAttributes);
        } catch (ContentNotFoundException) {
            return new JsonResponse(['template' => ProductInterface::TEMPLATE_TYPE]);
        }

        $normalizedContent = $this->contentManager->normalize($dimensionContent);

        /** @var array<string, mixed> $data */
        $data = $this->normalizer->normalize(
            $normalizedContent,
            'json',
            ['sulu_admin' => true, 'sulu_admin_product' => true, 'sulu_admin_product_content' => true],
        );

        return new JsonResponse($this->applyInheritedAttributes(
            $data,
            $parentId,
            $family ?? $this->findFamily($parentId),
            $locale,
        ));
    }

    public function postAction(Request $request, string $parentId): Response
    {
        $parent = $this->getParentOrFail($parentId);

        if (!$parent->isType(ProductInterface::TYPE_PRODUCT_WITH_VARIANTS)) {
            return new JsonResponse([
                'detail' => \sprintf('Product "%s" cannot have variants.', $parentId),
            ], 409);
        }

        $action = $this->getSaveAction($request);
        $refusal = $this->refuseSaveAction($request, $action, $parentId);
        if (null !== $refusal) {
            return $refusal;
        }

        $family = $this->resolveFamily($parent);

        /** @var CreateProductMessageData $data */
        $data = $this->buildData($request, $parentId, $family);

        $message = new CreateProductMessage($data);

        try {
            /** @var ProductInterface $variant */
            $variant = $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } catch (RequiredProductAttributeMissingException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['detail' => 'Invalid attribute value provided.'], 400);
        }

        return $this->applySaveAction($request, $action, $variant->getUuid())
            ?? $this->renderVariant($request, $parentId, $variant->getUuid(), $family)->setStatusCode(201);
    }

    public function putAction(Request $request, string $parentId, string $id): Response
    {
        $parent = $this->getParentOrFail($parentId);
        $this->assertVariantOwnedByParent($parentId, $id);

        $action = $this->getSaveAction($request);
        $refusal = $this->refuseSaveAction($request, $action, $parentId);
        if (null !== $refusal) {
            return $refusal;
        }

        $family = $this->resolveFamily($parent);

        /** @var ModifyProductMessageData $data */
        $data = $this->buildData($request, $parentId, $family);

        $message = new ModifyProductMessage(['uuid' => $id], $data);

        try {
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } catch (RequiredProductAttributeMissingException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['detail' => 'Invalid attribute value provided.'], 400);
        }

        return $this->applySaveAction($request, $action, $id)
            ?? $this->renderVariant($request, $parentId, $id, $family);
    }

    /**
     * Replaces the documents of the variant with `medias`, like the patch of a product. The admin sends no parent
     * for it, so `parentId` is not checked.
     */
    public function patchAction(Request $request, string $parentId, string $id): Response
    {
        $mediaIds = $request->request->all()['medias'] ?? [];

        if (!\is_array($mediaIds)) {
            return new JsonResponse(['detail' => 'The "medias" must be a list of media ids.'], 400);
        }

        try {
            $variant = $this->productRepository->getOneBy(['uuid' => $id]);
        } catch (ProductNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        }

        if (!$variant->isType(ProductInterface::TYPE_VARIANT)) {
            throw new NotFoundHttpException(\sprintf('"%s" is not a variant.', $id));
        }

        try {
            $this->handle(new Envelope(new ModifyProductMediasMessage($id, $mediaIds), [new EnableFlushStamp()]));
        } catch (ProductMediaNotFoundException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 404);
        } catch (InvalidArgumentException) {
            return new JsonResponse(['detail' => 'The "medias" must be a list of media ids.'], 400);
        }

        return new JsonResponse(['id' => $id, 'medias' => $variant->getMediaIds()]);
    }

    public function deleteAction(Request $request, string $parentId, string $id): Response
    {
        $this->assertVariantOwnedByParent($parentId, $id);

        $locale = $this->getLocale($request);

        $message = new RemoveProductMessage(['uuid' => $id], $locale);
        $this->handle(new Envelope($message, [new EnableFlushStamp()]));

        return new Response('', 204);
    }

    /**
     * Applies a workflow transition to a single variant; its parent is never touched.
     */
    public function postTriggerAction(Request $request, string $parentId, string $id): Response
    {
        $this->assertVariantOwnedByParent($parentId, $id);

        $action = $request->query->getString('action');
        if (!\in_array($action, self::TRIGGER_ACTIONS, true)) {
            return $this->unsupportedAction($action, self::TRIGGER_ACTIONS);
        }

        if (\in_array($action, self::LIVE_TRIGGER_ACTIONS, true)) {
            $this->checkLivePermission($request);
        }

        return $this->applyTransition($request, $id, $action) ?? $this->getAction($request, $parentId, $id);
    }

    public function getSecurityContext(): string
    {
        return ProductAdmin::SECURITY_CONTEXT;
    }

    public function getLocale(Request $request): string
    {
        return $request->query->getString('locale', $request->getLocale());
    }

    private function checkLivePermission(Request $request): void
    {
        $this->securityChecker->checkPermission(
            new SecurityCondition(ProductAdmin::SECURITY_CONTEXT, $this->getLocale($request)),
            PermissionTypes::LIVE,
        );
    }

    private function getSaveAction(Request $request): string
    {
        return $request->query->getString('action') ?: 'draft';
    }

    /**
     * Answers before anything is written, so a retry of a refused save creates nothing twice. A request for
     * review can only be refused after the save.
     */
    private function refuseSaveAction(Request $request, string $action, string $parentId): ?Response
    {
        if (!\in_array($action, self::SAVE_ACTIONS, true)) {
            return $this->unsupportedAction($action, self::SAVE_ACTIONS);
        }

        if (WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH !== $action) {
            return null;
        }

        $this->checkLivePermission($request);

        $locale = $this->getLocale($request);
        $publishedParents = $this->productRepository->countBy([
            'uuid' => $parentId,
            'locale' => $locale,
            'stage' => DimensionContentInterface::STAGE_LIVE,
        ]);

        if (0 === $publishedParents) {
            return new JsonResponse([
                'detail' => \sprintf('A variant can only be published while its product is published in locale "%s".', $locale),
            ], 409);
        }

        return null;
    }

    private function applySaveAction(Request $request, string $action, string $id): ?Response
    {
        if ('draft' === $action) {
            return null;
        }

        return $this->applyTransition($request, $id, $action);
    }

    private function applyTransition(Request $request, string $id, string $transition): ?Response
    {
        $message = new ApplyWorkflowTransitionProductMessage(['uuid' => $id], $this->getLocale($request), $transition);

        try {
            $this->handle(new Envelope($message, [new EnableFlushStamp()]));
        } catch (UnavailableContentTransitionException|ContentNotFoundException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], 409);
        }

        return null;
    }

    /**
     * @param string[] $supportedActions
     */
    private function unsupportedAction(string $action, array $supportedActions): Response
    {
        return new JsonResponse([
            'detail' => \sprintf('Unsupported action "%s", expected one of "%s".', $action, \implode('", "', $supportedActions)),
        ], 400);
    }

    private function getParentOrFail(string $parentId): ProductInterface
    {
        try {
            return $this->productRepository->getOneBy(['uuid' => $parentId]);
        } catch (ProductNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        }
    }

    /**
     * 404s a `{parentId}`/`{id}` pair for two unrelated products instead of silently acting on
     * a variant of a different parent.
     */
    private function assertVariantOwnedByParent(string $parentId, string $id): ProductInterface
    {
        try {
            $variant = $this->productRepository->getOneBy(['uuid' => $id]);
        } catch (ProductNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        }

        if ($parentId !== $variant->getParent()?->getUuid()) {
            throw new NotFoundHttpException(\sprintf(
                'Variant "%s" does not belong to parent "%s".',
                $id,
                $parentId,
            ));
        }

        return $variant;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildData(Request $request, string $parentId, ProductFamilyInterface $family): array
    {
        $requestData = $request->request->all();

        $data = \array_replace(
            $requestData,
            [
                'locale' => $this->getLocale($request),
                'type' => ProductInterface::TYPE_VARIANT,
                'parent' => $parentId,
                'productFamily' => $family->getUuid(),
            ],
        );

        // `attributes` is always sent: the mapper skips an absent key, which would let an
        // untouched required axis attribute through.
        $attributes = $data['attributes'] ?? [];
        /** @var array<string, mixed> $attributes */
        $attributes = \is_array($attributes) ? $attributes : [];
        $data['attributes'] = $this->stripInheritedAttributes($family, $attributes);

        return $data;
    }

    /**
     * An overridable attribute the variant has no value for shows the parent's value, and every
     * overridable attribute carries an override flag the admin renders as a toggle; saving reads
     * the flag back, see {@see self::stripInheritedAttributes()}.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function applyInheritedAttributes(array $data, string $parentId, ?ProductFamilyInterface $family, string $locale): array
    {
        if (null === $family) {
            return $data;
        }

        $attributes = \is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
        $inherited = [];
        $overridable = false;

        foreach ($family->getFamilyAttributes() as $familyAttribute) {
            if (ProductFamilyAttributeModeEnum::OVERRIDABLE !== $familyAttribute->getMode()) {
                continue;
            }

            $overridable = true;
            $uuid = $familyAttribute->getAttribute()->getUuid();
            $own = $attributes[$uuid] ?? null;
            $overridden = null !== $own && '' !== $own && [] !== $own;
            $attributes[AttributeFieldFactory::overrideKey($uuid)] = $overridden;

            if (!$overridden) {
                $inherited[] = $uuid;
            }
        }

        if (!$overridable) {
            return $data;
        }

        if ([] !== $inherited) {
            $attributes = \array_replace($attributes, $this->loadParentValues($parentId, $inherited, $locale));
        }

        $data['attributes'] = $attributes;

        return $data;
    }

    /**
     * The parent's draft values of the given attributes in one query, wire-formatted like the
     * normalizer does; a localized value wins over an unlocalized one.
     *
     * @param list<string> $attributeUuids
     *
     * @return array<string, mixed> attribute uuid => value
     */
    private function loadParentValues(string $parentId, array $attributeUuids, string $locale): array
    {
        $values = $this->productAttributeValueRepository->findBy([
            'product' => $parentId,
            'attributeUuids' => $attributeUuids,
            'stage' => DimensionContentInterface::STAGE_DRAFT,
            'locale' => $locale,
        ]);

        $unlocalized = [];
        $localized = [];
        foreach ($values as $value) {
            $uuid = $value->getAttribute()->getUuid();
            if (null === $value->getProductDimensionContent()->getLocale()) {
                $unlocalized[$uuid][] = $value;
            } else {
                $localized[$uuid][] = $value;
            }
        }

        $wireValues = [];
        foreach ([$unlocalized, $localized] as $rowsByAttribute) {
            foreach ($rowsByAttribute as $uuid => $rows) {
                $wireValue = $this->attributeValueConverter->normalize($rows[0]->getAttribute(), $rows);
                if (null !== $wireValue) {
                    $wireValues[$uuid] = $wireValue;
                }
            }
        }

        return $wireValues;
    }

    private function resolveFamily(ProductInterface $parent): ProductFamilyInterface
    {
        $family = $this->findFamily($parent->getUuid());

        if (null === $family) {
            throw new \RuntimeException(\sprintf(
                'Parent product "%s" has no product family assigned; a variant cannot be created or modified without one.',
                $parent->getUuid(),
            ));
        }

        return $family;
    }

    private function findFamily(string $parentId): ?ProductFamilyInterface
    {
        return $this->productFamilyRepository->findOneBy(
            ['productUuid' => $parentId],
            [ProductFamilyRepositoryInterface::SELECT_FAMILY_ATTRIBUTES => true],
        );
    }

    /**
     * Only per-variant axis values may be persisted on the variant's own dimension content;
     * shared/inherited attribute values are stripped even if a client submits them directly.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function stripInheritedAttributes(ProductFamilyInterface $family, array $attributes): array
    {
        foreach ($family->getFamilyAttributes() as $familyAttribute) {
            $uuid = $familyAttribute->getAttribute()->getUuid();

            if (ProductFamilyAttributeModeEnum::SHARED === $familyAttribute->getMode()) {
                unset($attributes[$uuid]);
            }

            // A submitted flag decides: off clears the override (an empty value deletes it), on keeps the value.
            $flagKey = AttributeFieldFactory::overrideKey($uuid);
            if (ProductFamilyAttributeModeEnum::OVERRIDABLE === $familyAttribute->getMode()
                && \array_key_exists($flagKey, $attributes)
                && !$attributes[$flagKey]
            ) {
                $attributes[$uuid] = null;
            }
            unset($attributes[$flagKey]);
        }

        return $attributes;
    }
}
