<?php

namespace App\Http\Requests\Push;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PascalCase field names deliberately match what Dynamics itself sends —
 * consistent with how the rest of this codebase preserves Dynamics'
 * own casing/spelling in contract-shaped payloads (e.g. RequestTypeId,
 * VecationReq) rather than translating to snake_case at the boundary.
 */
class SendToDynamicsUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // authorization handled by route middleware (permission:notifications.send)
    }

    public function rules(): array
    {
        return [
            'Email' => ['required', 'email'],
            'Id' => ['required'],
            'RequestId' => ['required', 'string'],
            'RequestType' => ['required', 'string'],
            'WorkerRecId' => ['required'],
            'TitleEn' => ['required', 'string', 'max:255'],
            'TitleAr' => ['required', 'string', 'max:255'],
            'BodyEn' => ['required', 'string'],
            'BodyAr' => ['required', 'string'],
            'Status' => ['required'],
        ];
    }

    /** Everything except Email — Email is only used to look up the device token, never sent to the device itself. */
    public function notificationData(): array
    {
        return collect($this->validated())->except('Email')->all();
    }
}
