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

namespace Sulu\Product\Application\AttributeType;

use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Product\Domain\Model\AttributeInterface;

final class OptionMultiAttributeType implements AttributeTypeInterface, FormattableAttributeTypeInterface
{
    public function __construct(
        private readonly OptionSingleAttributeType $singleSelectAttributeType,
    ) {
    }

    public function getKey(): string
    {
        return AttributeInterface::TYPE_OPTION_MULTI;
    }

    public function configureForm(FormMetadata $form, AttributeInterface $attribute, string $locale): void
    {
        $this->singleSelectAttributeType->configureForm($form, $attribute, $locale);
    }

    public function formatValue(AttributeInterface $attribute, mixed $value, string $locale): ?string
    {
        if (!\is_array($value)) {
            return null;
        }

        $names = \array_filter(
            \array_map(fn (mixed $optionKey): ?string => $this->singleSelectAttributeType->formatValue($attribute, $optionKey, $locale), $value),
            static fn (?string $name): bool => null !== $name,
        );

        return [] === $names ? null : \implode(', ', $names);
    }

    public function hasDisplayFormat(): bool
    {
        return false;
    }
}
