<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TelegramIncomingEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'channel_id' => ['required', 'string', 'max:64'],
            'message' => ['nullable', 'string', 'max:4096'],
            'message_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
