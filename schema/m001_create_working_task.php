<?php

/**
 * Migration: Create working_task table.
 *
 * Core table for active tasks being processed by the queue system.
 * This is the primary table for task lifecycle management.
 */
class m001_create_working_task extends CDbMigration
{
    public function up()
    {
        $this->createTable('working_task', [
            'id'              => 'pk NOT NULL AUTO_INCREMENT',
            'collector_id'    => 'int(11) NOT NULL',
            'worker_name'     => 'varchar(255) NOT NULL',
            'instance_id'     => 'varchar(255) DEFAULT NULL',
            'action_stack_id' => 'varchar(255) DEFAULT NULL',
            'form_family'     => 'varchar(255) DEFAULT NULL',
            'index_name'      => 'varchar(255) DEFAULT NULL',
            'run_type'        => 'varchar(20) DEFAULT NULL',
            'retry_count'     => 'int(11) DEFAULT 0',
            'meta'            => 'text DEFAULT NULL',
            'start_time'      => 'datetime NULL DEFAULT NULL',
            'solving_at'      => 'datetime NULL DEFAULT NULL',
            'end_time'        => 'datetime NULL DEFAULT NULL',
            'status'          => 'tinyint(2) NULL DEFAULT 0',
            'created_on'      => 'datetime NULL DEFAULT NULL',
            'updated_on'      => 'datetime NULL DEFAULT NULL',
            'created_by'      => 'int(11) NULL DEFAULT NULL',
            'updated_by'      => 'int(11) NULL DEFAULT NULL',
        ]);

        // Index: Recovery query pattern
        // SELECT * FROM working_task WHERE status IN (0,-2,-3) AND updated_on < ? ORDER BY updated_on
        $this->createIndex('idx_working_task_recovery', 'working_task', ['status', 'updated_on']);

        // Index: Worker load query
        // SELECT COUNT(*) FROM working_task WHERE worker_name = ? AND status = -2
        $this->createIndex('idx_working_task_worker_load', 'working_task', ['worker_name', 'status']);
    }

    public function down()
    {
        $this->dropTable('working_task');
    }
}
