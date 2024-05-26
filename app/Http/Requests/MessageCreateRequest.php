<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MessageCreateRequest extends FormRequest
{

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message_content' => ['required', 'string'],
            'end_at' => ['nullable', 'string', 'required_with:is_hatched', 'regex:/^(?:[01]\d|2[0-3])[0-5]\d$/'],
            'is_hatched' => ['nullable', 'bool', 'required_with:end_at']
        ];
    }
}
