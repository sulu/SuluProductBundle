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

namespace Sulu\Product\Infrastructure\Sulu\Search\Visitor;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Product\Application\Attribute\AttributeValueConverter;
use Sulu\Product\Domain\Measurement\MeasurementRegistry;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\ProductAttributeValue;
use Sulu\Product\Domain\Model\ProductAttributeValueInterface;
use Sulu\Product\Domain\Value\ProductFamilyAttributeModeEnum;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Filter fields and attribute text of a product; definitions load once per run, values per batch.
 *
 * @phpstan-type ValueRow array{
 *     optionKey: string|null,
 *     number: float|null,
 *     text: string|null,
 *     mode: ProductFamilyAttributeModeEnum|null,
 * }
 * @phpstan-type AttributeDefinition array{
 *     key: string,
 *     type: string,
 *     filterable: bool,
 *     labels: array<string, string>,
 *     defaultLocale: string|null,
 *     unit: string|null,
 *     min: float|null,
 *     max: float|null,
 *     options: array<string, array<string, string>>,
 * }
 *
 * @internal this class is internal no backwards compatibility promise is given for this class
 *           use Symfony Dependency Injection to override or create your own enhancer instead
 */
final class WebsiteProductAttributesReindexProviderEnhancer implements WebsiteProductReindexProviderEnhancerInterface, ResetInterface
{
    public const FIELD = 'product';
    public const PRODUCT_FAMILY_KEY_FIELD = 'productFamilyKey';
    public const TEXT_VALUES_FIELD = 'attributes_text_values';
    public const NUMERIC_VALUES_FIELD = 'attributes_numeric_values';

    /**
     * Stored for the open side of a range whose attribute has no min or max. The 32-bit integer
     * limits, because a float holds them exactly, unlike PHP_INT_MAX.
     */
    public const RANGE_OPEN_MIN = -2147483648.0;
    public const RANGE_OPEN_MAX = 2147483647.0;

    private const UNLOCALIZED = '';

    private const EMPTY_ROW = ['optionKey' => null, 'number' => null, 'text' => null, 'mode' => null];

    /**
     * @var array<string, array<string, array<string, array<string, ValueRow>>>> product id => locale => attribute uuid => value key => row
     */
    private array $attributeValues = [];

