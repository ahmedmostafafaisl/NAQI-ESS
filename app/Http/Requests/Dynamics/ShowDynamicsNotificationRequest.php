<?php

namespace App\Http\Requests\Dynamics;

use Illuminate\Foundation\Http\FormRequest;

class ShowDynamicsNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
        ];
    }
}
