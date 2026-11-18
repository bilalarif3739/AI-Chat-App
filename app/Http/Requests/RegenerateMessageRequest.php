<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegenerateMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'model' => ['sometimes', 'string', 'max:255'],
            'temperature' => ['sometimes', 'numeric', 'between:0,2'],
        ];
    }
}
