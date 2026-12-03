<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DynamicsController;
use App\Http\Controllers\Api\DynamicsIncentivesController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\DynamicsNotificationController;
use App\Http\Controllers\Api\PushBroadcastController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\System\NaqiIncentivesAdminController;
use App\Http\Controllers\Api\System\SystemHealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:5,1');
        Route::post('verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
        Route::post('resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:3,1');
        Route::post('test-send-otp', [AuthController::class, 'testSendOtp'])->middleware('throttle:3,1');
        Route::post('test-send-device-notification', [AuthController::class, 'testSendDeviceNotification'])->middleware('throttle:10,1');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:6,1');
        Route::post('dynamics-login', [AuthController::class, 'dynamicsLogin'])->middleware('throttle:6,1');
        Route::post('dynamics-verify-otp', [AuthController::class, 'verifyDynamicsOtp'])->middleware('throttle:10,1');
        Route::post('dynamics-resend-otp', [AuthController::class, 'resendDynamicsOtp'])->middleware('throttle:3,1');
        Route::post('login-pin', [AuthController::class, 'loginWithPin'])->middleware('throttle:6,1');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
    });

    // Public: no auth required. Only settings explicitly flagged is_public are exposed here.
    Route::get('settings/public', [SettingController::class, 'publicIndex']);

    // Public pass-through Dynamics 365 endpoints — identity is proven by the
    // Dynamics session `token` in the body (from auth/dynamics-login), not by
    // our own Sanctum guard. Throttled to limit abuse of an unauthenticated route.
    Route::prefix('dynamics')->group(function () {
        Route::post('team-members', [DynamicsController::class, 'teamMembers'])->middleware('throttle:20,1');
        Route::post('attendance-calendar', [DynamicsController::class, 'attendanceCalendar'])->middleware('throttle:20,1');
        Route::post('attendance-record', [DynamicsController::class, 'attendanceRecord'])->middleware('throttle:20,1');
        Route::post('home-page', [DynamicsController::class, 'homePage'])->middleware('throttle:6,1');
        Route::post('requests', [DynamicsController::class, 'allRequests'])->middleware('throttle:20,1');
        Route::post('request-detail', [DynamicsController::class, 'requestDetail'])->middleware('throttle:20,1');
        Route::post('workers-directory', [DynamicsController::class, 'workersDirectory'])->middleware('throttle:20,1');
        Route::post('vacation-types', [DynamicsController::class, 'vacationTypes'])->middleware('throttle:20,1');
        Route::post('vacations', [DynamicsController::class, 'createVacation'])->middleware('throttle:10,1');
        Route::post('vacations/cancel', [DynamicsController::class, 'cancelVacation'])->middleware('throttle:10,1');
        Route::post('excuse-types', [DynamicsController::class, 'excuseTypes'])->middleware('throttle:20,1');

        // My Incentives — read from our local copy of the Naqi Reporting
        // Platform data (synced by `naqi-incentives:sync`), scoped to the
        // caller's own personnel number. Same email + token body as above.
        Route::prefix('incentives')->middleware('throttle:30,1')->group(function () {
            Route::post('/', [DynamicsIncentivesController::class, 'index']);
            Route::post('months', [DynamicsIncentivesController::class, 'months']);
            Route::post('detail', [DynamicsIncentivesController::class, 'show']);
            Route::post('activity', [DynamicsIncentivesController::class, 'activity']);
            Route::post('schema', [DynamicsIncentivesController::class, 'schema']);
        });
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);
        Route::post('auth/set-pin', [AuthController::class, 'setPin']);
        Route::post('auth/fcm-token', [AuthController::class, 'updateFcmToken']);
        Route::post('auth/devices', [AuthController::class, 'registerDevice']);
        Route::get('profile', [AuthController::class, 'profile']);
        Route::post('profile', [AuthController::class, 'updateProfile']);

        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('{id}/read', [NotificationController::class, 'markAsRead']);
            Route::post('read-all', [NotificationController::class, 'markAllAsRead']);
            Route::delete('{id}', [NotificationController::class, 'destroy']);
        });

        // Two ways to broadcast a push: resolve an audience of Users, or push to raw tokens directly.
        Route::post('push/send-to-audience', [PushBroadcastController::class, 'sendToAudience'])
            ->middleware('permission:notifications.send')
            ->middleware('throttle:20,1');
        Route::post('push/send-to-tokens', [PushBroadcastController::class, 'sendToTokens'])
            ->middleware('permission:notifications.send')
            ->middleware('throttle:20,1');
        Route::post('push/send-to-dynamics-user', [PushBroadcastController::class, 'sendToDynamicsUser'])
            ->middleware('permission:notifications.send')
            ->middleware('throttle:20,1');

        // Read-only access to a Dynamics user's notifications, scoped by
        // email (Dynamics users don't hold a Sanctum session with this
        // app) — same permission gate as the send endpoints above.
        Route::prefix('dynamics/notifications')->middleware('permission:notifications.send')->group(function () {
            Route::get('/', [DynamicsNotificationController::class, 'index'])->middleware('throttle:30,1');
            // Registered BEFORE {id} below — GET/POST {id}... routes are
            // wildcards and would otherwise swallow the literal "read-all"
            // path as if it were an id. Route order matters here.
            Route::post('read-all', [DynamicsNotificationController::class, 'markAllAsRead'])->middleware('throttle:30,1');
            Route::get('{id}', [DynamicsNotificationController::class, 'show'])->middleware('throttle:30,1');
            Route::post('{id}/read', [DynamicsNotificationController::class, 'markAsRead'])->middleware('throttle:30,1');
        });

        Route::prefix('settings')->group(function () {
            Route::get('/', [SettingController::class, 'index'])->middleware('permission:settings.view');
            Route::get('{key}', [SettingController::class, 'show'])->middleware('permission:settings.view');
            Route::post('/', [SettingController::class, 'store'])->middleware('permission:settings.manage');
            Route::put('{key}', [SettingController::class, 'update'])->middleware('permission:settings.manage');
            Route::delete('{key}', [SettingController::class, 'destroy'])->middleware('permission:settings.manage');
        });

        Route::middleware('auth:sanctum')->get('/admin/system/config-health', [SystemHealthController::class, 'configHealth']);

        // Naqi Incentives integration — super-admin only.
        Route::prefix('admin/incentives')->middleware(['auth:sanctum', 'role:super-admin'])->group(function () {
            Route::get('ping', [NaqiIncentivesAdminController::class, 'ping']);
            Route::get('status', [NaqiIncentivesAdminController::class, 'status']);
            Route::post('sync', [NaqiIncentivesAdminController::class, 'sync'])->middleware('throttle:6,1');
            Route::get('facets', [NaqiIncentivesAdminController::class, 'facets']);
            Route::get('employees/{personnelNumber}', [NaqiIncentivesAdminController::class, 'employee']);
        });
    });
});


Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'API is working',
    ]);
});
