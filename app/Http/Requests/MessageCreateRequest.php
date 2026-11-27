<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 一則內容:文字或一個檔案,兩者擇一(決策 2vsz-2i)。
 * 檔案任何類型都收,所以只驗大小,不驗副檔名或類型。
 */
class MessageCreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message_content' => [
                'required_without:file', 'prohibits:file', 'nullable', 'string',
                'max:'.config('uploads.max_text_characters'),
            ],
            'file' => [
                'required_without:message_content', 'file',
                'max:'.config('uploads.max_file_kilobytes'),
            ],
        ];
    }
}
