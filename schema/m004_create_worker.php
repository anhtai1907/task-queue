<?php

/**
 * Migration: Create worker table.
 *
 * Registry of available workers in the cluster.
 * Used for load balancing and worker status tracking.
 */
class m004_create_worker extends CDbMigration
{
    public function up()
    {
        $this->createTable('worker', [
            'id'             => 'pk NOT NULL AUTO_INCREMENT',
            'name'           => 'varchar(255) NOT NULL',
            'description'    => 'varchar(1024) DEFAULT NULL',
            'host'           => 'varchar(255) DEFAULT NULL',
            'process_id'     => 'int(11) DEFAULT NULL',
            'running_status' => 'tinyint(2) DEFAULT 0',
            'running_tasks'  => 'int(11) DEFAULT 0',
            'auto_start'     => 'tinyint(1) DEFAULT 0',
            'status'         => 'tinyint(2) DEFAULT 1',
            'created_on'     => 'datetime NULL DEFAULT NULL',
            'updated_on'     => 'datetime NULL DEFAULT NULL',
            'created_by'     => 'int(11) NULL DEFAULT NULL',
            'updated_by'     => 'int(11) NULL DEFAULT NULL',
        ]);

        // Unique index: Worker lookup by name
        $this->createIndex('idx_worker_name', 'worker', 'name', true);

        // Index: Active worker query
        // SELECT * FROM worker WHERE status = 1
        $this->createIndex('idx_worker_status', 'worker', 'status');
    }

    public function down()
    {
        $this->dropTable('worker');
    }
}
