<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MessageRoomCreateOrEnterRequest extends FormRequest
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
            'room_name' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:4', 'max:8'],
            // 房號還沒人開時才看:帶 true 才開房(決策 7vsz-4f)
            'create' => ['sometimes', 'boolean'],
            // 成員進有密碼的房時的 passkey 回應(navigator.credentials.get 的結果)
            'credential' => ['sometimes', 'array'],
        ];
    }
}
