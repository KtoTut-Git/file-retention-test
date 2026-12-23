<?php

namespace App\Http\Requests;

use App\Rules\AllowedDocument;
use Illuminate\Foundation\Http\FormRequest;

class UploadFileRequest extends FormRequest
{
    public const MAX_SIZE_KB = 10240;

    public function rules(): array
    {
        return [
            'file' => ['bail', 'required', 'file', 'max:'.self::MAX_SIZE_KB, new AllowedDocument()],
        ];
    }

    public function messages(): array
    {
        return [
            'file.max' => 'The file must not be larger than 10 MB.',
        ];
    }
}