    /**
     * @var array<string, AttributeDefinition>|null attribute uuid => definition
     */
    private ?array $attributeDefinitions = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MeasurementRegistry $measurementRegistry,
    ) {
    }

    /**
     * Prefixes the value with its attribute key, so options and boolean attributes share one field.
     */
    public static function textValue(string $attributeKey, string $value): string
    {
        return self::sanitize($attributeKey) . ':' . $value;
    }

    public static function numericField(string $attributeKey): string
    {
        return self::sanitize($attributeKey);
    }

    /**
     * Word characters starting with a letter, the only field names every engine accepts.
     */
    private static function sanitize(string $key): string
    {
        $name = (string) \preg_replace('/[^A-Za-z0-9_]/', '_', $key);

        return 1 === \preg_match('/^[A-Za-z]/', $name) ? $name : 'a_' . $name;
    }

    public function reset(): void
    {
        $this->attributeValues = [];
        $this->attributeDefinitions = null;
    }

    public function enhanceQuery(QueryBuilder $queryBuilder): void
    {
        $this->attributeValues = $this->loadAttributeValues($this->loadBatchProductIds($queryBuilder));
    }

    public function enhanceDocument(array $queryResult, array $document): array
    {
        /** @var string $productId */
        $productId = $queryResult['productId'];
        /** @var string $locale */
        $locale = $queryResult['locale'];
        /** @var string|null $parentId */
        $parentId = $queryResult['parentId'];
        /** @var list<string> $content */
        $content = $document['content'];

        $textValues = [];
        $numericValues = [];

        foreach ($this->mergedAttributeValues($productId, $parentId, $locale) as $attributeUuid => $rows) {
            $attribute = $this->getAttributeDefinitions()[$attributeUuid] ?? null;
            if (null === $attribute) {
                continue;
            }

            $key = $attribute['key'];
            $filterable = $attribute['filterable'];
            $display = null;
            $valueRow = $rows[ProductAttributeValueInterface::DEFAULT_VALUE_KEY] ?? self::EMPTY_ROW;
            switch ($attribute['type']) {
                case AttributeInterface::TYPE_NUMBER:
                    if (null !== $valueRow['number']) {
                        if ($filterable) {
                            $numericValues[self::numericField($key)] = [$valueRow['number']];
                        }
                        $display = $this->formatNumber($valueRow['number'], $attribute['unit']);
                    }
                    break;
                case AttributeInterface::TYPE_NUMBER_RANGE:
                    $from = $rows['from']['number'] ?? null;
                    $to = $rows['to']['number'] ?? null;
                    if ($filterable && (null !== $from || null !== $to)) {
                        $numericValues[self::numericField($key)] = $this->rangeBounds($from ?? $attribute['min'], $to ?? $attribute['max']);
                    }
                    $display = $this->formatRange($from, $to, $attribute['unit']);
                    break;
                case AttributeInterface::TYPE_DATE:
                    if (null !== $valueRow['number']) {
                        if ($filterable) {
                            $numericValues[self::numericField($key)] = [$valueRow['number']];
                        }
                        $display = (new \DateTimeImmutable('@' . (int) $valueRow['number']))->format(AttributeValueConverter::DATE_FORMAT);
                    }
                    break;
                case AttributeInterface::TYPE_OPTION_SINGLE:
                    if (null !== $valueRow['optionKey']) {
                        if ($filterable) {
                            $textValues[] = self::textValue($key, $valueRow['optionKey']);
                        }
                        $display = $this->translate($attribute['options'][$valueRow['optionKey']] ?? [], $locale, $attribute['defaultLocale']) ?? $valueRow['optionKey'];
                    }
                    break;
                case AttributeInterface::TYPE_OPTION_MULTI:
                    $names = [];
                    foreach ($rows as $optionRow) {
                        if (null === $optionRow['optionKey']) {
                            continue;
                        }

                        if ($filterable) {
                            $textValues[] = self::textValue($key, $optionRow['optionKey']);
                        }
                        $names[] = $this->translate($attribute['options'][$optionRow['optionKey']] ?? [], $locale, $attribute['defaultLocale']) ?? $optionRow['optionKey'];
                    }
                    $display = [] !== $names ? \implode(', ', $names) : null;
                    break;
                case AttributeInterface::TYPE_TEXT_SINGLE_LINE:
                case AttributeInterface::TYPE_TEXT_MULTI_LINE:
                    $display = $valueRow['text'];
                    break;
                case AttributeInterface::TYPE_BOOLEAN:
                    if (null !== $valueRow['number']) {
                        $isTrue = 0.0 !== $valueRow['number'];
                        if ($filterable) {
                            $textValues[] = self::textValue($key, $isTrue ? AttributeValueConverter::TRUE : AttributeValueConverter::FALSE);
                        }
                        // Only yes adds the label, so a search for it does not find the products answered with no.
                        if ($isTrue) {
                            $content[] = $this->translate($attribute['labels'], $locale, $attribute['defaultLocale']) ?? $key;
                        }
                    }
                    break;
            }

            if (null !== $display) {
                $label = $this->translate($attribute['labels'], $locale, $attribute['defaultLocale']) ?? $key;
                $content[] = $label . ': ' . $display;
            }
        }

        // Selected by the details enhancer, which always runs.
        $productFamilyKey = $queryResult['productFamilyKey'] ?? null;

        $document['content'] = \array_values(\array_unique($content));
        $document[self::FIELD] = [
            self::PRODUCT_FAMILY_KEY_FIELD => \is_string($productFamilyKey) ? $productFamilyKey : '',
            self::TEXT_VALUES_FIELD => \array_values(\array_unique($textValues)),
            self::NUMERIC_VALUES_FIELD => $numericValues,
        ];

        return $document;
    }

    private function formatNumber(float $number, ?string $unit): string
    {
        $display = \rtrim(\rtrim(\number_format($number, 10, '.', ''), '0'), '.');

        return null !== $unit ? $display . ' ' . $unit : $display;
    }

    /**
     * Both bounds in one multi-valued field: `field <= x AND field >= x` then matches a range
     * containing x, and `field <= b AND field >= a` one overlapping a to b. An open side takes the
     * attribute's min or max, without one RANGE_OPEN_MIN or RANGE_OPEN_MAX.
     *
     * @return array{float, float}
     */
    private function rangeBounds(?float $from, ?float $to): array
    {
        return [$from ?? self::RANGE_OPEN_MIN, $to ?? self::RANGE_OPEN_MAX];
    }

    /**
     * "from – to", or "≥ from" / "≤ to" for a range open on one side, like the website renders it.
     */
    private function formatRange(?float $from, ?float $to, ?string $unit): ?string
    {
        $display = match (true) {
            null !== $from && null !== $to => $this->formatNumber($from, null) . ' – ' . $this->formatNumber($to, null),
            null !== $from => '≥ ' . $this->formatNumber($from, null),
            null !== $to => '≤ ' . $this->formatNumber($to, null),
            default => null,
        };

        return null !== $display && null !== $unit ? $display . ' ' . $unit : $display;
    }

    /**
     * @return array<string, array<string, ValueRow>> attribute uuid => value key => row
     */
    private function mergedAttributeValues(string $productId, ?string $parentId, string $locale): array
    {
        $merged = $this->productAttributeValues($productId, $locale);
        foreach (null !== $parentId ? $this->productAttributeValues($parentId, $locale) : [] as $attributeUuid => $rows) {
            if (ProductFamilyAttributeModeEnum::VARIANT_SPECIFIC !== \array_values($rows)[0]['mode'] && !isset($merged[$attributeUuid])) {
                $merged[$attributeUuid] = $rows;
            }
        }

        return $merged;
    }

    /**
     * @return array<string, array<string, ValueRow>> attribute uuid => value key => row
     */
    private function productAttributeValues(string $productId, string $locale): array
    {
        $attributeValues = $this->attributeValues[$productId] ?? [];

        return \array_replace($attributeValues[self::UNLOCALIZED] ?? [], $attributeValues[$locale] ?? []);
    }

    /**
     * @param array<string, string> $translations locale => text
     */
    private function translate(array $translations, string $locale, ?string $defaultLocale): ?string
    {
        return $translations[$locale] ?? (null !== $defaultLocale ? $translations[$defaultLocale] ?? null : null);
    }

    /**
     * The batch's products and their parents; the provider limits the query to the batch.
     *
     * @return list<string>
     */
    private function loadBatchProductIds(QueryBuilder $queryBuilder): array
    {
        /** @var list<array{productId: string, parentId: string|null}> $rows */
        $rows = (clone $queryBuilder)
            ->select('product.uuid AS productId', 'IDENTITY(product.parent) AS parentId')
            ->getQuery()
            ->getArrayResult();

        return \array_values(\array_unique(\array_filter(\array_merge(
            \array_column($rows, 'productId'),
            \array_column($rows, 'parentId'),
        ))));
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, array<string, array<string, array<string, ValueRow>>>> product id => locale => attribute uuid => value key => row
     */
    private function loadAttributeValues(array $productIds): array
    {
        /** @var iterable<array{productId: string, locale: string|null, attributeUuid: string, valueKey: string, optionKey: string|null, number: float|null, text: string|null, mode: ProductFamilyAttributeModeEnum|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->from(ProductAttributeValue::class, 'value')
            ->innerJoin('value.productDimensionContent', 'dimensionContent')
            ->leftJoin('value.productFamilyAttribute', 'familyAttribute')
            ->leftJoin('value.attributeOption', 'attributeOption')
            ->select('IDENTITY(dimensionContent.product) AS productId')
            ->addSelect('dimensionContent.locale')
            ->addSelect('IDENTITY(value.attribute) AS attributeUuid')
            ->addSelect('value.valueKey')
            ->addSelect('attributeOption.key AS optionKey')
            ->addSelect('value.number')
            ->addSelect('value.text')
            ->addSelect('familyAttribute.mode')
            ->where('dimensionContent.stage = :stage')
            ->andWhere('dimensionContent.version = :version')
            ->andWhere('dimensionContent.product IN (:productIds)')
            ->setParameter('stage', DimensionContentInterface::STAGE_LIVE)
            ->setParameter('version', DimensionContentInterface::CURRENT_VERSION)
            ->setParameter('productIds', $productIds)
            ->getQuery()
            ->toIterable();

        $attributeValues = [];
        foreach ($rows as $row) {
            $text = \is_string($row['text']) ? \trim($row['text']) : '';
            $attributeValues[$row['productId']][$row['locale'] ?? self::UNLOCALIZED][$row['attributeUuid']][$row['valueKey']] = [
                'optionKey' => $row['optionKey'],
                'number' => $row['number'],
                'text' => '' !== $text ? $text : null,
                'mode' => $row['mode'],
            ];
        }

        return $attributeValues;
    }

    /**
     * @return array<string, AttributeDefinition> attribute uuid => definition
     */
    private function getAttributeDefinitions(): array
    {
        if (null !== $this->attributeDefinitions) {
            return $this->attributeDefinitions;
        }

        /** @var list<array{attributeUuid: string, locale: string, name: string}> $labelRows */
        $labelRows = $this->entityManager->createQueryBuilder()
            ->from(Attribute::class, 'attribute')
            ->innerJoin('attribute.translations', 'translation')
            ->select('attribute.uuid AS attributeUuid', 'translation.locale', 'translation.name')
            ->getQuery()
            ->getArrayResult();
        $labels = [];
        foreach ($labelRows as $row) {
            $labels[$row['attributeUuid']][$row['locale']] = $row['name'];
        }

        /** @var list<array{attributeUuid: string, optionKey: string, locale: string, name: string}> $optionRows */
        $optionRows = $this->entityManager->createQueryBuilder()
            ->from(AttributeOption::class, 'option')
            ->innerJoin('option.translations', 'translation')
            ->select('IDENTITY(option.attribute) AS attributeUuid', 'option.key AS optionKey', 'translation.locale', 'translation.name')
            ->getQuery()
            ->getArrayResult();
        $options = [];
        foreach ($optionRows as $row) {
            $options[$row['attributeUuid']][$row['optionKey']][$row['locale']] = $row['name'];
        }

        /** @var list<array{uuid: string, key: string, type: string, filterable: bool, config: array<string, mixed>, defaultLocale: string|null}> $attributeRows */
        $attributeRows = $this->entityManager->createQueryBuilder()
            ->from(Attribute::class, 'attribute')
            ->select('attribute.uuid', 'attribute.key', 'attribute.type', 'attribute.filterable', 'attribute.config', 'attribute.defaultLocale')
            ->getQuery()
            ->getArrayResult();

        $this->attributeDefinitions = [];
        foreach ($attributeRows as $row) {
            $unitKey = $row['config']['unit'] ?? null;
            $min = $row['config']['min'] ?? null;
            $max = $row['config']['max'] ?? null;
            $this->attributeDefinitions[$row['uuid']] = [
                'key' => $row['key'],
                'type' => $row['type'],
                'filterable' => $row['filterable'],
                'labels' => $labels[$row['uuid']] ?? [],
                'defaultLocale' => $row['defaultLocale'],
                'unit' => \is_string($unitKey) ? $this->measurementRegistry->findUnit($unitKey)?->getSymbol() : null,
                'min' => \is_numeric($min) ? (float) $min : null,
                'max' => \is_numeric($max) ? (float) $max : null,
                'options' => $options[$row['uuid']] ?? [],
            ];
        }

        return $this->attributeDefinitions;
    }
}
