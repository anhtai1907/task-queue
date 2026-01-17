<?php

/**
 * Migration: Create completed_task table.
 *
 * Audit table for successfully processed tasks.
 * Records are copied from working_task before deletion,
 * preserving the complete execution history.
 */
class m002_create_completed_task extends CDbMigration
{
    public function up()
    {
        $this->createTable('completed_task', [
            'id'              => 'int(11) NOT NULL',
            'collector_id'    => 'int(11) NOT NULL',
            'worker_name'     => 'varchar(255) NOT NULL',
            'instance_id'     => 'varchar(255) DEFAULT NULL',
            'action_stack_id' => 'varchar(255) DEFAULT NULL',
            'form_family'     => 'varchar(255) DEFAULT NULL',
            'index_name'      => 'varchar(255) DEFAULT NULL',
            'run_type'        => 'varchar(20) DEFAULT NULL',
            'retry_count'     => 'int(11) DEFAULT 0',
            'start_time'      => 'datetime NULL DEFAULT NULL',
            'solving_at'      => 'datetime NULL DEFAULT NULL',
            'end_time'        => 'datetime NULL DEFAULT NULL',
            'status'          => 'tinyint(2) NULL DEFAULT 1',
            'created_on'      => 'datetime NULL DEFAULT NULL',
            'updated_on'      => 'datetime NULL DEFAULT NULL',
            'created_by'      => 'int(11) NULL DEFAULT NULL',
            'updated_by'      => 'int(11) NULL DEFAULT NULL',
            'PRIMARY KEY (id)',
        ]);

        // Index: Audit query pattern
        // SELECT * FROM completed_task WHERE collector_id = ? ORDER BY end_time DESC
        $this->createIndex('idx_completed_task_audit', 'completed_task', ['collector_id', 'end_time']);
    }

    public function down()
    {
        $this->dropTable('completed_task');
    }
}
