<?php

namespace App\Http\Requests\Incentives;

use Illuminate\Foundation\Http\FormRequest;

class AdminIncentivesSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by route middleware (auth:sanctum + role:super-admin)
    }

    public function rules(): array
    {
        return [
            'months' => ['nullable', 'array', 'max:12'],
            'months.*' => ['date_format:Y-m'],
            'all' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            'activity' => ['nullable', 'boolean'],
        ];
    }
}
