<?php

namespace App\Modules\Execution\Models;

use App\Modules\Execution\Enums\TaskLabel;
use Database\Factories\Execution\TaskLabelRecordFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The `task_labels` table: the `system_label` of one task for one user (P5-O1).
 */
#[Table(name: 'task_labels')]
#[DateFormat('Y-m-d H:i:s.u')]
#[Fillable(['plan_component_id', 'user_id', 'label', 'set_at'])]
#[UseFactory(TaskLabelRecordFactory::class)]
class TaskLabelRecord extends Model
{
    /** @use HasFactory<TaskLabelRecordFactory> */
    use HasFactory;

    /**
     * The table has no `created_at` column.
     *
     * @var string|null
     */
    public const CREATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'label' => TaskLabel::class,
            'set_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
