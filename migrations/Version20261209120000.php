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

final class Version20261209120000 extends AbstractMigration
{
    private const ATTRIBUTES_TABLE = 'pr_attributes';

    private const TRASH_TABLE = 'tr_trash_items';

    private const RENAMES = [
        'text' => 'text_single_line',
        'text_area' => 'text_multi_line',
        'options' => 'option_single',
        'multi_options' => 'option_multi',
        'range' => 'number_range',
    ];

    public function getDescription(): string
    {
        return 'Rename the product attribute types text, text_area, options, multi_options and range';
    }

    public function up(Schema $schema): void
    {
        $this->renameTypes($schema, self::RENAMES);
    }

    public function down(Schema $schema): void
    {
        $this->renameTypes($schema, \array_flip(self::RENAMES));
    }

    /**
     * @param array<string, string> $renames
     */
    private function renameTypes(Schema $schema, array $renames): void
    {
        if ($schema->hasTable(self::ATTRIBUTES_TABLE)) {
            foreach ($renames as $from => $to) {
                $this->addSql('UPDATE ' . self::ATTRIBUTES_TABLE . ' SET type = ? WHERE type = ?', [$to, $from]);
            }
        }

        if (!$schema->hasTable(self::TRASH_TABLE)) {
            return;
        }

        // A trashed attribute keeps its type in the restore data; decoded in PHP, because JSON functions differ per platform.
        // The alias keeps the key lower case, as PostgreSQL folds unquoted identifiers.
        $trashItems = $this->connection->fetchAllAssociative(
            'SELECT id, restoreData AS restore_data FROM ' . self::TRASH_TABLE . ' WHERE resourceKey = ?',
            ['attributes'],
        );

        foreach ($trashItems as $trashItem) {
            $restoreData = \is_string($trashItem['restore_data']) ? \json_decode($trashItem['restore_data'], true) : null;
            $type = \is_array($restoreData) ? ($restoreData['type'] ?? null) : null;
            if (!\is_string($type) || !isset($renames[$type])) {
                continue;
            }

            $restoreData['type'] = $renames[$type];
            $this->addSql(
                'UPDATE ' . self::TRASH_TABLE . ' SET restoreData = ? WHERE id = ?',
                [\json_encode($restoreData, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), $trashItem['id']],
            );
        }
    }
}
