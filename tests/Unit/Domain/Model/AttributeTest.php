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

namespace Sulu\Product\Tests\Unit\Domain\Model;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Persistence\Model\AuditableInterface;
use Sulu\Product\Domain\Model\Attribute;
use Sulu\Product\Domain\Model\AttributeGroup;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Domain\Model\AttributeOption;
use Sulu\Product\Domain\Model\AttributeTranslation;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(Attribute::class)]
class AttributeTest extends TestCase
{
    public function testConstructorDefaults(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertTrue(Uuid::isValid($attribute->getUuid()));
        $this->assertSame(AttributeInterface::TYPE_NUMBER, $attribute->getType());
        $this->assertSame([], $attribute->getOptions());
        $this->assertNull($attribute->getTranslation('en'));
    }

    public function testConstructorGeneratesUuidV7WhenNoneProvided(): void
    {
        $attribute = new Attribute(new AttributeGroup());

        $this->assertTrue(Uuid::isValid($attribute->getUuid()));
        $this->assertInstanceOf(UuidV7::class, Uuid::fromString($attribute->getUuid()));
    }

    public function testConstructorAcceptsProvidedUuid(): void
    {
        $uuid = Uuid::v7()->toRfc4122();

        $this->assertSame($uuid, (new Attribute(new AttributeGroup(), $uuid))->getUuid());
    }

    public function testSetExternalIdentifierIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame($attribute, $attribute->setExternalIdentifier('ext-123'));
        $this->assertSame('ext-123', $attribute->getExternalIdentifier());
        $attribute->setExternalIdentifier(null);
        $this->assertNull($attribute->getExternalIdentifier());
    }

    public function testSetKeyIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame($attribute, $attribute->setKey('color'));
        $this->assertSame('color', $attribute->getKey());
    }

    public function testSetTypeIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame($attribute, $attribute->setType(AttributeInterface::TYPE_TEXT_SINGLE_LINE));
        $this->assertSame(AttributeInterface::TYPE_TEXT_SINGLE_LINE, $attribute->getType());
    }

    public function testConfigDefaultsToEmptyArray(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame([], $attribute->getConfig());
    }

    public function testSetConfigIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $config = ['measurementFamily' => 'weight', 'unit' => 'KILOGRAM'];
        $this->assertSame($attribute, $attribute->setConfig($config));
        $this->assertSame($config, $attribute->getConfig());
    }

    public function testSetConfigReplacesPreviousValue(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $attribute->setConfig(['min' => 1.0, 'max' => 50.0]);
        $attribute->setConfig([]);
        $this->assertSame([], $attribute->getConfig());
    }

    public function testGetTranslationByExplicitLocale(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $en = new AttributeTranslation($attribute, 'en', 'Color');
        $de = new AttributeTranslation($attribute, 'de', 'Farbe');
        $attribute->addTranslation($en);
        $attribute->addTranslation($de);

        $this->assertSame($en, $attribute->getTranslation('en'));
        $this->assertSame($de, $attribute->getTranslation('de'));
        $this->assertNull($attribute->getTranslation('fr'));
        $this->assertSame([$en, $de], \iterator_to_array($attribute->getTranslations(), false));
    }

    public function testAddTranslationIsFluentAndDeduplicates(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $translation = new AttributeTranslation($attribute, 'en', 'Color');

        $this->assertSame($attribute, $attribute->addTranslation($translation));
        $attribute->addTranslation($translation);

        // Adding same instance twice should not duplicate; only one translation lookup
        $this->assertSame($translation, $attribute->getTranslation('en'));
    }

    public function testRemoveTranslationIsFluent(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $translation = new AttributeTranslation($attribute, 'en', 'Color');
        $attribute->addTranslation($translation);

        $this->assertSame($attribute, $attribute->removeTranslation($translation));
        $this->assertNull($attribute->getTranslation('en'));
    }

    public function testGetOptionsReturnsArray(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $option = new AttributeOption($attribute, 'red');

        $attribute->addOption($option);

        $this->assertSame([$option], $attribute->getOptions());
    }

    public function testGetOptionByKey(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $red = new AttributeOption($attribute, 'red');
        $blue = new AttributeOption($attribute, 'blue');
        $attribute->addOption($red);
        $attribute->addOption($blue);

        $this->assertSame($red, $attribute->getOption('red'));
        $this->assertSame($blue, $attribute->getOption('blue'));
        $this->assertNull($attribute->getOption('green'));
    }

    public function testAddOptionIsFluentAndDeduplicates(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $option = new AttributeOption($attribute, 'red');

        $this->assertSame($attribute, $attribute->addOption($option));
        $attribute->addOption($option);

        $this->assertCount(1, $attribute->getOptions());
    }

    public function testRemoveOptionIsFluent(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $option = new AttributeOption($attribute, 'red');
        $attribute->addOption($option);

        $this->assertSame($attribute, $attribute->removeOption($option));
        $this->assertCount(0, $attribute->getOptions());
    }

    public function testSetGroupIsFluentAndStores(): void
    {
        $originalGroup = new AttributeGroup();
        $newGroup = new AttributeGroup();
        $attribute = new Attribute($originalGroup);

        $this->assertSame($attribute, $attribute->setGroup($newGroup));
        $this->assertSame($newGroup, $attribute->getGroup());
    }

    public function testImplementsAuditableInterface(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(AuditableInterface::class, $attribute);
    }

    public function testIsLocalizedDefaultsFalse(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertFalse($attribute->isLocalized());
    }

    public function testSetLocalizedIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame($attribute, $attribute->setLocalized(true));
        $this->assertTrue($attribute->isLocalized());
        $attribute->setLocalized(false);
        $this->assertFalse($attribute->isLocalized());
    }

    public function testIsFilterableDefaultsFalse(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertFalse($attribute->isFilterable());
    }

    public function testSetFilterableIsFluentAndStores(): void
    {
        $attribute = new Attribute(new AttributeGroup());
        $this->assertSame($attribute, $attribute->setFilterable(true));
        $this->assertTrue($attribute->isFilterable());
        $attribute->setFilterable(false);
        $this->assertFalse($attribute->isFilterable());
    }
}
