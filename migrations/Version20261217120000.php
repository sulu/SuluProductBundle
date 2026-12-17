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

namespace Sulu\Product\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217120000 extends AbstractMigration
{
    private const DOCUMENTS_TABLE = 'pr_product_dimension_content_documents';

    private const DIMENSION_CONTENTS_TABLE = 'pr_product_dimension_contents';

    public function getDescription(): string
    {
        return 'Add the documents of products to their dimension contents';
    }

    public function up(Schema $schema): void
    {
        // A project that updated its schema from the mapping has the table, a new one creates it with the product tables.
        if ($schema->hasTable(self::DOCUMENTS_TABLE) || !$schema->hasTable(self::DIMENSION_CONTENTS_TABLE)) {
            return;
        }

        $table = $schema->createTable(self::DOCUMENTS_TABLE);
        $table->addColumn('dimension_content_id', 'integer');
        $table->addColumn('media_id', 'integer');
        $table->setPrimaryKey(['dimension_content_id', 'media_id']);
        $table->addIndex(['dimension_content_id'], 'IDX_C2C4C5533DD285');
        $table->addIndex(['media_id'], 'IDX_C2C4C553EA9FDD75');
        $table->addForeignKeyConstraint(self::DIMENSION_CONTENTS_TABLE, ['dimension_content_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_C2C4C5533DD285');
        $table->addForeignKeyConstraint('me_media', ['media_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_C2C4C553EA9FDD75');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable(self::DOCUMENTS_TABLE)) {
            $schema->dropTable(self::DOCUMENTS_TABLE);
        }
    }
}
