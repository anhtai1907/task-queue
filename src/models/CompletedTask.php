<?php

/**
 * CompletedTask - Audit record for successfully processed tasks.
 *
 * When a WorkingTask completes successfully, a corresponding CompletedTask
 * record is created for audit purposes before the working task is deleted.
 * This provides a permanent record of task execution history.
 *
 * ## Database Table: completed_task
 *
 * @property int    $id            Task ID (matches original working_task.id)
 * @property int    $collector_id  FK to data_collector table
 * @property string $worker_name   Worker that processed the task
 * @property string $form_family   Form type identifier
 * @property string $instance_id   Form instance identifier
 * @property string $action_stack_id Action center identifier
 * @property string $index_name    Target index for processed data
 * @property string $run_type      Operation type: 'insert', 'delete'
 * @property string $start_time    When task was queued
 * @property string $solving_at    When processing began
 * @property string $end_time      When processing completed
 * @property int    $retry_count   Number of retry attempts
 * @property int    $status        Final status (always STATUS_COMPLETED)
 * @property string $created_on    Record creation timestamp
 * @property string $updated_on    Record last update timestamp
 *
 * @package TaskQueue\Models
 */
class CompletedTask extends CActiveRecord
{
    /** Task completed successfully. */
    const STATUS_COMPLETED = 1;

    /**
     * Returns the database table name.
     *
     * @return string
     */
    public function tableName()
    {
        return 'completed_task';
    }

    /**
     * Returns the static model of the specified AR class.
     *
     * @param string $className Active record class name
     * @return CompletedTask
     */
    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    /**
     * Validation rules for model attributes.
     *
     * @return array
     */
    public function rules()
    {
        return [
            ['id, collector_id', 'required'],
            ['id, collector_id, retry_count, status', 'numerical', 'integerOnly' => true],
            ['worker_name, form_family, instance_id, index_name', 'length', 'max' => 255],
            ['run_type', 'length', 'max' => 20],
            ['start_time, solving_at, end_time, action_stack_id, created_on, updated_on', 'safe'],
        ];
    }

    /**
     * Relational rules.
     *
     * @return array
     */
    public function relations()
    {
        return [
            'collector' => [self::BELONGS_TO, 'DataCollector', 'collector_id'],
        ];
    }

    /**
     * Attribute labels for display.
     *
     * @return array
     */
    public function attributeLabels()
    {
        return [
            'id'           => 'Task ID',
            'collector_id' => 'Collector',
            'worker_name'  => 'Worker',
            'status'       => 'Status',
            'retry_count'  => 'Retry Count',
            'start_time'   => 'Start Time',
            'end_time'     => 'End Time',
        ];
    }
}
