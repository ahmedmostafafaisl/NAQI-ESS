<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dynamics\BaseDynamicsRequest;
use App\Http\Requests\Incentives\IncentiveActivityRequest;
use App\Http\Requests\Incentives\IncentiveMonthsRequest;
use App\Http\Requests\Incentives\IncentiveRecordDetailRequest;
use App\Http\Requests\Incentives\IncentiveRecordsRequest;
use App\Http\Resources\IncentiveActivityResource;
use App\Http\Resources\IncentiveRecordResource;
use App\Models\DynamicsUser;
use App\Models\NaqiIncentiveRecord;
use App\Repositories\Contracts\IncentiveRepositoryInterface;
use App\Repositories\Contracts\SettingRepositoryInterface;
use App\Services\DynamicsSessionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * App-facing incentives ("My Incentives"), read from OUR local copy of the
 * Naqi data — never from Naqi directly (guide, section 10: "no request to our
 * API on every app open; show from your database").
 *
 * Same calling convention as the other /dynamics endpoints: POST with
 * email + token (from auth/dynamics-login) + optional lang. Every response is
 * scoped to the caller's own personnel number (guide, section 11 / appendix B:
 * "each technician sees only their own rows").
 */
class DynamicsIncentivesController extends Controller
{
    protected const SHOW_UNAPPROVED_SETTING = 'incentives_show_unapproved';

    public function __construct(
        protected DynamicsSessionService $sessions,
        protected IncentiveRepositoryInterface $incentives,
        protected SettingRepositoryInterface $settings,
    ) {}

    /** POST /api/v1/dynamics/incentives/months */
    public function months(IncentiveMonthsRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $months = $this->incentives->monthsFor($user->personnel_number)
            ->map(fn ($row) => ['month' => $row->month, 'records_count' => (int) $row->records_count])
            ->values();

        return ApiResponse::success([
            'personnel_number' => $user->personnel_number,
            'months' => $months,
        ]);
    }

    /** POST /api/v1/dynamics/incentives */
    public function index(IncentiveRecordsRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $months = $request->months();
        $this->prepareResource();

        $records = $this->incentives->recordsFor($user->personnel_number, $months, [
            'program' => $request->validated('program'),
            'approval_statuses' => $request->validated('approval_statuses'),
        ]);

        return ApiResponse::success([
            'personnel_number' => $user->personnel_number,
            'months' => $months,
            'summary' => $this->summary($records),
            'snapshot' => $this->snapshot($months),
            'records' => IncentiveRecordResource::collection($records),
        ]);
    }

    /** POST /api/v1/dynamics/incentives/detail */
    public function show(IncentiveRecordDetailRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $record = $this->incentives->findFor($user->personnel_number, $request->validated('record_id'));

        if (! $record) {
            // Same answer whether the id doesn't exist or belongs to someone
            // else — never confirms another employee's record exists.
            return ApiResponse::error(__('api.incentives.record_not_found', [], $this->locale($request)), 404);
        }

        $this->prepareResource();

        return ApiResponse::success(new IncentiveRecordResource($record));
    }

    /** POST /api/v1/dynamics/incentives/activity */
    public function activity(IncentiveActivityRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        [$from, $to] = $request->range();
        $rows = $this->incentives->activityFor($user->personnel_number, $from, $to, $request->grain());

        return ApiResponse::success([
            'personnel_number' => $user->personnel_number,
            'from' => $from,
            'to' => $to,
            'grain' => $request->grain(),
            'rows' => IncentiveActivityResource::collection($rows),
        ]);
    }

    /** POST /api/v1/dynamics/incentives/schema — labels/units for the `values` keys. */
    public function schema(IncentiveMonthsRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $schema = $this->incentives->schema();

        if (! $schema) {
            return ApiResponse::error(__('api.incentives.not_synced_yet', [], $this->locale($request)), 503);
        }

        return ApiResponse::success([
            // Readable table of the same definitions; the full document is included for completeness.
            'reports' => $schema['x-naqi']['reports'] ?? $schema['x-naqi.reports'] ?? null,
            'schema' => $schema,
        ]);
    }

    // ---------------------------------------------------------------------

    protected function authenticate(BaseDynamicsRequest $request): DynamicsUser|JsonResponse
    {
        $result = $this->sessions->resolve($request->validated('email'), $request->validated('token'));

        if ($result['user']) {
            return $result['user'];
        }

        $status = $result['error_code'] === 'no_personnel_number' ? 403 : 401;

        return ApiResponse::error(__('api.incentives.'.$result['error_code'], [], $this->locale($request)), $status);
    }

    protected function prepareResource(): void
    {
        $setting = $this->settings->findByKey(self::SHOW_UNAPPROVED_SETTING);
        IncentiveRecordResource::$showUnapproved = $setting ? (bool) $setting->cast_value : false;
        IncentiveRecordResource::$schema = IncentiveRecordResource::$showUnapproved ? null : $this->incentives->schema();
    }

    protected function summary($records): array
    {
        $approved = $records->filter(fn (NaqiIncentiveRecord $r) => in_array($r->approval_status, IncentiveRecordResource::APPROVED_STATUSES, true));

        return [
            'records_count' => $records->count(),
            'approved_count' => $approved->count(),
            'approved_total_sar' => round((float) $approved->sum('approved_sar'), 4),
            // Expected total keeps moving until month end; hidden unless the setting allows it.
            'expected_total_sar' => IncentiveRecordResource::$showUnapproved ? round((float) $records->sum('incentive_sar'), 4) : null,
            'amounts_before_approval_visible' => IncentiveRecordResource::$showUnapproved,
            'status_counts' => $records->countBy('approval_status'),
        ];
    }

    /** When the local copy was last refreshed, per month (from Naqi's snapshot identity). */
    protected function snapshot(array $months): array
    {
        return $this->incentives->syncStatesForMonths($months)
            ->mapWithKeys(fn ($state) => [substr($state->key, strlen('records:')) => [
                'data_as_of' => $state->data_as_of,
                'approvals_as_of' => $state->approvals_as_of,
                'synced_at' => $state->synced_at?->toIso8601String(),
            ]])
            ->all();
    }

    protected function locale(BaseDynamicsRequest $request): string
    {
        return str_starts_with((string) $request->input('lang'), 'ar') ? 'ar' : 'en';
    }
}
