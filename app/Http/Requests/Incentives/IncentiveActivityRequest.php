<?php

namespace App\Http\Requests\Incentives;

use App\Http\Requests\Dynamics\BaseDynamicsRequest;
use Carbon\CarbonImmutable;

/**
 * from/to inclusive days (Naqi: max 366, from 2026-01-01, no future days).
 * Defaults: current month to today. grain: day (default) | week | month.
 */
class IncentiveActivityRequest extends BaseDynamicsRequest
{
    public const MAX_DAYS = 366;

    protected function additionalRules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'grain' => ['nullable', 'in:day,week,month'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->filled('from') && $this->filled('to')
                && (int) abs(CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($this->input('to')))) + 1 > self::MAX_DAYS) {
                $validator->errors()->add('to', __('api.incentives.days_range_too_long', ['max' => self::MAX_DAYS]));
            }
        });
    }

    /** @return array{0:string,1:string} */
    public function range(): array
    {
        if ($this->filled('from')) {
            return [$this->input('from'), $this->input('to')];
        }

        $today = CarbonImmutable::now(config('services.naqi_incentives.timezone', 'Asia/Riyadh'));

        return [$today->startOfMonth()->toDateString(), $today->toDateString()];
    }

    public function grain(): string
    {
        return $this->input('grain', 'day');
    }
}
