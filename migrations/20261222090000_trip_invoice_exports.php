<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class TripInvoiceExports extends AbstractMigration
{
    public function change(): void
    {
        $this->table('trip_invoice_exports')
            ->addColumn('trip_id', 'integer')
            ->addColumn('address', 'text')
            ->addColumn('source_key', 'text')
            ->addColumn('actor_id', 'integer')
            ->addColumn('created_at', 'text')
            ->addColumn('invoice_id', 'text', ['null' => true])
            ->addIndex(['trip_id','source_key'], ['unique' => true])
            ->addIndex(['trip_id','address'])
            ->create();
    }
}
