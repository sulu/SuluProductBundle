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

namespace Sulu\Product\Domain\Model;

use Sulu\Component\Persistence\Model\AuditableInterface;

interface AttributeInterface extends AuditableInterface
{
    public const TYPE_NUMBER = 'number';
    public const TYPE_TEXT_SINGLE_LINE = 'text_single_line';
    public const TYPE_TEXT_MULTI_LINE = 'text_multi_line';
    public const TYPE_OPTION_SINGLE = 'option_single';
    public const TYPE_DATE = 'date';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_NUMBER_RANGE = 'number_range';
    public const TYPE_OPTION_MULTI = 'option_multi';

    public const RESOURCE_KEY = 'attributes';
    public const FORM_KEY = 'attribute_details';
    public const LIST_KEY = 'attributes';

    public function getUuid(): string;

    public function getExternalIdentifier(): ?string;

    public function setExternalIdentifier(?string $externalIdentifier): self;

    public function getKey(): string;

    public function setKey(string $key): self;

    public function getType(): string;

    public function setType(string $type): self;

    public function getTranslation(string $locale): ?AttributeTranslationInterface;

    /** @return iterable<AttributeTranslationInterface> */
    public function getTranslations(): iterable;

    public function addTranslation(AttributeTranslationInterface $translation): self;

    public function removeTranslation(AttributeTranslationInterface $translation): self;

    /** @return AttributeOptionInterface[] */
    public function getOptions(): array;

    public function getOption(string $key): ?AttributeOptionInterface;

    public function addOption(AttributeOptionInterface $option): self;

    public function removeOption(AttributeOptionInterface $option): self;

    public function getPosition(): int;

    public function setPosition(int $position): self;

    public function getGroup(): AttributeGroupInterface;

    public function setGroup(AttributeGroupInterface $group): self;

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array;

    /**
     * @param array<string, mixed> $config
     */
    public function setConfig(array $config): self;

    public function isLocalized(): bool;

    public function setLocalized(bool $localized): self;

    public function isFilterable(): bool;

    public function setFilterable(bool $filterable): self;

    public function getDefaultLocale(): ?string;

    public function setDefaultLocale(string $defaultLocale): self;
}
