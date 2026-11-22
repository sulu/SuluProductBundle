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

namespace Sulu\Product\Tests\Unit\Infrastructure\Sulu\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductExcerptFormMetadataVisitor;

#[CoversClass(ProductExcerptFormMetadataVisitor::class)]
class ProductExcerptFormMetadataVisitorTest extends TestCase
{
    public function testLocksTheMainCategoryInTheExcerptCategories(): void
    {
        [$form, $field] = $this->createForm('content_excerpt');

        (new ProductExcerptFormMetadataVisitor())->visitFormMetadata($form, 'en', ['productExcerpt' => 'true']);

        $options = $field->getOptions();
        $this->assertSame('id == mainCategory', $options['item_disabled_condition']->getValue());

        $properties = $options['resource_store_properties_to_item_condition']->getValue();
        $this->assertIsArray($properties);
        $this->assertCount(1, $properties);
        $this->assertSame('mainCategory', $properties[0]->getName());
        $this->assertSame('mainCategory', $properties[0]->getValue());
    }

    public function testIgnoresAnExcerptWithoutTheProductOption(): void
    {
        [$form, $field] = $this->createForm('content_excerpt');

        (new ProductExcerptFormMetadataVisitor())->visitFormMetadata($form, 'en');
        (new ProductExcerptFormMetadataVisitor())->visitFormMetadata($form, 'en', ['productExcerpt' => 'false']);

        $this->assertSame([], $field->getOptions());
    }

    public function testIgnoresOtherForms(): void
    {
        [$form, $field] = $this->createForm('product_details');

        (new ProductExcerptFormMetadataVisitor())->visitFormMetadata($form, 'en', ['productExcerpt' => 'true']);

        $this->assertSame([], $field->getOptions());
    }

    public function testIgnoresAFormWithoutTheField(): void
    {
        $form = new FormMetadata();
        $form->setKey('content_excerpt');

        (new ProductExcerptFormMetadataVisitor())->visitFormMetadata($form, 'en', ['productExcerpt' => 'true']);

        $this->assertSame([], $form->getItems());
    }

    /**
     * @return array{FormMetadata, FieldMetadata}
     */
    private function createForm(string $key): array
    {
        $field = new FieldMetadata('excerptCategories');
        $field->setType('category_selection');

        $form = new FormMetadata();
        $form->setKey($key);
        $form->addItem($field);

        return [$form, $field];
    }
}
