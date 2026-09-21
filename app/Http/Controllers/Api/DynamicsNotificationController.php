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

        // unread_count returned as an extra top-level key on this same
        // response, deliberately NOT a separate /unread-count endpoint —
        // one call gets both the page of notifications and the count.
        return ApiResponse::paginated(
            $feed->through(fn(DatabaseNotification $n) => new NotificationResource($n)),
            extra: ['unread_count' => $this->notifications->unreadCountFor($dynamicsUser)],
        );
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

    public function markAsRead(ShowDynamicsNotificationRequest $request, string $id): JsonResponse
    {
        $dynamicsUser = $this->resolveDynamicsUser($request->validated('email'));

        if ($dynamicsUser instanceof JsonResponse) {
            return $dynamicsUser;
        }

        // markAsReadFor() itself calls findForOrFail() internally, so this
        // 404s the same way show()/findFor() does if $id doesn't belong to
        // this specific $dynamicsUser.
        $this->notifications->markAsReadFor($dynamicsUser, $id);

        return ApiResponse::success([], 'Marked as read.');
    }

    public function markAllAsRead(ShowDynamicsNotificationRequest $request): JsonResponse
    {
        $dynamicsUser = $this->resolveDynamicsUser($request->validated('email'));

        if ($dynamicsUser instanceof JsonResponse) {
            return $dynamicsUser;
        }

        $this->notifications->markAllAsReadFor($dynamicsUser);

        return ApiResponse::success([], 'All notifications marked as read.');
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
