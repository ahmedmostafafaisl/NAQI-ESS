<?php

namespace App\Http\Requests\Incentives;

use App\Http\Requests\Dynamics\BaseDynamicsRequest;
use Carbon\CarbonImmutable;

/**
 * Either `month`, or `from` + `to` (YYYY-MM, inclusive, max 12 months —
 * same limit as Naqi). Neither = the current month (Riyadh time).
 */
class IncentiveRecordsRequest extends BaseDynamicsRequest
{
    public const MAX_MONTHS = 12;

    protected function additionalRules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m', 'required_with:to', 'prohibits:month'],
            'to' => ['nullable', 'date_format:Y-m', 'required_with:from', 'after_or_equal:from'],
            'program' => ['nullable', 'in:sales,maintenance'],
            'approval_statuses' => ['nullable', 'array'],
            'approval_statuses.*' => ['in:none,mgr,q,ceo,final,paid,rej,blocked'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->filled('from') && $this->filled('to') && count($this->months()) > self::MAX_MONTHS) {
                $validator->errors()->add('to', __('api.incentives.range_too_long', ['max' => self::MAX_MONTHS]));
            }
        });
    }

    /** @return string[] the requested months, oldest first. */
    public function months(): array
    {
        $tz = config('services.naqi_incentives.timezone', 'Asia/Riyadh');

        if ($this->filled('month')) {
            return [$this->input('month')];
        }

        if (! $this->filled('from')) {
            return [CarbonImmutable::now($tz)->format('Y-m')];
        }

        $months = [];
        $cursor = CarbonImmutable::createFromFormat('Y-m-d', $this->input('from').'-01', $tz);
        $end = CarbonImmutable::createFromFormat('Y-m-d', $this->input('to').'-01', $tz);

        while ($cursor->lessThanOrEqualTo($end) && count($months) <= self::MAX_MONTHS) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->addMonthNoOverflow();
        }

        return $months;
    }
}
