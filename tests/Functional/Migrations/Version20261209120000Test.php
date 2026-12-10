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

namespace Sulu\Product\Tests\Functional\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Product\Domain\Model\AttributeInterface;
use Sulu\Product\Infrastructure\Symfony\HttpKernel\SuluProductBundle;
use Sulu\Product\Migrations\Version20261209120000;
use Sulu\Product\Tests\Functional\Infrastructure\Sulu\Trash\TrashTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

#[CoversClass(SuluProductBundle::class)]
class Version20261209120000Test extends SuluTestCase
{
    use TrashTestTrait;

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );

        self::purgeDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    public function testTheBundleRegistersItsMigrations(): void
    {
        self::assertTrue($this->getDependencyFactory()->getMigrationRepository()->hasMigration(Version20261209120000::class));
    }

    public function testRenamesTheTypesOfAttributesAndTrashedAttributes(): void
    {
        $groupId = $this->postForId('/admin/api/attribute-groups.json?locale=en', ['name' => 'Physical']);
        $attributeIds = [];
        foreach (['text_single_line', 'text_multi_line', 'option_single', 'option_multi', 'number_range', 'number'] as $type) {
            $attributeIds[$type] = $this->postForId('/admin/api/attributes.json?locale=en', [
                'key' => 'attribute_' . $type,
                'name' => $type,
                'type' => $type,
                'group' => $groupId,
            ]);
        }
        $this->client->request('DELETE', '/admin/api/attributes/' . $attributeIds['option_single'] . '.json');
        $this->assertHttpStatusCode(204, $this->client->getResponse());
        $trashItemId = $this->findTrashItemId(AttributeInterface::RESOURCE_KEY, $attributeIds['option_single']);

        $this->migrate('down');
        self::assertSame(
            ['text_single_line' => 'text', 'text_multi_line' => 'text_area', 'option_multi' => 'multi_options', 'number_range' => 'range', 'number' => 'number'],
            $this->findAttributeTypes($attributeIds),
        );
        self::assertSame('options', $this->findTrashedType($trashItemId));

        $this->migrate('up');
        self::assertSame(
            ['text_single_line' => 'text_single_line', 'text_multi_line' => 'text_multi_line', 'option_multi' => 'option_multi', 'number_range' => 'number_range', 'number' => 'number'],
            $this->findAttributeTypes($attributeIds),
        );
        self::assertSame('option_single', $this->findTrashedType($trashItemId));
    }

    private function migrate(string $direction): void
    {
        $migration = $this->getDependencyFactory()->getMigrationFactory()->createVersion(Version20261209120000::class);
        $schema = $this->getConnection()->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $this->getConnection()->executeStatement($query->getStatement(), \array_values($query->getParameters()));
        }
    }

    /**
     * @param array<string, string> $attributeIds
     *
     * @return array<string, string>
     */
    private function findAttributeTypes(array $attributeIds): array
    {
        $types = [];
        foreach ($attributeIds as $name => $uuid) {
            $type = $this->getConnection()->fetchOne('SELECT type FROM pr_attributes WHERE uuid = ?', [$uuid]);
            if (\is_string($type)) {
                $types[$name] = $type;
            }
        }

        return $types;
    }

    private function findTrashedType(int $trashItemId): mixed
    {
        $json = $this->getConnection()->fetchOne('SELECT restoreData FROM tr_trash_items WHERE id = ?', [$trashItemId]);
        $restoreData = \is_string($json) ? \json_decode($json, true) : null;

        return \is_array($restoreData) ? ($restoreData['type'] ?? null) : null;
    }

    private function getDependencyFactory(): DependencyFactory
    {
        /** @var DependencyFactory */
        return self::getContainer()->get('doctrine.migrations.dependency_factory');
    }

    private function getConnection(): Connection
    {
        return self::getEntityManager()->getConnection();
    }
}
