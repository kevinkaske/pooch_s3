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
			//The permanent link's token while the file is shared, or null. Up to 400 characters,
			//with the longest prefix.
			->addColumn('share_token', 'string', ['limit' => 512, 'null' => true])
			->addIndex(['storage_key'], ['unique' => true])
			->addIndex(['share_token'], ['unique' => true])
			->addIndex(['owner'])
			->create();
	}
}
