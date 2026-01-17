<?php

/**
 * Migration: Create data_collector table.
 *
 * Configuration table for collector pipelines.
 * Defines scripts, retry policies, and execution parameters.
 *
 * Note: Retry configuration is stored in the JSON `config` column
 * rather than separate columns, allowing flexible extension.
 */
class m003_create_data_collector extends CDbMigration
{
    public function up()
    {
        $this->createTable('data_collector', [
            'id'                    => 'pk NOT NULL AUTO_INCREMENT',
            'collector_name'        => 'varchar(255) NOT NULL',
            'index_name'            => 'varchar(255) NOT NULL',
            'collector_script'      => 'text DEFAULT NULL',
            'collector_script_type' => 'varchar(20) DEFAULT NULL',
            'run_types'             => 'varchar(50) DEFAULT NULL',
            'data_paths'            => 'varchar(255) DEFAULT NULL',
            'delete_query'          => 'text DEFAULT NULL',
            'config'                => 'text DEFAULT NULL',
            'status'                => 'tinyint(2) NULL DEFAULT 1',
            'created_on'            => 'datetime NULL DEFAULT NULL',
            'updated_on'            => 'datetime NULL DEFAULT NULL',
            'created_by'            => 'int(11) NULL DEFAULT NULL',
            'updated_by'            => 'int(11) NULL DEFAULT NULL',
        ]);

        // Unique index: Collector lookup by name
        $this->createIndex('idx_data_collector_name', 'data_collector', 'collector_name', true);
    }

    public function down()
    {
        $this->dropTable('data_collector');
    }
}
