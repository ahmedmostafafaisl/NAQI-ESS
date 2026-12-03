<?php

namespace App\Http\Controllers\Api\System;

use App\Exceptions\NaqiIncentivesException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Incentives\AdminIncentivesSyncRequest;
use App\Models\NaqiIncentiveActivity;
use App\Models\NaqiIncentiveRecord;
use App\Repositories\Contracts\IncentiveRepositoryInterface;
use App\Services\NaqiIncentivesClient;
use App\Services\NaqiIncentivesSyncService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super-admin tools for the Naqi Incentives integration: check the key,
 * see sync health, trigger a sync on demand, and read Naqi live (facets,
 * one employee) for support/debugging. The API key never leaves the server.
 */
class NaqiIncentivesAdminController extends Controller
{
    public function __construct(
        protected NaqiIncentivesClient $client,
        protected NaqiIncentivesSyncService $sync,
        protected IncentiveRepositoryInterface $incentives,
    ) {}

    /** GET /api/v1/admin/incentives/ping — key prefix, expiry date, scopes. */
    public function ping(): JsonResponse
    {
        return $this->live(fn () => $this->client->ping()['data']);
    }

    /** GET /api/v1/admin/incentives/status — local copy health. */
    public function status(): JsonResponse
    {
        return ApiResponse::success([
            'configured' => $this->client->isConfigured(),
            'records_total' => NaqiIncentiveRecord::count(),
            'activities_total' => NaqiIncentiveActivity::count(),
            'sync_states' => $this->incentives->allSyncStates()->map(fn ($s) => [
                'key' => $s->key,
                'last_status' => $s->last_status,
                'last_error' => $s->last_error,
                'last_request_id' => $s->last_request_id,
                'row_count' => $s->row_count,
                'data_version' => $s->data_version,
                'data_as_of' => $s->data_as_of,
                'approvals_as_of' => $s->approvals_as_of,
                'synced_at' => $s->synced_at?->toIso8601String(),
            ]),
        ]);
    }

    /** POST /api/v1/admin/incentives/sync — same work as the scheduled command, on demand. */
    public function sync(AdminIncentivesSyncRequest $request): JsonResponse
    {
        if (! $this->client->isConfigured()) {
            return ApiResponse::error(__('api.incentives.not_configured'), 503);
        }

        @set_time_limit(600);

        try {
            $result = $this->sync->withLock(function () use ($request) {
                $months = $request->validated('months')
                    ?: ($request->boolean('all') ? $this->sync->servedMonths() : $this->sync->recentMonths());

                $out = [
                    'records' => $this->sync->syncMonths($months, $request->boolean('force')),
                    'schema' => $this->sync->syncSchema(),
                ];

                if ($request->boolean('activity', true)) {
                    $out['activity'] = $this->sync->syncCurrentMonthActivity();
                }

                return $out;
            });
        } catch (NaqiIncentivesException $e) {
            return $this->upstreamError($e);
        }

        if (! empty($result['locked'])) {
            return ApiResponse::error(__('api.incentives.sync_locked'), 409);
        }

        return ApiResponse::success($result, __('api.incentives.sync_finished'));
    }

    /** GET /api/v1/admin/incentives/facets?month= | ?from=&to= — live from Naqi. */
    public function facets(Request $request): JsonResponse
    {
        $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m', 'required_with:from'],
        ]);

        return $this->live(fn () => $this->client->facets($request->only(['month', 'from', 'to']))['data']);
    }

    /** GET /api/v1/admin/incentives/employees/{personnelNumber}?month= — live, for support. */
    public function employee(Request $request, string $personnelNumber): JsonResponse
    {
        $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m', 'required_with:from'],
        ]);

        return $this->live(fn () => $this->client->employeeIncentives($personnelNumber, $request->only(['month', 'from', 'to']))['data']);
    }

    protected function live(callable $call): JsonResponse
    {
        if (! $this->client->isConfigured()) {
            return ApiResponse::error(__('api.incentives.not_configured'), 503);
        }

        try {
            return ApiResponse::success($call());
        } catch (NaqiIncentivesException $e) {
            return $this->upstreamError($e);
        }
    }

    /**
     * Maps Naqi errors to our envelope. Never 502/504: Cloudflare replaces
     * those with its own page (see the earlier Taqnyat 502 issue).
     */
    protected function upstreamError(NaqiIncentivesException $e): JsonResponse
    {
        $status = match (true) {
            $e->status === 400 => 422,
            $e->status === 404 => 404,
            $e->status === 429 => 429,
            default => 503,
        };

        return ApiResponse::error($e->getMessage(), $status, [
            'naqi_status' => $e->status,
            'naqi_code' => $e->problemCode,
            'naqi_request_id' => $e->requestId,
            'invalid_params' => $e->invalidParams,
        ]);
    }
}
