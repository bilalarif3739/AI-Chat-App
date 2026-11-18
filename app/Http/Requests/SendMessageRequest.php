<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:100000'],
            'model' => ['required', 'string', 'max:255'],
            'temperature' => ['sometimes', 'numeric', 'between:0,2'],
        ];
    }
}
