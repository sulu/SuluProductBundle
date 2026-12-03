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

namespace Sulu\Product\Infrastructure\Sulu\Admin;

use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadataVisitorInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\OptionMetadata;

/**
 * Locks the main category in the excerpt categories of a product: the selection disables its row and the admin
 * takes the main category from the form. The server keeps it in the excerpt categories as well, this only shows it.
 *
 * @internal
 */
class ProductExcerptFormMetadataVisitor implements FormMetadataVisitorInterface
{
    /**
     * The excerpt form is shared by all content types, the excerpt view of a product sends this option.
     */
    public const METADATA_OPTION = 'productExcerpt';

    private const FORM_KEY = 'content_excerpt';

    private const FIELD_NAME = 'excerptCategories';

    public function visitFormMetadata(FormMetadata $formMetadata, string $locale, array $metadataOptions = []): void
    {
        if (self::FORM_KEY !== $formMetadata->getKey()
            || !\filter_var($metadataOptions[self::METADATA_OPTION] ?? false, \FILTER_VALIDATE_BOOLEAN)
        ) {
            return;
        }

        $field = $formMetadata->getItems()[self::FIELD_NAME] ?? null;
        if (!$field instanceof FieldMetadata) {
            return;
        }

        $condition = new OptionMetadata();
        $condition->setName('item_disabled_condition');
        $condition->setValue('id == mainCategory');
        $field->addOption($condition);

        $mainCategory = new OptionMetadata();
        $mainCategory->setName('mainCategory');
        $mainCategory->setValue('mainCategory');

        $properties = new OptionMetadata();
        $properties->setName('resource_store_properties_to_item_condition');
        $properties->setType(OptionMetadata::TYPE_COLLECTION);
        $properties->addValueOption($mainCategory);
        $field->addOption($properties);
    }
}
