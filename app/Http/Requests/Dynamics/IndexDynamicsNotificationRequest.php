<?php

namespace App\Http\Requests\Dynamics;

use Illuminate\Foundation\Http\FormRequest;

class IndexDynamicsNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // authorization handled by route middleware (permission:notifications.send)
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'category' => ['nullable', 'string', 'max:100'],
            'current_page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
