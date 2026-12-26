<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Drops the redundant `gf_folders_folder_id` unique index: `folder_id` is the
 * table's primary key already. The index only ever existed on upgraded
 * instances — the migration adding it runs before the one creating the table
 * on fresh installs — so `db:schema:check` reports it as unexpected.
 */
#[DropIndex('group_folders', IndexType::UNIQUE, 'folder_id is already the primary key')]
class Version2300000Date20261220120000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('group_folders')) {
			return null;
		}

		$table = $schema->getTable('group_folders');
		if ($table->hasIndex('gf_folders_folder_id')) {
			$table->dropIndex('gf_folders_folder_id');
			return $schema;
		}

		return null;
	}
}
