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

namespace Sulu\Product\Infrastructure\Symfony\HttpKernel;

use Sulu\Bundle\HttpCacheBundle\ReferenceStore\ReferenceStore;
use Sulu\Bundle\PersistenceBundle\DependencyInjection\PersistenceExtensionTrait;
use Sulu\Bundle\PersistenceBundle\PersistenceBundleTrait;
use Sulu\Content\Infrastructure\Sulu\Preview\ContentObjectProvider;
use Sulu\Mcp\Application\AdminLink\AdminLinkGeneratorInterface;
use Sulu\Mcp\Application\Content\BlockDataValidator;
use Sulu\Mcp\Application\Content\ContentMetadataMapper;
use Sulu\Mcp\Domain\Content\ContentTypeExtensionInterface;
use Sulu\Product\Application\Attribute\AttributeDisplayFormatter;
use Sulu\Product\Application\Attribute\AttributeValueConverter;
use Sulu\Product\Application\Attribute\ProductAttributeValueFormatter;
use Sulu\Product\Application\AttributeType\AttributeTypeInterface;
use Sulu\Product\Application\AttributeType\AttributeTypeRegistry;
use Sulu\Product\Application\AttributeType\BooleanAttributeType;
use Sulu\Product\Application\AttributeType\DateAttributeType;
use Sulu\Product\Application\AttributeType\NumberAttributeType;
use Sulu\Product\Application\AttributeType\NumberRangeAttributeType;
use Sulu\Product\Application\AttributeType\OptionMultiAttributeType;
use Sulu\Product\Application\AttributeType\OptionSingleAttributeType;
use Sulu\Product\Application\AttributeType\TextMultiLineAttributeType;
use Sulu\Product\Application\AttributeType\TextSingleLineAttributeType;
use Sulu\Product\Application\Mapper\AttributeMapper;
use Sulu\Product\Application\Mapper\AttributeMapperInterface;
use Sulu\Product\Application\Mapper\ProductContentMapper;
use Sulu\Product\Application\Mapper\ProductDocumentsMapper;
use Sulu\Product\Application\Mapper\ProductDocumentsMapperInterface;
use Sulu\Product\Application\Mapper\ProductFamilyMapper;
use Sulu\Product\Application\Mapper\ProductFamilyMapperInterface;
use Sulu\Product\Application\Mapper\ProductMapperInterface;
use Sulu\Product\Application\Mapper\ProductParentMapper;
use Sulu\Product\Application\MessageHandler\ApplyWorkflowTransitionProductMessageHandler;
use Sulu\Product\Application\MessageHandler\CopyLocaleProductMessageHandler;
use Sulu\Product\Application\MessageHandler\CreateAttributeGroupMessageHandler;
use Sulu\Product\Application\MessageHandler\CreateAttributeMessageHandler;
use Sulu\Product\Application\MessageHandler\CreateProductFamilyMessageHandler;
use Sulu\Product\Application\MessageHandler\CreateProductMessageHandler;
use Sulu\Product\Application\MessageHandler\ModifyAttributeGroupMessageHandler;
use Sulu\Product\Application\MessageHandler\ModifyAttributeMessageHandler;
use Sulu\Product\Application\MessageHandler\ModifyProductDocumentsMessageHandler;
use Sulu\Product\Application\MessageHandler\ModifyProductFamilyMessageHandler;
use Sulu\Product\Application\MessageHandler\ModifyProductMessageHandler;
use Sulu\Product\Application\MessageHandler\RemoveAttributeGroupMessageHandler;
use Sulu\Product\Application\MessageHandler\RemoveAttributeMessageHandler;
use Sulu\Product\Application\MessageHandler\RemoveProductFamilyMessageHandler;
use Sulu\Product\Application\MessageHandler\RemoveProductMessageHandler;
use Sulu\Product\Application\MessageHandler\RemoveProductTranslationMessageHandler;
use Sulu\Product\Application\MessageHandler\RestoreProductVersionMessageHandler;
use Sulu\Product\Application\Webspace\WebspaceSettingsConfigurationResolver;
use Sulu\Product\Application\Workflow\ProductVariantUnpublisher;
use Sulu\Product\Domain\Association\ProductAssociationTypeRegistry;
use Sulu\Product\Domain\Event\ProductCreatedEvent;
use Sulu\Product\Domain\Event\ProductModifiedEvent;
use Sulu\Product\Domain\Event\ProductRemovedEvent;
use Sulu\Product\Domain\Event\ProductRestoredEvent;
use Sulu\Product\Domain\Event\ProductTranslationAddedEvent;
use Sulu\Product\Domain\Event\ProductTranslationCopiedEvent;
use Sulu\Product\Domain\Event\ProductTranslationRemovedEvent;
use Sulu\Product\Domain\Event\ProductTranslationRestoredEvent;
use Sulu\Product\Domain\Event\ProductWorkflowTransitionAppliedEvent;
use Sulu\Product\Domain\Exception\AttributeGroupNotFoundException;
use Sulu\Product\Domain\Exception\AttributeKeyNotUniqueException;
use Sulu\Product\Domain\Exception\ProductFamilyKeyNotUniqueException;
use Sulu\Product\Domain\Exception\ProductVariantParentNotFoundException;
use Sulu\Product\Domain\Measurement\MeasurementRegistry;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeGroup;
use Sulu\Product\Domain\Model\AttributeGroupInterface;
use Sulu\Product\Domain\Model\AttributeGroupTranslation;
use Sulu\Product\Domain\Model\AttributeGroupTranslationInterface;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeOptionInterface;
use Sulu\Product\Domain\Model\AttributeOptionTranslation;
use Sulu\Product\Domain\Model\AttributeOptionTranslationInterface;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Sulu\Product\Domain\Model\AttributeTranslationInterface;
use Sulu\Product\Domain\Model\Product;
use Sulu\Product\Domain\Model\ProductAssociation;
use Sulu\Product\Domain\Model\ProductAssociationInterface;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductAttributeValueInterface;
use Sulu\Product\Domain\Model\ProductDimensionContent;
use Sulu\Product\Domain\Model\ProductDimensionContentInterface;
use Sulu\Product\Domain\Model\ProductFamily;
use Sulu\Product\Domain\Model\ProductFamilyAttribute;
use Sulu\Product\Domain\Model\ProductFamilyAttributeInterface;
use Sulu\Product\Domain\Model\ProductFamilyInterface;
use Sulu\Product\Domain\Model\ProductFamilyTranslation;
use Sulu\Product\Domain\Model\ProductFamilyTranslationInterface;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Domain\Repository\AttributeGroupRepositoryInterface;
use Sulu\Product\Domain\Repository\AttributeRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductAttributeValueRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductFamilyRepositoryInterface;
use Sulu\Product\Domain\Repository\ProductRepositoryInterface;
use Sulu\Product\Domain\Value\VariantRoutingEnum;
use Sulu\Product\Infrastructure\Doctrine\EventListener\ProductRouteOwnerGuard;
use Sulu\Product\Infrastructure\Doctrine\Repository\AttributeGroupRepository;
use Sulu\Product\Infrastructure\Doctrine\Repository\AttributeRepository;
use Sulu\Product\Infrastructure\Doctrine\Repository\ProductAttributeValueRepository;
use Sulu\Product\Infrastructure\Doctrine\Repository\ProductFamilyRepository;
use Sulu\Product\Infrastructure\Doctrine\Repository\ProductRepository;
use Sulu\Product\Infrastructure\Sulu\Activity\ProductWorkflowTransitionRequestSubscriber;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeDisplayFormatFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeFieldFactory;
use Sulu\Product\Infrastructure\Sulu\Admin\AttributeGroupAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAssociationsFieldMetadataValidator;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAssociationsFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAttributesFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAttributesSchemaFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductCodeFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductContentAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductContentFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductDetailsFieldMetadataValidator;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductExcerptFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductFamilyAdmin;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductMainCategoryFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductRouteFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductsListMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductStatusFormMetadataVisitor;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\AdditionalWebspacesDataMapper;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductAssociationsDataMapper;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductAttributesDataMapper;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductDetailsDataMapper;
use Sulu\Product\Infrastructure\Sulu\Content\DataMapper\ProductDocumentsDataMapper;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\AdditionalWebspacesMerger;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\ProductAssociationsMerger;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\ProductAttributesMerger;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\ProductDetailsMerger;
use Sulu\Product\Infrastructure\Sulu\Content\Merger\ProductDocumentsMerger;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductAssociationsNormalizer;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductAttributesNormalizer;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductDetailsNormalizer;
use Sulu\Product\Infrastructure\Sulu\Content\Normalizer\ProductDocumentsNormalizer;
use Sulu\Product\Infrastructure\Sulu\Content\PageTreeProductSmartContentProvider;
use Sulu\Product\Infrastructure\Sulu\Content\ProductLinkProvider;
use Sulu\Product\Infrastructure\Sulu\Content\ProductSmartContentProvider;
use Sulu\Product\Infrastructure\Sulu\Content\ProductTeaserProvider;
use Sulu\Product\Infrastructure\Sulu\Content\PropertyResolver\ProductFamilySelectionPropertyResolver;
use Sulu\Product\Infrastructure\Sulu\Content\PropertyResolver\ProductSelectionPropertyResolver;
use Sulu\Product\Infrastructure\Sulu\Content\PropertyResolver\SingleProductFamilySelectionPropertyResolver;
use Sulu\Product\Infrastructure\Sulu\Content\PropertyResolver\SingleProductSelectionPropertyResolver;
use Sulu\Product\Infrastructure\Sulu\Content\RequestWorkflow\ProductSubmitTransitionSubscriber;
use Sulu\Product\Infrastructure\Sulu\Content\RequestWorkflow\VariantRequestWorkflowResolver;
use Sulu\Product\Infrastructure\Sulu\Content\Resolver\ProductResolver;
use Sulu\Product\Infrastructure\Sulu\Content\ResourceLoader\ProductFamilyResourceLoader;
use Sulu\Product\Infrastructure\Sulu\Content\ResourceLoader\ProductResourceLoader;
use Sulu\Product\Infrastructure\Sulu\Content\Select\AttributeSelectService;
use Sulu\Product\Infrastructure\Sulu\Content\Select\AttributeTypeSelectService;
use Sulu\Product\Infrastructure\Sulu\HttpCache\EventSubscriber\ProductCacheInvalidationSubscriber;
use Sulu\Product\Infrastructure\Sulu\Reference\ProductAssociationReferenceCleanupSubscriber;
use Sulu\Product\Infrastructure\Sulu\Reference\ProductFamilyReferenceDoctrineEventListener;
use Sulu\Product\Infrastructure\Sulu\Reference\ProductFamilyReferenceRefresher;
use Sulu\Product\Infrastructure\Sulu\Reference\ProductReferenceRefresher;
use Sulu\Product\Infrastructure\Sulu\Route\CurrentVariantProvider;
use Sulu\Product\Infrastructure\Sulu\Route\ProductLocalizationsResolver;
use Sulu\Product\Infrastructure\Sulu\Route\ProductRouteDefaultsProvider;
use Sulu\Product\Infrastructure\Sulu\Search\AdminProductIndexListener;
use Sulu\Product\Infrastructure\Sulu\Search\AdminProductReindexProvider;
use Sulu\Product\Infrastructure\Sulu\Search\Schema\ProductSchemaLoader;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\AdminProductReindexProviderEnhancerInterface;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductAttributesReindexProviderEnhancer;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductDetailsReindexProviderEnhancer;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductReindexContentEnhancer;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductReindexExcerptEnhancer;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductReindexProviderEnhancerInterface;
use Sulu\Product\Infrastructure\Sulu\Search\Visitor\WebsiteProductReindexTaxonomyEnhancer;
use Sulu\Product\Infrastructure\Sulu\Search\WebsiteProductIndexListener;
use Sulu\Product\Infrastructure\Sulu\Search\WebsiteProductReindexProvider;
use Sulu\Product\Infrastructure\Sulu\Sitemap\ProductsSitemapProvider;
use Sulu\Product\Infrastructure\Sulu\Trash\AttributeGroupTrashItemHandler;
use Sulu\Product\Infrastructure\Sulu\Trash\AttributeTrashItemHandler;
use Sulu\Product\Infrastructure\Sulu\Trash\ProductFamilyTrashItemHandler;
use Sulu\Product\Infrastructure\Sulu\Trash\ProductTrashItemHandler;
use Sulu\Product\Infrastructure\Symfony\Mcp\AdminLink\ProductAdminLinkProvider as McpProductAdminLinkProvider;
use Sulu\Product\Infrastructure\Symfony\Mcp\AdminLink\ProductVariantAdminLinkProvider as McpProductVariantAdminLinkProvider;
use Sulu\Product\Infrastructure\Symfony\Mcp\ProductAssociationResolver;
use Sulu\Product\Infrastructure\Symfony\Mcp\ProductCompletenessChecker;
use Sulu\Product\Infrastructure\Symfony\Mcp\ProductContentTypeExtension;
use Sulu\Product\Infrastructure\Symfony\Mcp\ProductUrlHelper;
use Sulu\Product\Infrastructure\Symfony\Mcp\ProjectLocales;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\AttributeListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\AttributeValueListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\GetProductsTool as McpGetProductsTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductAssociationTypeListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductCreateTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductFamilyListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductGetTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductUpdateTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductVariantCreateTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductVariantListTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\ProductVariantUpdateTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\Tool\SearchProductsByAttributesTool as McpSearchProductsByAttributesTool;
use Sulu\Product\Infrastructure\Symfony\Mcp\VariantParentResolver;
use Sulu\Product\Infrastructure\Symfony\Serializer\Normalizer\ProductFamilyNormalizer;
use Sulu\Product\Infrastructure\Symfony\Serializer\Normalizer\ProductNormalizer;
use Sulu\Product\Infrastructure\Symfony\Twig\ProductAttributeTwigExtension;
use Sulu\Product\Infrastructure\Symfony\Twig\ProductTwigExtension;
use Sulu\Product\UserInterface\Agent\Tool\GetAttributes;
use Sulu\Product\UserInterface\Agent\Tool\GetAttributeValues;
use Sulu\Product\UserInterface\Agent\Tool\GetProductDetails;
use Sulu\Product\UserInterface\Agent\Tool\GetProducts;
use Sulu\Product\UserInterface\Agent\Tool\GetRelatedProducts;
use Sulu\Product\UserInterface\Agent\Tool\ProductUrlGenerator;
use Sulu\Product\UserInterface\Agent\Tool\SearchProductsByAttributes;
use Sulu\Product\UserInterface\Controller\Admin\AttributeController;
use Sulu\Product\UserInterface\Controller\Admin\AttributeGroupController;
use Sulu\Product\UserInterface\Controller\Admin\MeasurementFamilyController;
use Sulu\Product\UserInterface\Controller\Admin\MeasurementUnitController;
use Sulu\Product\UserInterface\Controller\Admin\ProductController;
use Sulu\Product\UserInterface\Controller\Admin\ProductFamilyController;
use Sulu\Product\UserInterface\Controller\Admin\ProductMediaController;
use Sulu\Product\UserInterface\Controller\Admin\ProductVariantController;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * @codeCoverageIgnore
 */
