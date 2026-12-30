<?php

namespace App\Modules\Dispatch\Http\Requests;

use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/terminals/{terminal}/supervisor-assignments` (P5-M4). Whether the person may be chosen and the tasks may
 * be changed is checked in the service, under its locks.
 */
class AssignSupervisorRequest extends FormRequest
{
    public const int MAX_TASKS = 50;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supervisor_user_id' => ['required', 'integer', 'min:1'],
            'tasks' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_TASKS],
            'tasks.*' => ['required', 'array:id,version'],
            'tasks.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'tasks.*.version' => VersionToken::rules(),
        ];
    }

    /**
     * @return list<array{id: int, version: string}>
     */
    public function tasks(): array
    {
        return array_map(fn (array $task): array => ['id' => (int) $task['id'], 'version' => $task['version']], $this->validated('tasks'));
    }
}
