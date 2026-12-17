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
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversClass;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Product\Migrations\Version20261217120000;

#[CoversClass(Version20261217120000::class)]
class Version20261217120000Test extends SuluTestCase
{
    private const DOCUMENTS_TABLE = 'pr_product_dimension_content_documents';

    protected function tearDown(): void
    {
        // the other tests need the table, whatever this test left behind
        if (!$this->getConnection()->createSchemaManager()->tablesExist([self::DOCUMENTS_TABLE])) {
            $this->migrate('up');
        }

        parent::tearDown();
    }

    public function testTheBundleRegistersTheMigration(): void
    {
        self::assertTrue($this->getDependencyFactory()->getMigrationRepository()->hasMigration(Version20261217120000::class));
    }

    public function testCreatesAndDropsTheDocumentsTable(): void
    {
        $schemaManager = $this->getConnection()->createSchemaManager();

        $this->migrate('down');
        self::assertFalse($schemaManager->tablesExist([self::DOCUMENTS_TABLE]));

        $this->migrate('up');
        self::assertTrue($schemaManager->tablesExist([self::DOCUMENTS_TABLE]));

        $entityManager = self::getEntityManager();
        $schemaDifference = (new SchemaTool($entityManager))->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());
        self::assertSame([], \array_values(\array_filter(
            $schemaDifference,
            static fn (string $statement): bool => \str_contains($statement, self::DOCUMENTS_TABLE),
        )));
    }

    public function testLeavesAnExistingDocumentsTableAlone(): void
    {
        self::assertSame([], $this->migrate('up'));
    }

    /**
     * @return string[] the statements it ran
     */
    private function migrate(string $direction): array
    {
        $migration = $this->getDependencyFactory()->getMigrationFactory()->createVersion(Version20261217120000::class);
        $connection = $this->getConnection();
        $schemaManager = $connection->createSchemaManager();
        $fromSchema = $schemaManager->introspectSchema();
        $toSchema = clone $fromSchema;
        'up' === $direction ? $migration->up($toSchema) : $migration->down($toSchema);

        $statements = $connection->getDatabasePlatform()->getAlterSchemaSQL(
            $schemaManager->createComparator()->compareSchemas($fromSchema, $toSchema),
        );
        foreach ($statements as $statement) {
            $connection->executeStatement($statement);
        }

        return $statements;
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
