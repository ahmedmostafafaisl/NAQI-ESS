<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Push\SendToAudienceRequest;
use App\Http\Requests\Push\SendToDynamicsUserRequest;
use App\Http\Requests\Push\SendToTokensRequest;
use App\Http\Resources\PushResultResource;
use App\Repositories\Contracts\DynamicsUserRepositoryInterface;
use App\Services\NotificationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Three ways to broadcast a push notification via the API:
 *
 *  - sendToAudience(): resolve a group of app Users (all / employees / customers /
 *    a specific list of user IDs) and notify them — writes an in-app notification
 *    record for each AND pushes via FCM to whichever ones have a device token.
 *
 *  - sendToTokens(): push directly to a raw list of FCM device tokens, with no
 *    dependency on those tokens belonging to a User record. No in-app record is
 *    created. Intended for external systems that already have tokens on hand.
 *
 *  - sendToDynamicsUser(): push to a single Dynamics-linked device, resolved by
 *    email rather than requiring the caller to already have the token — meant
 *    for Dynamics-side business events (e.g. a leave request's status changing)
 *    where the caller knows the employee's email, not their device token.
 */
class PushBroadcastController extends Controller
{
    public function __construct(
        protected NotificationService $notifications,
        protected DynamicsUserRepositoryInterface $dynamicsUsers,
    ) {}

    public function sendToAudience(SendToAudienceRequest $request): JsonResponse
    {
        $data = $request->validated();

        $users = $this->notifications->resolveAudience($data['audience'], $data['user_ids'] ?? []);

        $result = $this->notifications->notifyUsers(
            users: $users,
            title: $data['title'],
            body: $data['body'],
            category: $data['category'] ?? 'system',
            data: $data['data'] ?? [],
            sender: $request->user(),
        );

        $resource = new PushResultResource($result);

        return ApiResponse::success($resource, $resource->summary());
    }

    public function sendToTokens(SendToTokensRequest $request): JsonResponse
    {
        $data = $request->validated();

        $result = $this->notifications->notifyTokens(
            tokens: $data['tokens'],
            title: $data['title'],
            body: $data['body'],
            data: $data['data'] ?? [],
        );

        $resource = new PushResultResource($result);

        return ApiResponse::success($resource, $resource->summary());
    }

    /**
     * Looks up the FCM token by Dynamics email (dynamics_users.device_token
     * — the single-device field saved during dynamics-login, NOT the
     * newer multi-device user_devices table, which belongs to local ESS
     * accounts, a separate concern). Email is used only for that lookup —
     * everything else in the request body is sent to the device as-is.
     */
    public function sendToDynamicsUser(SendToDynamicsUserRequest $request): JsonResponse
    {
        $email = $request->validated('Email');
        $notificationData = $request->notificationData();

        $dynamicsUser = $this->dynamicsUsers->findByEmail($email);

        if (! $dynamicsUser) {
            Log::warning('PushBroadcastController::sendToDynamicsUser - no Dynamics user found', [
                'email' => $email,
                'notification_data' => $notificationData,
            ]);

            return ApiResponse::error('No Dynamics user found for this email.', 404);
        }

        // Persisted regardless of whether a device_token exists — a missing
        // token means the push is skipped (see NotificationService::
        // notifyDynamicsUser()), but the notification should still be
        // readable later via the endpoints below either way.
        $result = $this->notifications->notifyDynamicsUser(
            $dynamicsUser,
            title: $request->validated('TitleEn'),
            body: $request->validated('BodyEn'),
            data: $notificationData,
        );

        Log::info('PushBroadcastController::sendToDynamicsUser', [
            'email' => $email,
            'token' => $dynamicsUser->device_token,
            'notification_data' => $notificationData,
            'status' => $result,
        ]);

        $resource = new PushResultResource($result);

        return ApiResponse::success($resource, $resource->summary());
    }
}
