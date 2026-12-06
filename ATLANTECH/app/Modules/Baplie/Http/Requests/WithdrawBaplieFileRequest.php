<?php

namespace App\Modules\Baplie\Http\Requests;

use App\Modules\Shared\Support\VersionToken;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/baplie-files/{baplieFile}/withdraw` (P3-H5): only the file's `version`.
 */
class WithdrawBaplieFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['version' => VersionToken::rules()];
    }
}
