<?php

use App\Http\Controllers\ProjectAuthController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/starttoo_auth.php';
require __DIR__.'/starttoo_artworks.php';
require __DIR__.'/starttoo_feed.php';
require __DIR__.'/starttoo_posts.php';
require __DIR__.'/starttoo_profiles.php';
require __DIR__.'/starttoo_activity.php';
require __DIR__.'/starttoo_notifications.php';
require __DIR__.'/starttoo_safety.php';
require __DIR__.'/starttoo_artist.php';
require __DIR__.'/starttoo_discover.php';
require __DIR__.'/starttoo_consult.php';
require __DIR__.'/starttoo_booking.php';
require __DIR__.'/starttoo_reservations.php';
require __DIR__.'/starttoo_fit.php';
require __DIR__.'/starttoo_reviews.php';
require __DIR__.'/starttoo_community.php';
require __DIR__.'/starttoo_used.php';
require __DIR__.'/starttoo_ads.php';
require __DIR__.'/starttoo_announcements.php';
require __DIR__.'/starttoo_inquiries.php';
require __DIR__.'/starttoo_app.php';
require __DIR__.'/starttoo_videos.php';
require __DIR__.'/starttoo_features.php';
require __DIR__.'/starttoo_open_requests.php';

Route::prefix('v1/projects/{projectCode}')
    ->where(['projectCode' => '[a-z][a-z0-9-]{1,49}'])
    ->middleware(['project.resolve'])->group(function () {
        Route::post('auth/phone/request', [ProjectAuthController::class, 'requestCode'])
            ->middleware('throttle:phone-send');
        Route::post('auth/phone/verify', [ProjectAuthController::class, 'verify'])
            ->middleware('throttle:phone-verify');

        Route::middleware(['auth:api', 'project.account', 'throttle:project-api'])->group(function () {
            Route::put('me/push-device', [\App\Http\Controllers\PushDeviceController::class, 'put'])->middleware('throttle:push-device');
            Route::delete('me/push-device', [\App\Http\Controllers\PushDeviceController::class, 'delete']);
            Route::get('me', [ProjectAuthController::class, 'me']);
            Route::patch('me', [ProjectAuthController::class, 'updateProfile']);
            Route::post('me/avatar', [ProjectAuthController::class, 'uploadAvatar'])->middleware('throttle:10,1,project-avatar');
            Route::delete('me/avatar', [ProjectAuthController::class, 'deleteAvatar']);
            Route::post('auth/logout', [ProjectAuthController::class, 'logout']);
            Route::get('support-messages', [\App\Http\Controllers\SupportMessageController::class, 'index']);
            Route::post('support-messages', [\App\Http\Controllers\SupportMessageController::class, 'store'])
                ->middleware('throttle:5,1,project-support');
            require __DIR__.'/groups.php';
        });
    });
