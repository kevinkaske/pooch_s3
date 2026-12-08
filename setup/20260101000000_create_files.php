<?php
use Phinx\Migration\AbstractMigration;

/**
 * Copy into your app's migrations folder (rename the timestamp to now), then run
 * vendor/bin/phinx migrate. One row for each stored file. The file itself is in the bucket,
 * under storage_key.
 */
final class CreateFiles extends AbstractMigration
{
	public function change(): void
	{
		$this->table('files')
			->addColumn('owner', 'string', ['limit' => 64])
			->addColumn('storage_key', 'string', ['limit' => 255])
			->addColumn('filename', 'string', ['limit' => 255])
			->addColumn('content_type', 'string', ['limit' => 255])
			->addColumn('size', 'biginteger', ['signed' => false])
			->addColumn('created_at', 'datetime')
			->addIndex(['storage_key'], ['unique' => true])
			->addIndex(['owner'])
			->create();
	}
}