final class SuluProductBundle extends AbstractBundle
{
    use PersistenceBundleTrait;
    use PersistenceExtensionTrait;

    /**
     * Merged into the configured params, because the default of a prototyped node is replaced by
     * the params a project sets instead of merged with them.
     */
    private const DEFAULT_ROUTE_PARAMS = [
        'route_schema' => "/products/{implode('-', object)}",
    ];

    /**
     * Prepended, so a project's map is merged into these instead of replacing them.
     */
    private const DEFAULT_VARIANT_PROPERTIES = [
        'title' => 'product.title',
        'url' => 'product.url',
        'code' => 'product.code',
        'status' => 'product.status',
        'position' => 'product.position',
    ];

    /**
     * @internal this method is not part of the public API and should only be called by the Symfony framework classes
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode() // @phpstan-ignore-line
            ->children()
                ->arrayNode('default_main_webspace')
                    ->useAttributeAsKey('locale')
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function($v) {
                            return ['default' => $v];
                        })
                    ->end()
                    ->prototype('scalar')->end()
                ->end()
                ->arrayNode('default_additional_webspaces')
                    ->beforeNormalization()
                        ->ifTrue(function($v) {
                            if (!\is_array($v)) {
                                return false;
                            }

                            return \count(\array_filter(\array_keys($v), 'is_string')) <= 0;
                        })
                        ->then(function($v) {
                            return ['default' => $v];
                        })
                    ->end()
                    ->prototype('array')->useAttributeAsKey('locale')->prototype('scalar')->end()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('measurements')
                    ->info('Whitelist of enabled measurement families and units. Omit the whole section to enable all built-in families/units.')
                    ->useAttributeAsKey('family')
                    ->arrayPrototype()
                        ->beforeNormalization()
                            ->ifNull()
                            ->then(fn () => ['units' => []])
                        ->end()
                        ->children()
                            ->arrayNode('units')
                                ->scalarPrototype()->end()
                                ->defaultValue([])
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('variants')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('routing')
                            ->info('Who owns the route of a product with variants: "per_variant" gives each variant its own URL, "per_product" gives the product the URL and reaches a variant via "?<query_parameter>=<code>". Switching it later needs a route migration in the project.')
                            ->values(\array_map(static fn (VariantRoutingEnum $routing): string => $routing->value, VariantRoutingEnum::cases()))
                            ->defaultValue(VariantRoutingEnum::PER_VARIANT->value)
                        ->end()
                        ->scalarNode('query_parameter')
                            ->info('Name of the query parameter that names the variant of a product URL, used with "per_product" routing.')
                            ->defaultValue('variant')
                            ->cannotBeEmpty()
                            ->validate()
                                ->ifTrue(static fn (mixed $name): bool => !\is_string($name) || 1 !== \preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name))
                                ->thenInvalid('The query parameter name must start with a letter and contain only letters, digits, "_" and "-".')
                            ->end()
                        ->end()
                        ->arrayNode('properties')
                            ->info('Properties each entry of "product.variants" carries, as output key => property, e.g. {documents: product.documents}. Merged into the defaults of a product selection.')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('name')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('route')
                    ->info('Field type and params of the route field in the "product_details" and "product_variant" forms.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('type')
                            ->info('Field type of the route field, e.g. "route" or "page_tree_route".')
                            ->defaultValue('route')
                            ->cannotBeEmpty()
                        ->end()
                        ->arrayNode('params')
                            ->info('Params passed to the route field. A configured param wins over the one the form declares, and over the default of the same key.')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('name')
                            ->scalarPrototype()->end()
                            ->defaultValue(self::DEFAULT_ROUTE_PARAMS)
                            ->validate()
                                ->always(static fn (array $params): array => [...self::DEFAULT_ROUTE_PARAMS, ...$params])
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('main_category')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('root_key')
                            ->info('Key of the category whose descendants can be chosen as the main category of a product. Without it every category can be chosen.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('search')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('website')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('additional_product_filters')
                                    ->info('Indexes the product family and the filterable attribute values as filter fields of the website index.')
                                    ->defaultFalse()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('association_types')
                    ->info('Custom product association types (e.g. "alternative", "suitable"). Omit the whole section to disable association types.')
                    ->useAttributeAsKey('key')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->defaultNull()->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static function(array $associationTypes): bool {
                            foreach (\array_keys($associationTypes) as $key) {
                                if (1 !== \preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', (string) $key)) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        // A digit-only key becomes an int array key and a key with a slash is re-split
                        // into a nested object by the schema builder, so neither survives the round trip.
                        ->thenInvalid('Invalid association type key in %s: an association type key must start with a letter and may only contain letters, digits, underscores and hyphens.')
                    ->end()
                ->end()
                ->arrayNode('product_statuses')
                    ->scalarPrototype()->end()
                    ->defaultValue(['announced', 'available', 'discontinued'])
                ->end()
                ->arrayNode('objects')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('product')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('model')->defaultValue(Product::class)->end()
                            ->end()
                        ->end()
                        ->arrayNode('product_content')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('model')->defaultValue(ProductDimensionContent::class)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<string, array{units?: array<string>}> $measurements
     *
     * @return array<string, list<string>>|null
     */
    private function resolveMeasurementsEnabledMap(array $measurements): ?array
    {
        if ([] === $measurements) {
            return null;
        }

        $enabledMap = [];
        foreach ($measurements as $family => $familyConfig) {
            if (!\array_key_exists($family, MeasurementRegistry::DATA)) {
                throw new InvalidConfigurationException(\sprintf(
                    'Unknown measurement family "%s" configured under "sulu_product.measurements". Known families: %s.',
                    $family,
                    \implode(', ', \array_keys(MeasurementRegistry::DATA)),
                ));
            }

            $units = $familyConfig['units'] ?? [];
            foreach ($units as $unit) {
                if (!\array_key_exists($unit, MeasurementRegistry::DATA[$family])) {
                    throw new InvalidConfigurationException(\sprintf(
                        'Unknown measurement unit "%s" configured for family "%s" under "sulu_product.measurements". Known units: %s.',
                        $unit,
                        $family,
                        \implode(', ', \array_keys(MeasurementRegistry::DATA[$family])),
                    ));
                }
            }

            $enabledMap[$family] = \array_values($units);
        }

        return $enabledMap;
    }

