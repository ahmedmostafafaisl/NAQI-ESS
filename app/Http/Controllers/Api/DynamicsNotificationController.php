<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dynamics\IndexDynamicsNotificationRequest;
use App\Http\Requests\Dynamics\ShowDynamicsNotificationRequest;
use App\Http\Resources\NotificationResource;
use App\Models\DynamicsUser;
use App\Repositories\Contracts\DynamicsUserRepositoryInterface;
use App\Services\NotificationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Read-only access to notifications sent to a DynamicsUser (via
 * PushBroadcastController::sendToDynamicsUser()) — scoped by email since
 * Dynamics users don't hold a Sanctum session with this app. Reuses the
 * exact same NotificationService feed methods the local Api\NotificationController
 * uses for authenticated Users; DynamicsUser uses Notifiable too, so
 * nothing about the underlying feed logic needed to change.
 */
class DynamicsNotificationController extends Controller
{
    public function __construct(
        protected NotificationService $notifications,
        protected DynamicsUserRepositoryInterface $dynamicsUsers,
    ) {}

    public function index(IndexDynamicsNotificationRequest $request): JsonResponse
    {
        $dynamicsUser = $this->resolveDynamicsUser($request->validated('email'));

        if ($dynamicsUser instanceof JsonResponse) {
            return $dynamicsUser;
        }

        $feed = $this->notifications->feedFor(
            notifiable: $dynamicsUser,
            category: $request->validated('category'),
            perPage: ApiResponse::perPage($request),
            page: (int) $request->input(ApiResponse::PAGE_NAME, 1),
            pageName: ApiResponse::PAGE_NAME,
        );

        return ApiResponse::paginated($feed->through(fn(DatabaseNotification $n) => new NotificationResource($n)));
    }

    public function show(ShowDynamicsNotificationRequest $request, string $id): JsonResponse
    {
        $dynamicsUser = $this->resolveDynamicsUser($request->validated('email'));

        if ($dynamicsUser instanceof JsonResponse) {
            return $dynamicsUser;
        }

        // findFor() throws a 404 ModelNotFoundException on its own if $id
        // doesn't belong to this specific $dynamicsUser — that's the whole
        // point of scoping by email first, rather than looking the
        // notification up by ID alone.
        $notification = $this->notifications->findFor($dynamicsUser, $id);

        return ApiResponse::success(new NotificationResource($notification));
    }

    protected function resolveDynamicsUser(string $email): JsonResponse|DynamicsUser
    {
        $dynamicsUser = $this->dynamicsUsers->findByEmail($email);

        if (! $dynamicsUser) {
            return ApiResponse::error('No Dynamics user found for this email.', 404);
        }

        return $dynamicsUser;
    }
}
