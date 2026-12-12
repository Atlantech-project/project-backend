<?php

namespace App\Modules\Baplie\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of `POST /api/v1/baplie-files` (P3-H1, FR-BQ-01): a multipart upload. Size and extensions follow CT-12 (10 MB;
 * `.edi`, `.txt`, `.baplie`). `berthing_request_id` is optional: without it the file header chooses the request
 * (P3-H2, DEC-64). Whether the request is still open is checked by `BaplieUploadService` under its lock.
 */
class StoreBaplieFileRequest extends FormRequest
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
        return [
            'file' => ['required', 'file', 'max:10240', 'extensions:edi,txt,baplie'],
            'berthing_request_id' => ['sometimes', 'integer', 'exists:berthing_requests,id'],
        ];
    }
}