    /**
     * @param array<string, array{label?: string|null}> $associationTypes
     *
     * @return array<string, array{label: string}>
     */
    private function resolveAssociationTypesMap(array $associationTypes): array
    {
        $resolvedMap = [];
        foreach ($associationTypes as $key => $associationType) {
            $resolvedMap[$key] = [
                'label' => $associationType['label'] ?? \sprintf('sulu_product.association_type_%s', $key),
            ];
        }

        return $resolvedMap;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @internal this method is not part of the public API and should only be called by the Symfony framework classes
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var array<string, array{model: class-string, repository?: class-string}> $objects */
        $objects = $config['objects'] ?? [];
        $this->configurePersistence($objects, $builder);

        /** @var array<string, string> $defaultMainWebspace */
        $defaultMainWebspace = $config['default_main_webspace'] ?? [];
        /** @var array<string, array<string>> $defaultAdditionalWebspaces */
        $defaultAdditionalWebspaces = $config['default_additional_webspaces'] ?? [];
        $builder->setParameter('sulu_product.default_main_webspace', $defaultMainWebspace);
        $builder->setParameter('sulu_product.default_additional_webspaces', $defaultAdditionalWebspaces);

        /** @var array<string, array{units: array<string>}> $measurements */
        $measurements = $config['measurements'] ?? [];
        $builder->setParameter('sulu_product.measurements', $this->resolveMeasurementsEnabledMap($measurements));

        /** @var array<string, array{label?: string|null}> $associationTypes */
        $associationTypes = $config['association_types'] ?? [];
        $builder->setParameter('sulu_product.association_types', $this->resolveAssociationTypesMap($associationTypes));

        /** @var array<int, string> $productStatuses */
        $productStatuses = $config['product_statuses'] ?? [];
        $builder->setParameter('sulu_product.product_statuses', $productStatuses);

        /** @var array{routing: string, query_parameter: string, properties: array<string, string>} $variants */
        $variants = $config['variants'];
        $builder->setParameter('sulu_product.variants.routing', $variants['routing']);
        $builder->setParameter('sulu_product.variants.query_parameter', $variants['query_parameter']);
        $builder->setParameter('sulu_product.variants.properties', $variants['properties']);
        $variantRouting = VariantRoutingEnum::from($variants['routing']);

        /** @var array{type: string, params: array<string, scalar|null>} $route */
        $route = $config['route'];
        $builder->setParameter('sulu_product.route.type', $route['type']);
        $builder->setParameter('sulu_product.route.params', $route['params']);

        /** @var array{root_key: string|null} $mainCategory */
        $mainCategory = $config['main_category'];
        $builder->setParameter('sulu_product.main_category.root_key', $mainCategory['root_key']);

        /** @var array{website: array{additional_product_filters: bool}} $search */
        $search = $config['search'];

        $services = $container->services();

        // Define autoconfigure interfaces
        $builder->registerForAutoconfiguration(AttributeTypeInterface::class)
            ->addTag('sulu_product.attribute_type');

        $builder->registerForAutoconfiguration(AttributeMapperInterface::class)
            ->addTag('sulu_product.attribute_mapper');

        $builder->registerForAutoconfiguration(ProductFamilyMapperInterface::class)
            ->addTag('sulu_product.product_family_mapper');

        $builder->registerForAutoconfiguration(ProductMapperInterface::class)
            ->addTag('sulu_product.product_mapper');

        $builder->registerForAutoconfiguration(ProductDocumentsMapperInterface::class)
            ->addTag('sulu_product.product_documents_mapper');

        // Built-in attribute types; the priority sets their order in the type select
        $services->set('sulu_product.attribute_type_number')
            ->class(NumberAttributeType::class)
            ->args([
                new Reference('sulu_product.attribute_display_formatter'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 60]);

        $services->set('sulu_product.attribute_type_text_single_line')
            ->class(TextSingleLineAttributeType::class)
            ->args([
                new Reference('sulu_product.attribute_display_formatter'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 80]);

        $services->set('sulu_product.attribute_type_text_multi_line')
            ->class(TextMultiLineAttributeType::class)
            ->args([
                new Reference('sulu_product.attribute_display_formatter'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 70]);

        $services->set('sulu_product.attribute_type_date')
            ->class(DateAttributeType::class)
            ->tag('sulu_product.attribute_type', ['priority' => 10]);

        $services->set('sulu_product.attribute_type_option_single')
            ->class(OptionSingleAttributeType::class)
            ->tag('sulu_product.attribute_type', ['priority' => 40]);

        $services->set('sulu_product.attribute_type_boolean')
            ->class(BooleanAttributeType::class)
            ->args([
                new Reference('translator'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 20]);

        $services->set('sulu_product.attribute_type_option_multi')
            ->class(OptionMultiAttributeType::class)
            ->args([
                new Reference('sulu_product.attribute_type_option_single'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 30]);

        $services->set('sulu_product.attribute_type_number_range')
            ->class(NumberRangeAttributeType::class)
            ->args([
                new Reference('sulu_product.attribute_type_number'),
                new Reference('sulu_product.attribute_display_formatter'),
            ])
            ->tag('sulu_product.attribute_type', ['priority' => 50]);

        // Product mappers
        $services->set('sulu_product.product_content_mapper')
            ->class(ProductContentMapper::class)
            ->args([
                new Reference('sulu_content.content_persister'),
            ])
            ->tag('sulu_product.product_mapper');

        // Must run before the content mapper, so the content pipeline already sees the final type
        // and parent on the product (ProductAttributesDataMapper relies on it).
        $services->set('sulu_product.product_parent_mapper')
            ->class(ProductParentMapper::class)
            ->args([
                new Reference('sulu_product.product_repository'),
            ])
            ->tag('sulu_product.product_mapper', ['priority' => 10]);

        $services->set('sulu_product.product_documents_mapper')
            ->class(ProductDocumentsMapper::class)
            ->args([
                new Reference('sulu.repository.media'),
            ])
            ->tag('sulu_product.product_documents_mapper');

        // Message Handler services
        $services->set('sulu_product.create_product_handler')
            ->class(CreateProductMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                tagged_iterator('sulu_product.product_mapper'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.modify_product_handler')
            ->class(ModifyProductMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                tagged_iterator('sulu_product.product_mapper'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.modify_product_documents_handler')
            ->class(ModifyProductDocumentsMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                tagged_iterator('sulu_product.product_documents_mapper'),
                new Reference('sulu_content.content_workflow'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.remove_product_handler')
            ->class(RemoveProductMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_trash.trash_manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.remove_product_translation_handler')
            ->class(RemoveProductTranslationMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_product.product_variant_unpublisher'),
                new Reference('sulu_trash.trash_manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.product_variant_unpublisher')
            ->class(ProductVariantUnpublisher::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_workflow'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('event_dispatcher'),
                new Reference('sulu_content.active_workflow_transition_request_provider', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);

        $services->set('sulu_product.apply_workflow_transition_product_handler')
            ->class(ApplyWorkflowTransitionProductMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_workflow'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_product.product_variant_unpublisher'),
                new Reference('sulu_content.active_workflow_transition_request_provider', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('sulu_content.workflow_transition_request_creator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.copy_locale_product_handler')
            ->class(CopyLocaleProductMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_copier'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.restore_product_version_handler')
            ->class(RestoreProductVersionMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_copier'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.additional_webspaces_data_mapper')
            ->class(AdditionalWebspacesDataMapper::class)
            ->args([
                new Reference('sulu_product.webspace_settings_configuration_resolver'),
                new Reference('sulu_core.webspace.webspace_manager'),
            ])
            ->tag('sulu_content.data_mapper');

        $services->set('sulu_product.additional_webspaces_merger')
            ->class(AdditionalWebspacesMerger::class)
            ->tag('sulu_content.merger', ['priority' => 12]);

        $services->set('sulu_product.product_details_data_mapper')
            ->class(ProductDetailsDataMapper::class)
            ->args([
                new Reference('sulu_admin.xml_form_metadata_loader'),
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_product.product_repository'),
                '%sulu_product.product_statuses%',
                new Reference('sulu_content.category_factory'),
                new Reference('sulu.repository.category'),
                '%sulu_product.main_category.root_key%',
            ])
            ->tag('sulu_content.data_mapper', ['priority' => 10]);

        // Must run after the details mapper, which assigns the product family the attribute values depend on.
        $services->set('sulu_product.product_attributes_data_mapper')
            ->class(ProductAttributesDataMapper::class)
            ->args([
                new Reference('sulu_product.attribute_value_converter'),
            ])
            ->tag('sulu_content.data_mapper', ['priority' => -10]);

        $services->set('sulu_product.product_associations_data_mapper')
            ->class(ProductAssociationsDataMapper::class)
            ->args([
                new Reference('sulu_product.product_repository'),
            ])
            ->tag('sulu_content.data_mapper');

        $services->set('sulu_product.product_documents_data_mapper')
            ->class(ProductDocumentsDataMapper::class)
            ->args([
                tagged_iterator('sulu_product.product_documents_mapper'),
            ])
            ->tag('sulu_content.data_mapper');

        $services->set('sulu_product.product_details_merger')
            ->class(ProductDetailsMerger::class)
            ->tag('sulu_content.merger');

        $services->set('sulu_product.product_attributes_merger')
            ->class(ProductAttributesMerger::class)
            ->tag('sulu_content.merger');

        $services->set('sulu_product.product_associations_merger')
            ->class(ProductAssociationsMerger::class)
            ->tag('sulu_content.merger');

        $services->set('sulu_product.product_documents_merger')
            ->class(ProductDocumentsMerger::class)
            ->tag('sulu_content.merger');

        $services->set('sulu_product.product_details_normalizer')
            ->class(ProductDetailsNormalizer::class)
            ->tag('sulu_content.normalizer');

        $services->set('sulu_product.product_attributes_normalizer')
            ->class(ProductAttributesNormalizer::class)
            ->args([
                new Reference('sulu_product.attribute_value_converter'),
            ])
            ->tag('sulu_content.normalizer');

        $services->set('sulu_product.product_associations_normalizer')
            ->class(ProductAssociationsNormalizer::class)
            ->args([
                new Reference('sulu_product.association_type_registry'),
            ])
            ->tag('sulu_content.normalizer');

        $services->set('sulu_product.product_documents_normalizer')
            ->class(ProductDocumentsNormalizer::class)
            ->tag('sulu_content.normalizer');

        $services->set('sulu_product.webspace_settings_configuration_resolver')
            ->class(WebspaceSettingsConfigurationResolver::class)
            ->args([
                '%sulu_product.default_main_webspace%',
                '%sulu_product.default_additional_webspaces%',
                new Reference('sulu_core.webspace.webspace_manager'),
            ]);

        $services->set('sulu_product.product_admin')
            ->class(ProductAdmin::class)
            ->args([
                new Reference('sulu_admin.view_builder_factory'),
                new Reference('sulu_security.security_checker'),
                new Reference('sulu.core.localization_manager'),
                new Reference('sulu_activity.activity_list_view_builder_factory'),
                new Reference('sulu_product.association_type_registry'),
                new Reference('sulu_content.content_view_builder_factory'),
                new Reference('sulu_content.request_workflow_resolver'),
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu.admin');

        $services->set('sulu_product.product_content_admin')
            ->class(ProductContentAdmin::class)
            ->args([
                new Reference('sulu_content.content_view_builder_factory'),
                new Reference('sulu_security.security_checker'),
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu.admin');

        $services->set('sulu_product.variant_request_workflow_resolver')
            ->class(VariantRequestWorkflowResolver::class)
            ->decorate('sulu_content.request_workflow_resolver')
            ->args([new Reference('.inner')])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.attribute_admin')
            ->class(AttributeAdmin::class)
            ->args([
                new Reference('sulu_admin.view_builder_factory'),
                new Reference('sulu_security.security_checker'),
                new Reference('sulu.core.localization_manager'),
                new Reference('sulu_activity.activity_list_view_builder_factory'),
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu.admin');

        $services->set('sulu_product.attribute_type_select_service')
            ->class(AttributeTypeSelectService::class)
            ->public()
            ->args([
                tagged_iterator('sulu_product.attribute_type'),
                new Reference('translator'),
            ]);

        $services->set('sulu_product.attribute_type_registry')
            ->class(AttributeTypeRegistry::class)
            ->args([
                tagged_iterator('sulu_product.attribute_type'),
            ]);

        $services->set('sulu_product.measurement_registry')
            ->class(MeasurementRegistry::class)
            ->args([
                '%sulu_product.measurements%',
            ]);
        $services->alias(MeasurementRegistry::class, 'sulu_product.measurement_registry');

        $services->set('sulu_product.attribute_display_formatter')
            ->class(AttributeDisplayFormatter::class)
            ->args([
                new Reference('sulu_product.measurement_registry'),
            ]);
        $services->alias(AttributeDisplayFormatter::class, 'sulu_product.attribute_display_formatter');

        $services->set('sulu_product.association_type_registry')
            ->class(ProductAssociationTypeRegistry::class)
            ->args([
                '%sulu_product.association_types%',
            ]);

        $services->alias(ProductAssociationTypeRegistry::class, 'sulu_product.association_type_registry');

        $services->set('sulu_product.admin_measurement_family_controller')
            ->class(MeasurementFamilyController::class)
            ->public()
            ->args([
                new Reference('sulu_product.measurement_registry'),
                new Reference('translator'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.admin_measurement_unit_controller')
            ->class(MeasurementUnitController::class)
            ->public()
            ->args([
                new Reference('sulu_product.measurement_registry'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.attribute_repository')
            ->class(AttributeRepository::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
            ]);

        $services->alias(AttributeRepositoryInterface::class, 'sulu_product.attribute_repository');

        $services->set('sulu_product.attribute_mapper')
            ->class(AttributeMapper::class)
            ->args([
                new Reference('sulu_product.attribute_repository'),
            ])
            ->tag('sulu_product.attribute_mapper');

        $services->set('sulu_product.create_attribute_handler')
            ->class(CreateAttributeMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_repository'),
                tagged_iterator('sulu_product.attribute_mapper'),
                new Reference('sulu_product.attribute_group_repository'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.modify_attribute_handler')
            ->class(ModifyAttributeMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_repository'),
                tagged_iterator('sulu_product.attribute_mapper'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.remove_attribute_handler')
            ->class(RemoveAttributeMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_trash.trash_manager'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.admin_attribute_details_controller')
            ->class(AttributeController::class)
            ->public()
            ->args([
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu_message_bus'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
                new Reference('sulu_core.doctrine_rest_helper'),
                new Reference('serializer'),
                new Reference('sulu_product.measurement_registry'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.attribute_group_repository')
            ->class(AttributeGroupRepository::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
            ]);

        $services->alias(AttributeGroupRepositoryInterface::class, 'sulu_product.attribute_group_repository');

        $services->set('sulu_product.product_family_repository')
            ->class(ProductFamilyRepository::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
            ]);

        $services->alias(ProductFamilyRepositoryInterface::class, 'sulu_product.product_family_repository');

        $services->set('sulu_product.product_family_normalizer')
            ->class(ProductFamilyNormalizer::class)
            ->tag('serializer.normalizer');

        $services->set('sulu_product.product_normalizer')
            ->class(ProductNormalizer::class)
            ->tag('serializer.normalizer');

        $services->set('sulu_product.product_family_mapper')
            ->class(ProductFamilyMapper::class)
            ->args([
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu.repository.media'),
                new Reference('sulu_product.product_family_repository'),
            ])
            ->tag('sulu_product.product_family_mapper');

        $services->set('sulu_product.create_product_family_handler')
            ->class(CreateProductFamilyMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                tagged_iterator('sulu_product.product_family_mapper'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.modify_product_family_handler')
            ->class(ModifyProductFamilyMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                tagged_iterator('sulu_product.product_family_mapper'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.remove_product_family_handler')
            ->class(RemoveProductFamilyMessageHandler::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_trash.trash_manager'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.create_attribute_group_handler')
            ->class(CreateAttributeGroupMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_group_repository'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.modify_attribute_group_handler')
            ->class(ModifyAttributeGroupMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_group_repository'),
                new Reference('sulu_activity.domain_event_collector'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.remove_attribute_group_handler')
            ->class(RemoveAttributeGroupMessageHandler::class)
            ->args([
                new Reference('sulu_product.attribute_group_repository'),
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_trash.trash_manager'),
            ])
            ->tag('messenger.message_handler');

        $services->set('sulu_product.attribute_group_admin')
            ->class(AttributeGroupAdmin::class)
            ->args([
                new Reference('sulu_admin.view_builder_factory'),
                new Reference('sulu_security.security_checker'),
                new Reference('sulu.core.localization_manager'),
                new Reference('sulu_activity.activity_list_view_builder_factory'),
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu.admin');

        $services->set('sulu_product.admin_attribute_group_details_controller')
            ->class(AttributeGroupController::class)
            ->public()
            ->args([
                new Reference('sulu_product.attribute_group_repository'),
                new Reference('sulu_message_bus'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
                new Reference('sulu_core.doctrine_rest_helper'),
                new Reference('serializer'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.product_family_admin')
            ->class(ProductFamilyAdmin::class)
            ->args([
                new Reference('sulu_admin.view_builder_factory'),
                new Reference('sulu_security.security_checker'),
                new Reference('sulu.core.localization_manager'),
                new Reference('sulu_activity.activity_list_view_builder_factory'),
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu.admin');

        $services->set('sulu_product.attribute_value_converter')
            ->class(AttributeValueConverter::class)
            ->args([
                new Reference('sulu_admin.xml_form_metadata_loader'),
            ]);

        $services->set('sulu_product.attribute_field_factory')
            ->class(AttributeFieldFactory::class)
            ->args([
                new Reference('sulu_product.attribute_type_registry'),
                new Reference('sulu_admin.xml_form_metadata_loader'),
                new Reference('sulu_product.measurement_registry'),
                new Reference('sulu_admin.property_metadata_mapper_registry'),
            ]);

        $services->set('sulu_product.product_attributes_form_metadata_visitor')
            ->class(ProductAttributesFormMetadataVisitor::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_product.attribute_field_factory'),
                new Reference('translator'),
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.product_attributes_schema_form_metadata_visitor')
            ->class(ProductAttributesSchemaFormMetadataVisitor::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_product.attribute_field_factory'),
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.product_associations_form_metadata_visitor')
            ->class(ProductAssociationsFormMetadataVisitor::class)
            ->args([
                new Reference('sulu_product.association_type_registry'),
                new Reference('sulu_admin.property_metadata_mapper_registry'),
                new Reference('translator'),
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.product_associations_field_metadata_validator')
            ->class(ProductAssociationsFieldMetadataValidator::class)
            ->args([
                new Reference('sulu_product.association_type_registry'),
            ])
            ->tag('sulu_admin.field_metadata_validator');

        $services->set('sulu_product.product_details_field_metadata_validator')
            ->class(ProductDetailsFieldMetadataValidator::class)
            ->tag('sulu_admin.field_metadata_validator');

        $services->set('sulu_product.product_content_form_metadata_visitor')
            ->class(ProductContentFormMetadataVisitor::class)
            ->tag('sulu_admin.typed_form_metadata_visitor');

        $services->set('sulu_product.product_code_form_metadata_visitor')
            ->class(ProductCodeFormMetadataVisitor::class)
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.attribute_display_format_form_metadata_visitor')
            ->class(AttributeDisplayFormatFormMetadataVisitor::class)
            ->args([
                tagged_iterator('sulu_product.attribute_type'),
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.product_route_owner_guard')
            ->class(ProductRouteOwnerGuard::class)
            ->args([$variantRouting])
            ->tag('doctrine.event_listener', ['event' => 'onFlush']);

        $services->set('sulu_product.product_route_form_metadata_visitor')
            ->class(ProductRouteFormMetadataVisitor::class)
            ->args([
                '%sulu_product.route.type%',
                '%sulu_product.route.params%',
                $variantRouting,
            ])
            ->tag('sulu_admin.form_metadata_visitor')
            ->tag('sulu_admin.typed_form_metadata_visitor');

        $services->set('sulu_product.product_main_category_form_metadata_visitor')
            ->class(ProductMainCategoryFormMetadataVisitor::class)
            ->args([
                '%sulu_product.main_category.root_key%',
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.product_excerpt_form_metadata_visitor')
            ->class(ProductExcerptFormMetadataVisitor::class)
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.products_list_metadata_visitor')
            ->class(ProductsListMetadataVisitor::class)
            ->args([
                '%sulu_product.product_statuses%',
                $variantRouting,
            ])
            ->tag('sulu_admin.list_metadata_visitor');

        $services->set('sulu_product.product_status_form_metadata_visitor')
            ->class(ProductStatusFormMetadataVisitor::class)
            ->args([
                '%sulu_product.product_statuses%',
                new Reference('translator'),
            ])
            ->tag('sulu_admin.form_metadata_visitor');

        $services->set('sulu_product.admin_product_family_controller')
            ->class(ProductFamilyController::class)
            ->public()
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_message_bus'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
                new Reference('sulu_core.doctrine_rest_helper'),
                new Reference('serializer'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.attribute_select_service')
            ->class(AttributeSelectService::class)
            ->public()
            ->args([
                new Reference('doctrine.orm.entity_manager'),
            ]);

        $services->set('sulu_product.product_repository')
            ->class(ProductRepository::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                new Reference('sulu_content.dimension_content_query_enhancer'),
                new Reference('sulu_product.attribute_repository'),
            ]);

        $services->alias(ProductRepositoryInterface::class, 'sulu_product.product_repository');
        $services->alias(ProductRepository::class, 'sulu_product.product_repository');

        $services->set('sulu_product.product_attribute_value_repository')
            ->class(ProductAttributeValueRepository::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
            ]);

        $services->alias(ProductAttributeValueRepositoryInterface::class, 'sulu_product.product_attribute_value_repository');

        $services->set('sulu_product.admin_product_controller')
            ->class(ProductController::class)
            ->public()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_message_bus'),
                new Reference('serializer'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
                new Reference('sulu_core.doctrine_rest_helper'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.admin_product_media_controller')
            ->class(ProductMediaController::class)
            ->public()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_message_bus'),
                new Reference('security.token_storage'),
                new Reference('sulu_media.media_list_builder_factory'),
                new Reference('sulu_media.media_list_representation_factory'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                '%sulu.model.product.class%',
                '%sulu.model.product_content.class%',
                '%sulu.model.media.class%',
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.admin_product_variant_controller')
            ->class(ProductVariantController::class)
            ->public()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_message_bus'),
                new Reference('serializer'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
                new Reference('sulu_core.doctrine_rest_helper'),
                new Reference('sulu_product.product_attribute_value_repository'),
                new Reference('sulu_product.attribute_value_converter'),
                new Reference('sulu_security.security_checker'),
            ])
            ->tag('sulu.context', ['context' => 'admin']);

        $services->set('sulu_product.single_product_selection_property_resolver')
            ->class(SingleProductSelectionPropertyResolver::class)
            ->tag('sulu_content.property_resolver');

        $services->set('sulu_product.product_selection_property_resolver')
            ->class(ProductSelectionPropertyResolver::class)
            ->tag('sulu_content.property_resolver');

        $services->set('sulu_product.single_product_family_selection_property_resolver')
            ->class(SingleProductFamilySelectionPropertyResolver::class)
            ->tag('sulu_content.property_resolver');

        $services->set('sulu_product.product_family_selection_property_resolver')
            ->class(ProductFamilySelectionPropertyResolver::class)
            ->tag('sulu_content.property_resolver');

        $services->set('sulu_product.product_resolver')
            ->class(ProductResolver::class)
            ->args([
                new Reference('sulu_admin.xml_form_metadata_loader'),
                new Reference('sulu_admin.form_metadata_provider'),
                new Reference('sulu_content.metadata_resolver'),
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.current_variant_provider'),
                new Reference('sulu_http_cache.reference_store'),
                new Reference('sulu_product.attribute_value_converter'),
                new Reference('sulu_product.product_attribute_value_formatter'),
                $variantRouting,
                '%sulu_product.variants.properties%',
            ])
            ->tag('sulu_content.content_resolver');

        $services->set('sulu_product.product_resource_loader')
            ->class(ProductResourceLoader::class)
            ->args([
                new Reference('sulu_product.product_repository'),
            ])
            ->tag('sulu_content.resource_loader', ['type' => ProductResourceLoader::RESOURCE_LOADER_KEY]);

        $services->set('sulu_product.product_family_resource_loader')
            ->class(ProductFamilyResourceLoader::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
            ])
            ->tag('sulu_content.resource_loader', ['type' => ProductFamilyResourceLoader::RESOURCE_LOADER_KEY]);

        $services->set('sulu_product.product_preview_provider')
            ->class(ContentObjectProvider::class)
            ->args([
                new Reference('sulu_admin.metadata_provider_registry'),
                new Reference('doctrine.orm.entity_manager'),
                new Reference('sulu_content.content_aggregator'),
                new Reference('sulu_content.content_data_mapper'),
                '%sulu.model.product.class%',
                ProductAdmin::SECURITY_CONTEXT,
            ])
            ->tag('sulu.context', ['context' => 'admin'])
            ->tag('sulu_preview.object_provider', ['provider-key' => ProductInterface::RESOURCE_KEY]);

        $services->set('sulu_product.product_teaser_provider')
            ->class(ProductTeaserProvider::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_aggregator'),
                new Reference('translator'),
                new Reference('sulu_admin.teaser_tag_property_extractor'),
            ])
            ->tag('sulu.teaser.provider', ['alias' => ProductInterface::RESOURCE_KEY]);

        $services->set('sulu_product.product_link_provider')
            ->class(ProductLinkProvider::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                new Reference('sulu_route.route_generator'),
                new Reference('sulu_core.webspace.request_analyzer'),
                new Reference('sulu_http_cache.reference_store'),
                new Reference('translator'),
                '%sulu.model.product_content.class%',
            ])
            ->tag('sulu.link.provider', ['alias' => 'product']);

        // Smart Content services
        $services->set('sulu_product.product_smart_content_provider')
            ->class(ProductSmartContentProvider::class)
            ->args([
                new Reference('sulu_content.dimension_content_query_enhancer'),
                new Reference('sulu_admin.smart_content_query_enhancer'),
                new Reference('doctrine.orm.entity_manager'),
            ])
        ->tag('sulu_content.smart_content_provider', ['type' => ProductInterface::RESOURCE_KEY]);

        $services->set('sulu_product.page_tree_product_smart_content_provider')
            ->class(PageTreeProductSmartContentProvider::class)
            ->args([
                new Reference('sulu_content.dimension_content_query_enhancer'),
                new Reference('sulu_admin.smart_content_query_enhancer'),
                new Reference('doctrine.orm.entity_manager'),
            ])
            ->tag('sulu_content.smart_content_provider', ['type' => PageTreeProductSmartContentProvider::PROVIDER_TYPE]);

        $services->set('sulu_product.product_reference_store')
            ->class(ReferenceStore::class)
            ->tag('sulu_website.reference_store', ['alias' => ProductInterface::RESOURCE_KEY]);

        // Twig Extensions
        $services->set('sulu_product.product_twig_extension')
            ->class(ProductTwigExtension::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_aggregator'),
                new Reference('sulu_core.webspace.request_analyzer'),
                new Reference('sulu_http_cache.reference_store'),
                new Reference('sulu_content.content_resolver'),
            ])
            ->tag('twig.extension');

        $services->set('sulu_product.product_attribute_value_formatter')
            ->class(ProductAttributeValueFormatter::class)
            ->args([
                new Reference('sulu_product.attribute_type_registry'),
            ]);

        $services->set('sulu_product.product_attribute_twig_extension')
            ->class(ProductAttributeTwigExtension::class)
            ->args([
                new Reference('sulu_product.product_attribute_value_formatter'),
                new Reference('sulu_core.webspace.request_analyzer'),
            ])
            ->tag('twig.extension');

        // Reference services
        $services->set('sulu_product.product_reference_refresher')
            ->class(ProductReferenceRefresher::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                new Reference('sulu_reference.reference_repository'),
                new Reference('sulu_content.content_view_resolver'),
                new Reference('sulu_content.content_merger'),
            ])
            ->tag('sulu_reference.refresher');

        $services->set('sulu_product.product_family_reference_refresher')
            ->class(ProductFamilyReferenceRefresher::class)
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_reference.reference_repository'),
                new Reference('sulu.core.localization_manager'),
            ])
            ->tag('sulu_reference.refresher');

        $services->set('sulu_product.product_family_reference_doctrine_event_listener')
            ->class(ProductFamilyReferenceDoctrineEventListener::class)
            ->args([
                new Reference('sulu_message_bus'),
                new Reference('sulu_reference.reference_repository'),
            ])
            ->tag('doctrine.event_listener', ['event' => 'onFlush', 'lazy' => true, 'method' => 'onFlush'])
            ->tag('doctrine.event_listener', ['event' => 'postFlush', 'lazy' => true, 'method' => 'postFlush'])
            ->tag('doctrine.event_listener', ['event' => 'onClear', 'lazy' => true, 'method' => 'onClear']);

        $services->set('sulu_product.product_association_reference_cleanup_subscriber')
            ->class(ProductAssociationReferenceCleanupSubscriber::class)
            ->args([
                new Reference('sulu_reference.reference_repository'),
            ])
            ->tag('kernel.event_subscriber');

        // Activity
        $services->set('sulu_product.product_workflow_transition_request_subscriber')
            ->class(ProductWorkflowTransitionRequestSubscriber::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_activity.domain_event_collector'),
                new Reference('sulu_activity.domain_event_dispatcher'),
            ])
            ->tag('kernel.event_subscriber');

        // Request workflow
        $services->set('sulu_product.product_submit_transition_subscriber')
            ->class(ProductSubmitTransitionSubscriber::class)
            ->args([
                new Reference('sulu_content.content_workflow'),
                new Reference('sulu_content.content_metadata_inspector'),
                new Reference('sulu_product.product_repository'),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('sulu.context', ['context' => 'admin']);

        // Cache Invalidation
        $services->set('sulu_product.product_cache_invalidation_subscriber')
            ->class(ProductCacheInvalidationSubscriber::class)
            ->args([
                new Reference('sulu_http_cache.cache_manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('sulu_route.route_repository'),
                new Reference('sulu_content.content_aggregator'),
                new Reference('sulu_route.route_generator'),
                new Reference('sulu_core.webspace.webspace_manager'),
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_reference.reference_repository'),
                $variantRouting,
            ])
            ->tag('kernel.event_subscriber');

        // Sitemap
        $services->set('sulu_product.products_sitemap_provider')
            ->class(ProductsSitemapProvider::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                new Reference('sulu_core.webspace.webspace_manager'),
                '%kernel.environment%',
                '%sulu_product.default_main_webspace%',
                '%sulu_product.default_additional_webspaces%',
            ])
            ->tag('sulu.sitemap.provider');

        // Trash services
        /** @var array<string, class-string> $bundles */
        $bundles = $builder->getParameter('kernel.bundles');
        if (isset($bundles['SuluTrashBundle'])) {
            $services->set('sulu_product.trash_item_handler')
                ->class(ProductTrashItemHandler::class)
                ->args([
                    new Reference('sulu_trash.trash_item_repository'),
                    new Reference('sulu_product.product_repository'),
                    new Reference('sulu_content.content_normalizer'),
                    new Reference('sulu_content.content_merger'),
                    new Reference('sulu_content.content_persister'),
                    new Reference('sulu_activity.domain_event_collector'),
                ])
                ->tag('sulu_trash.store_trash_item_handler')
                ->tag('sulu_trash.restore_trash_item_handler')
                ->tag('sulu_trash.restore_configuration_provider');

            $services->set('sulu_product.attribute_trash_item_handler')
                ->class(AttributeTrashItemHandler::class)
                ->args([
                    new Reference('sulu_trash.trash_item_repository'),
                    new Reference('sulu_product.attribute_repository'),
                    new Reference('sulu_product.attribute_group_repository'),
                    new Reference('sulu_product.product_family_repository'),
                    new Reference('doctrine.orm.entity_manager'),
                    new Reference('sulu_activity.domain_event_collector'),
                ])
                ->tag('sulu_trash.store_trash_item_handler')
                ->tag('sulu_trash.restore_trash_item_handler')
                ->tag('sulu_trash.restore_configuration_provider');

            $services->set('sulu_product.attribute_group_trash_item_handler')
                ->class(AttributeGroupTrashItemHandler::class)
                ->args([
                    new Reference('sulu_trash.trash_item_repository'),
                    new Reference('sulu_product.attribute_group_repository'),
                    new Reference('doctrine.orm.entity_manager'),
                    new Reference('sulu_activity.domain_event_collector'),
                ])
                ->tag('sulu_trash.store_trash_item_handler')
                ->tag('sulu_trash.restore_trash_item_handler')
                ->tag('sulu_trash.restore_configuration_provider');

            $services->set('sulu_product.product_family_trash_item_handler')
                ->class(ProductFamilyTrashItemHandler::class)
                ->args([
                    new Reference('sulu_trash.trash_item_repository'),
                    new Reference('sulu_product.product_family_repository'),
                    new Reference('sulu_product.attribute_repository'),
                    new Reference('doctrine.orm.entity_manager'),
                    new Reference('sulu_activity.domain_event_collector'),
                ])
                ->tag('sulu_trash.store_trash_item_handler')
                ->tag('sulu_trash.restore_trash_item_handler')
                ->tag('sulu_trash.restore_configuration_provider');
        }

        $services->set('sulu_product.product_route_defaults_provider')
            ->class(ProductRouteDefaultsProvider::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_aggregator'),
                new Reference('sulu_admin.metadata_provider_registry'),
                new Reference('sulu_http_cache.cache_lifetime.resolver'),
                new Reference('request_stack'),
                VariantRoutingEnum::PER_PRODUCT === $variantRouting ? '%sulu_product.variants.query_parameter%' : null,
            ])
            ->tag('sulu_route.route_defaults_provider', ['resource_key' => ProductInterface::RESOURCE_KEY]);

        $services->set('sulu_product.current_variant_provider')
            ->class(CurrentVariantProvider::class)
            ->args([
                new Reference('request_stack'),
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_aggregator'),
                $variantRouting,
            ]);

        $services->set('sulu_product.product_localizations_resolver')
            ->class(ProductLocalizationsResolver::class)
            ->args([
                new Reference('sulu_content.route_localizations_resolver'),
                new Reference('sulu_product.current_variant_provider'),
                $variantRouting,
            ])
            ->tag('sulu_content.content_localizations_resolver', ['resource_key' => ProductInterface::RESOURCE_KEY]);

        $services->set('sulu_product.admin_product_index_listener')
            ->class(AdminProductIndexListener::class)
            ->args([
                new Reference('sulu_message_bus'),
            ])
            ->tag('kernel.event_listener', ['event' => ProductCreatedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductModifiedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductRemovedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductRestoredEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductTranslationRestoredEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductTranslationAddedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductTranslationRemovedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductTranslationCopiedEvent::class, 'method' => 'onProductChanged']);

        $services->set('sulu_product.admin_product_reindex_provider')
            ->class(AdminProductReindexProvider::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                tagged_iterator('sulu_product.admin_product_reindex_provider_enhancer'),
            ])
            ->tag('cmsig_seal.reindex_provider');

        $services->set('sulu_product.website_product_index_listener')
            ->class(WebsiteProductIndexListener::class)
            ->args([
                new Reference('sulu_message_bus'),
            ])
            ->tag('kernel.event_listener', ['event' => ProductWorkflowTransitionAppliedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductRemovedEvent::class, 'method' => 'onProductChanged'])
            ->tag('kernel.event_listener', ['event' => ProductTranslationRemovedEvent::class, 'method' => 'onProductChanged']);

        $builder->registerForAutoconfiguration(AdminProductReindexProviderEnhancerInterface::class)
            ->addTag('sulu_product.admin_product_reindex_provider_enhancer');

        $builder->registerForAutoconfiguration(WebsiteProductReindexProviderEnhancerInterface::class)
            ->addTag('sulu_product.website_product_reindex_provider_enhancer');

        $services->set('sulu_product.website_product_reindex_content_enhancer')
            ->class(WebsiteProductReindexContentEnhancer::class)
            ->args([
                new Reference('sulu_admin.form_metadata_provider'),
            ])
            ->tag('sulu_product.website_product_reindex_provider_enhancer');

        $services->set('sulu_product.website_product_reindex_excerpt_enhancer')
            ->class(WebsiteProductReindexExcerptEnhancer::class)
            ->tag('sulu_product.website_product_reindex_provider_enhancer');

        $services->set('sulu_product.website_product_reindex_taxonomy_enhancer')
            ->class(WebsiteProductReindexTaxonomyEnhancer::class)
            ->tag('sulu_product.website_product_reindex_provider_enhancer');

        // Registered after the content and excerpt enhancers, so its image is only the fallback.
        $services->set('sulu_product.website_product_details_reindex_provider_enhancer')
            ->class(WebsiteProductDetailsReindexProviderEnhancer::class)
            ->tag('sulu_product.website_product_reindex_provider_enhancer');

        $services->set('sulu_product.website_product_reindex_provider')
            ->class(WebsiteProductReindexProvider::class)
            ->args([
                new Reference('doctrine.orm.entity_manager'),
                tagged_iterator('sulu_product.website_product_reindex_provider_enhancer'),
            ])
            ->tag('cmsig_seal.reindex_provider');

        if ($search['website']['additional_product_filters']) {
            $services->set('sulu_product.website_product_attributes_reindex_provider_enhancer')
                ->class(WebsiteProductAttributesReindexProviderEnhancer::class)
                ->args([
                    new Reference('doctrine.orm.entity_manager'),
                    new Reference('sulu_product.measurement_registry'),
                ])
                ->tag('sulu_product.website_product_reindex_provider_enhancer')
                ->tag('kernel.reset', ['method' => 'reset']);

            $services->set('sulu_product.product_schema_loader')
                ->class(ProductSchemaLoader::class)
                ->decorate('cmsig_seal.schema_loader.default')
                ->args([
                    new Reference('.inner'),
                    new Reference('doctrine.orm.entity_manager'),
                ]);
        }

        // The AI tools are plain #[AsTool] classes that need no symfony/ai-agent to load or run, so they
        // are always registered and a consumer such as an MCP tool can reuse them. Only the tag is optional.
        $services->set('sulu_product.product_url_generator')
            ->class(ProductUrlGenerator::class)
            ->args([new Reference('sulu_route.route_generator')]);

        $aiTools = [
            'sulu_product.ai_get_products' => [GetProducts::class, [
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.product_url_generator'),
            ]],
            'sulu_product.ai_get_attributes' => [GetAttributes::class, [
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu_product.measurement_registry'),
            ]],
            'sulu_product.ai_get_attribute_values' => [GetAttributeValues::class, [
                new Reference('sulu_product.attribute_repository'),
                new Reference(ProductAttributeValueRepositoryInterface::class),
                new Reference('sulu_product.product_attribute_value_formatter'),
                new Reference('sulu_product.attribute_value_converter'),
            ]],
            'sulu_product.ai_search_products_by_attributes' => [SearchProductsByAttributes::class, [
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.attribute_repository'),
                new Reference('sulu_product.product_url_generator'),
            ]],
            'sulu_product.ai_get_product_details' => [GetProductDetails::class, [
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.product_attribute_value_formatter'),
                new Reference('sulu_product.attribute_value_converter'),
                new Reference('sulu_product.product_url_generator'),
            ]],
            'sulu_product.ai_get_related_products' => [GetRelatedProducts::class, [
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.association_type_registry'),
                new Reference('sulu_product.product_url_generator'),
            ]],
        ];

        $aiAgentAvailable = ContainerBuilder::willBeAvailable('symfony/ai-agent', AsTool::class, ['sulu/product-bundle']);

        foreach ($aiTools as $serviceId => [$toolClass, $arguments]) {
            $service = $services->set($serviceId)->class($toolClass)->args($arguments);

            if ($aiAgentAvailable) {
                $attribute = (new \ReflectionClass($toolClass))->getAttributes(AsTool::class)[0]->newInstance();
                $service->tag('ai.tool', [
                    'name' => $attribute->name,
                    'description' => $attribute->description,
                    'method' => $attribute->method,
                ]);
            }
        }

        // Only checks that sulu/mcp-bundle is installed. Up to 1.0.0-RC3 it ships its own
        // sulu_product_* tools, which would clash by name, so composer.json conflicts with those.
        if (ContainerBuilder::willBeAvailable('sulu/mcp-bundle', ContentTypeExtensionInterface::class, ['sulu/product-bundle'])) {
            $this->registerMcpIntegration($services, $variantRouting);
        }
    }

    private function registerMcpIntegration(ServicesConfigurator $services, VariantRoutingEnum $variantRouting): void
    {
        $services->set('sulu_product.mcp_content_type_extension')
            ->class(ProductContentTypeExtension::class)
            ->args([new Reference('sulu_product.product_repository')])
            ->tag('sulu_mcp.content_type_extension');

        $services->set('sulu_product.mcp_variant_parent_resolver')
            ->class(VariantParentResolver::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.product_family_repository'),
            ]);

        $services->set('sulu_product.mcp_association_resolver')
            ->class(ProductAssociationResolver::class)
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.association_type_registry'),
            ]);

        $services->set('sulu_product.mcp_project_locales')
            ->class(ProjectLocales::class)
            ->arg('$webspaceManager', new Reference('sulu_core.webspace.webspace_manager'));

        $services->set('sulu_product.mcp_url_helper')
            ->class(ProductUrlHelper::class)
            ->arg('$routeType', '%sulu_product.route.type%')
            ->arg('$routeParams', '%sulu_product.route.params%')
            ->arg('$resourceLocatorGenerator', new Reference('sulu_route.resource_locator_generator'))
            ->arg('$formMetadataProvider', new Reference('sulu_admin.form_metadata_provider'));

        $services->set('sulu_product.mcp_completeness_checker')
            ->class(ProductCompletenessChecker::class)
            ->arg('$formMetadataProvider', new Reference('sulu_admin.form_metadata_provider'))
            ->arg('$webspaceManager', new Reference('sulu_core.webspace.webspace_manager'))
            ->arg('$urlHelper', new Reference('sulu_product.mcp_url_helper'))
            ->arg('$variantRouting', $variantRouting);

        // The tag is explicit because SuluMcpBundle's instanceof rule does not reach this file.
        // sulu_admin.view_registry only exists in the admin container.
        foreach ([
            'sulu_product.mcp_admin_link_provider_product' => McpProductAdminLinkProvider::class,
            'sulu_product.mcp_admin_link_provider_product_variant' => McpProductVariantAdminLinkProvider::class,
        ] as $adminLinkProviderId => $adminLinkProvider) {
            $services->set($adminLinkProviderId)
                ->class($adminLinkProvider)
                ->arg('$viewRegistry', new Reference('sulu_admin.view_registry'))
                ->tag('sulu_mcp.admin_link_provider')
                ->tag('sulu.context', ['context' => 'admin']);
        }

        // autoconfigure() is what picks up #[McpTool]; this bundle does not enable it by default.
        $services->set('sulu_product.mcp_tool_product_get')
            ->class(ProductGetTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_product.mcp_completeness_checker'),
                new Reference('sulu_product.mcp_project_locales'),
            ]);

        $services->set('sulu_product.mcp_tool_product_association_type_list')
            ->class(ProductAssociationTypeListTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.association_type_registry'),
                new Reference('translator'),
            ]);

        $services->set('sulu_product.mcp_tool_product_list')
            ->class(ProductListTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_manager'),
            ]);

        $services->set('sulu_product.mcp_tool_product_create')
            ->class(ProductCreateTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_message_bus'),
                new Reference('sulu_content.content_manager'),
                new Reference(ContentMetadataMapper::class),
                new Reference(BlockDataValidator::class),
                new Reference('sulu_admin.block_id_generator'),
                new Reference(AdminLinkGeneratorInterface::class),
                new Reference('sulu_product.mcp_association_resolver'),
                new Reference('sulu_product.mcp_completeness_checker'),
                new Reference('sulu_product.mcp_url_helper'),
                new Reference('sulu_product.mcp_project_locales'),
                $variantRouting,
            ]);

        $services->set('sulu_product.mcp_tool_product_update')
            ->class(ProductUpdateTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_message_bus'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_product.product_repository'),
                new Reference(ContentMetadataMapper::class),
                new Reference(BlockDataValidator::class),
                new Reference('sulu_admin.block_id_generator'),
                new Reference(AdminLinkGeneratorInterface::class),
                new Reference('sulu_product.mcp_association_resolver'),
                new Reference('sulu_product.mcp_completeness_checker'),
                new Reference('sulu_product.mcp_url_helper'),
                new Reference('sulu_product.mcp_project_locales'),
                $variantRouting,
            ]);

        $services->set('sulu_product.mcp_tool_product_variant_list')
            ->class(ProductVariantListTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_content.content_manager'),
            ]);

        $services->set('sulu_product.mcp_tool_product_variant_create')
            ->class(ProductVariantCreateTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_message_bus'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_product.mcp_variant_parent_resolver'),
                new Reference(AdminLinkGeneratorInterface::class),
                new Reference('sulu_product.mcp_project_locales'),
                new Reference('sulu_product.mcp_url_helper'),
                $variantRouting,
            ]);

        $services->set('sulu_product.mcp_tool_product_variant_update')
            ->class(ProductVariantUpdateTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_message_bus'),
                new Reference('sulu_content.content_manager'),
                new Reference('sulu_product.product_repository'),
                new Reference('sulu_product.mcp_variant_parent_resolver'),
                new Reference(AdminLinkGeneratorInterface::class),
                new Reference('sulu_product.mcp_project_locales'),
            ]);

        $services->set('sulu_product.mcp_tool_product_family_list')
            ->class(ProductFamilyListTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.product_family_repository'),
                new Reference('sulu_core.list_builder.field_descriptor_factory'),
                new Reference('sulu_core.doctrine_list_builder_factory'),
            ]);

        $services->set('sulu_product.mcp_tool_attribute_list')
            ->class(AttributeListTool::class)
            ->autoconfigure()
            ->args([
                new Reference('sulu_product.attribute_repository'),
            ]);

        $services->set('sulu_product.mcp_tool_get_products')
            ->class(McpGetProductsTool::class)
            ->autoconfigure()
            ->arg('$getProducts', new Reference('sulu_product.ai_get_products'));

        $services->set('sulu_product.mcp_tool_attribute_value_list')
            ->class(AttributeValueListTool::class)
            ->autoconfigure()
            ->arg('$getAttributeValues', new Reference('sulu_product.ai_get_attribute_values'));

        $services->set('sulu_product.mcp_tool_search_products_by_attributes')
            ->class(McpSearchProductsByAttributesTool::class)
            ->autoconfigure()
            ->arg('$searchProductsByAttributes', new Reference('sulu_product.ai_search_products_by_attributes'));
    }

    /**
     * @internal this method is not part of the public API and should only be called by the Symfony framework classes
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig(
            'sulu_product',
            [
                'variants' => [
                    'properties' => self::DEFAULT_VARIANT_PROPERTIES,
                ],
            ],
        );
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig(
                'doctrine_migrations',
                [
                    'migrations_paths' => [
                        'Sulu\\Product\\Migrations' => \dirname(__DIR__, 4) . '/migrations',
                    ],
                ],
            );
        }

        if ($builder->hasExtension('sulu_admin')) {
            $builder->prependExtensionConfig(
                'sulu_admin',
                [
                    'lists' => [
                        'directories' => [
                            \dirname(__DIR__, 4) . '/config/lists',
                        ],
                    ],
                    'forms' => [
                        'directories' => [
                            \dirname(__DIR__, 4) . '/config/forms',
                        ],
                    ],
                    'templates' => [
                        ProductInterface::TEMPLATE_TYPE => [
                            'default_type' => 'product',
                            'directories' => [
                                'app' => '%kernel.project_dir%/config/templates/products',
                            ],
                        ],
                    ],
                    'resources' => [
                        ProductInterface::RESOURCE_KEY => [
                            'routes' => [
                                'list' => 'sulu_product.get_products',
                                'detail' => 'sulu_product.get_product',
                            ],
                            // Workflow transitions and their requests are authorized against it.
                            'security_context' => ProductAdmin::SECURITY_CONTEXT,
                            // Deep links, e.g. in notifications, open the product edit view.
                            'views' => [
                                'detail' => ProductAdmin::EDIT_TABS_VIEW,
                            ],
                        ],
                        // The core toolbar actions of the Documents tab list and delete it, the way they do for contacts.
                        'product_media' => [
                            'routes' => [
                                'list' => 'sulu_product.get_product_medias',
                                'detail' => 'sulu_product.delete_product_media',
                            ],
                        ],
                        ProductInterface::LIST_KEY_VERSIONS => [
                            'routes' => [
                                'list' => 'sulu_product.get_product_versions',
                                'detail' => 'sulu_product.get_product',
                            ],
                        ],
                        'product_variants' => [
                            'routes' => [
                                'list' => 'sulu_product.get_product_variants',
                                'detail' => 'sulu_product.get_product_variant',
                            ],
                        ],
                        'attributes' => [
                            'routes' => [
                                'list' => 'sulu_product.get_attributes',
                                'detail' => 'sulu_product.get_attribute',
                            ],
                        ],
                        'attribute_groups' => [
                            'routes' => [
                                'list' => 'sulu_product.get_attribute_groups',
                                'detail' => 'sulu_product.get_attribute_group',
                            ],
                        ],
                        'measurement_families' => [
                            'routes' => [
                                'list' => 'sulu_product.get_measurement_families',
                                'detail' => 'sulu_product.get_measurement_family',
                            ],
                        ],
                        'measurement_units' => [
                            'routes' => [
                                'list' => 'sulu_product.get_measurement_units',
                                'detail' => 'sulu_product.get_measurement_unit',
                            ],
                        ],
                        'product_families' => [
                            'routes' => [
                                'list' => 'sulu_product.get_product_families',
                                'detail' => 'sulu_product.get_product_family',
                            ],
                        ],
                    ],
                    'field_type_options' => [
                        'selection' => [
                            'product_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => ProductInterface::RESOURCE_KEY,
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => ProductInterface::LIST_KEY,
                                        'display_properties' => ['name'],
                                        'icon' => 'su-industry',
                                        'label' => 'sulu_product.selection_label',
                                        'overlay_title' => 'sulu_product.selection_overlay_title',
                                    ],
                                ],
                            ],
                            'product_family_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => 'product_families',
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => 'product_families',
                                        'display_properties' => ['name'],
                                        'icon' => 'su-tag',
                                        'label' => 'sulu_product.product_family_selection_label',
                                        'overlay_title' => 'sulu_product.select_product_families',
                                    ],
                                ],
                            ],
                        ],
                        'single_selection' => [
                            'single_product_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => ProductInterface::RESOURCE_KEY,
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => ProductInterface::LIST_KEY,
                                        // the selected item is loaded from the detail endpoint, which has no `name`
                                        'display_properties' => ['title'],
                                        'empty_text' => 'sulu_product.no_product_selected',
                                        'icon' => 'su-industry',
                                        'overlay_title' => 'sulu_product.single_selection_overlay_title',
                                    ],
                                ],
                            ],
                            'single_attribute_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => 'attributes',
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => 'attributes',
                                        'display_properties' => ['name'],
                                        'empty_text' => 'sulu_product.no_attribute_selected',
                                        'icon' => 'su-tag',
                                        'overlay_title' => 'sulu_product.select_attribute',
                                    ],
                                ],
                            ],
                            'single_product_family_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => 'product_families',
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => 'product_families',
                                        'display_properties' => ['name'],
                                        'empty_text' => 'sulu_product.no_product_family_selected',
                                        'icon' => 'su-tag',
                                        'overlay_title' => 'sulu_product.select_product_family',
                                    ],
                                ],
                            ],
                            'single_attribute_group_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => 'attribute_groups',
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => 'attribute_groups',
                                        'display_properties' => ['name'],
                                        'empty_text' => 'sulu_product.no_attribute_group_selected',
                                        'icon' => 'su-tag',
                                        'overlay_title' => 'sulu_product.attribute_groups',
                                    ],
                                ],
                            ],
                            'single_measurement_family_selection' => [
                                'default_type' => 'single_select',
                                'resource_key' => 'measurement_families',
                                'types' => [
                                    'single_select' => [
                                        'display_property' => 'title',
                                        'id_property' => 'id',
                                        'overlay_title' => 'sulu_product.measurement_family',
                                    ],
                                ],
                            ],
                            'single_measurement_unit_selection' => [
                                'default_type' => 'list_overlay',
                                'resource_key' => 'measurement_units',
                                'types' => [
                                    'list_overlay' => [
                                        'adapter' => 'table',
                                        'list_key' => 'measurement_units',
                                        'display_properties' => ['title'],
                                        'empty_text' => 'sulu_product.no_unit_selected',
                                        'icon' => 'su-search',
                                        'overlay_title' => 'sulu_product.select_unit',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            );
        }

        if ($builder->hasExtension('fos_rest')) {
            $builder->prependExtensionConfig(
                'fos_rest',
                [
                    'exception' => [
                        'codes' => [
                            AttributeGroupNotFoundException::class => 404,
                            AttributeKeyNotUniqueException::class => 409,
                            ProductFamilyKeyNotUniqueException::class => 409,
                            ProductVariantParentNotFoundException::class => 409,
                        ],
                    ],
                ],
            );
        }

        if ($builder->hasExtension('doctrine')) {
            $builder->prependExtensionConfig(
                'doctrine',
                [
                    'orm' => [
                        'mappings' => [
                            'SuluProduct' => [
                                'type' => 'xml',
                                'prefix' => 'Sulu\Product\Domain\Model',
                                'dir' => \dirname(__DIR__, 4) . '/config/doctrine/Product',
                                'alias' => 'SuluProduct',
                                'is_bundle' => false,
                                'mapping' => true,
                            ],
                        ],
                    ],
                ],
            );
        }

        if ($builder->hasExtension('sulu_search')) {
            $suluSearchConfigs = $builder->getExtensionConfig('sulu_search');

            foreach ($suluSearchConfigs as $suluSearchConfig) {
                if (\is_array($suluSearchConfig) && isset($suluSearchConfig['website']) && \is_array($suluSearchConfig['website']) && isset($suluSearchConfig['website']['indexes'])) {
                    $builder->prependExtensionConfig(
                        'sulu_search',
                        [
                            'website' => [
                                'indexes' => [
                                    ProductInterface::RESOURCE_KEY => ProductInterface::RESOURCE_KEY . '_published',
                                ],
                            ],
                        ],
                    );
                }
            }
        }

        if ($builder->hasExtension('sulu_search')) {
            $builder->prependExtensionConfig(
                'sulu_search',
                [
                    'admin' => [
                        'resources' => [
                            ProductInterface::RESOURCE_KEY => [
                                'name' => 'sulu_product.products',
                                'icon' => 'su-industry',
                                'route' => [
                                    'name' => ProductAdmin::EDIT_TABS_VIEW . '.details',
                                    'resultToRoute' => [
                                        'resourceId' => 'id',
                                        'locale' => 'locale',
                                    ],
                                ],
                                'securityContext' => ProductAdmin::SECURITY_CONTEXT,
                            ],
                        ],
                    ],
                ],
            );
        }
    }

    /**
     * @internal this method is not part of the public API and should only be called by the Symfony framework classes
     */
    public function getPath(): string
    {
        return \dirname(__DIR__, 4); // target the root of the library where config, src, ... is located
    }

    /**
     * @internal this method is not part of the public API and should only be called by the Symfony framework classes
     */
    public function build(ContainerBuilder $container): void
    {
        $this->buildPersistence([
            ProductInterface::class => 'sulu.model.product.class',
            ProductDimensionContentInterface::class => 'sulu.model.product_content.class',
            ProductAttributeValueInterface::class => ProductAttributeValue::class,
            ProductAssociationInterface::class => ProductAssociation::class,
            AttributeInterface::class => Attribute::class,
            AttributeTranslationInterface::class => AttributeTranslation::class,
            AttributeOptionInterface::class => AttributeOption::class,
            AttributeOptionTranslationInterface::class => AttributeOptionTranslation::class,
            AttributeGroupInterface::class => AttributeGroup::class,
            AttributeGroupTranslationInterface::class => AttributeGroupTranslation::class,
            ProductFamilyInterface::class => ProductFamily::class,
            ProductFamilyTranslationInterface::class => ProductFamilyTranslation::class,
            ProductFamilyAttributeInterface::class => ProductFamilyAttribute::class,
        ], $container);
    }
}
