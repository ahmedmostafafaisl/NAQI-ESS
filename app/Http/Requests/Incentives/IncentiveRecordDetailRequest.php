<?php

namespace App\Http\Requests\Incentives;

use App\Http\Requests\Dynamics\BaseDynamicsRequest;

class IncentiveRecordDetailRequest extends BaseDynamicsRequest
{
    protected function additionalRules(): array
    {
        return [
            'record_id' => ['required', 'string', 'max:191'],
        ];
    }
}
