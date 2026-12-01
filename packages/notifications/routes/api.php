<?php

use App\Http\Controllers\Notifications\ActivateChannelConfigController;
use App\Http\Controllers\Notifications\ActivateTemplateController;
use App\Http\Controllers\Notifications\CountDeliveriesController;
use App\Http\Controllers\Notifications\CreateChannelConfigController;
use App\Http\Controllers\Notifications\CreateTemplateController;
use App\Http\Controllers\Notifications\DeactivateChannelConfigController;
use App\Http\Controllers\Notifications\DeactivateTemplateController;
use App\Http\Controllers\Notifications\DeleteChannelConfigController;
use App\Http\Controllers\Notifications\GetChannelConfigController;
use App\Http\Controllers\Notifications\GetDeliveryController;
use App\Http\Controllers\Notifications\GetTemplateController;
use App\Http\Controllers\Notifications\ListChannelConfigsController;
use App\Http\Controllers\Notifications\ListConsentsController;
use App\Http\Controllers\Notifications\ListDeliveriesController;
use App\Http\Controllers\Notifications\ListMyNotificationsController;
use App\Http\Controllers\Notifications\ListTemplatesController;
use App\Http\Controllers\Notifications\MarkAllNotificationsReadController;
use App\Http\Controllers\Notifications\MarkNotificationReadController;
use App\Http\Controllers\Notifications\RecordConsentController;
use App\Http\Controllers\Notifications\RetryDeliveryController;
use App\Http\Controllers\Notifications\UpdateChannelConfigController;
use App\Http\Controllers\Notifications\UpdateTemplateController;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Middleware\RequireTenantToken;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Illuminate\Support\Facades\Route;

/*
 * The tenant routes of T-040b, mounted by NotificationsServiceProvider.
 *
 * The shape is `packages/organization/routes/api.php`'s: the `api` middleware
 * group, an explicit `api/v1/notifications` prefix, an invokable controller for
 * every route, and **exactly two middleware on every route**:
 * `RequireTenantToken` and `RequireTenantPermission` declaring the one key the
 * route needs, as a middleware parameter so the host's route sweeps can read it
 * back out of the router. The keys are the constants, never the strings.
 *
 * **There is no DELETE route for a template** (T-040 AC-38): a template is
 * deactivated. **No route sends anything** (T-040 AC-105): a notification is
 * requested through the published `NotificationSender` contract by the module
 * that has something to say, never over HTTP. Delivery counts are served at
 * `/delivery-counts`, so `/deliveries/{delivery}` can never capture them,
 * whether the routes are cached or not. `{delivery}` carries no route
 * constraint on purpose: the router would answer 404 before the token
 * middleware and the handler, so the authorization order and the named
 * refusal would not be tested.
 */

Route::middleware(['api', RequireTenantToken::class])
    ->prefix('api/v1/notifications')
    ->group(function (): void {
        // Channel configurations.
        Route::get('/channel-configs', ListChannelConfigsController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_VIEW)
            ->name('notifications.channel-configs.list');

        Route::post('/channel-configs', CreateChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_MANAGE)
            ->name('notifications.channel-configs.create');

        Route::get('/channel-configs/{config}', GetChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_VIEW)
            ->name('notifications.channel-configs.get');

        Route::patch('/channel-configs/{config}', UpdateChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_MANAGE)
            ->name('notifications.channel-configs.update');

        Route::delete('/channel-configs/{config}', DeleteChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_MANAGE)
            ->name('notifications.channel-configs.delete');

        Route::post('/channel-configs/{config}/activate', ActivateChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_MANAGE)
            ->name('notifications.channel-configs.activate');

        Route::post('/channel-configs/{config}/deactivate', DeactivateChannelConfigController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CHANNELS_MANAGE)
            ->name('notifications.channel-configs.deactivate');

        // Templates.
        Route::get('/templates', ListTemplatesController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_VIEW)
            ->name('notifications.templates.list');

        Route::post('/templates', CreateTemplateController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_MANAGE)
            ->name('notifications.templates.create');

        Route::get('/templates/{template}', GetTemplateController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_VIEW)
            ->name('notifications.templates.get');

        Route::patch('/templates/{template}', UpdateTemplateController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_MANAGE)
            ->name('notifications.templates.update');

        Route::post('/templates/{template}/activate', ActivateTemplateController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_MANAGE)
            ->name('notifications.templates.activate');

        Route::post('/templates/{template}/deactivate', DeactivateTemplateController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::TEMPLATES_MANAGE)
            ->name('notifications.templates.deactivate');

        // Consent, per customer.
        Route::get('/customers/{customer}/consents', ListConsentsController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CONSENTS_VIEW)
            ->name('notifications.consents.list');

        Route::post('/customers/{customer}/consents', RecordConsentController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::CONSENTS_MANAGE)
            ->name('notifications.consents.record');

        // Deliveries: read-only apart from the retry. The content of a delivery
        // is decided by the handler through `deliveries.view_content`.
        Route::get('/deliveries', ListDeliveriesController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::DELIVERIES_VIEW)
            ->name('notifications.deliveries.list');

        Route::get('/delivery-counts', CountDeliveriesController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::DELIVERIES_VIEW)
            ->name('notifications.deliveries.counts');

        Route::get('/deliveries/{delivery}', GetDeliveryController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::DELIVERIES_VIEW)
            ->name('notifications.deliveries.get');

        Route::post('/deliveries/{delivery}/retry', RetryDeliveryController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::DELIVERIES_RETRY)
            ->name('notifications.deliveries.retry');

        // The employee's own inbox: the token's employee, never another.
        Route::get('/inbox', ListMyNotificationsController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::INBOX_READ)
            ->name('notifications.inbox.list');

        Route::post('/inbox/read-all', MarkAllNotificationsReadController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::INBOX_READ)
            ->name('notifications.inbox.read-all');

        Route::post('/inbox/{notification}/read', MarkNotificationReadController::class)
            ->middleware(RequireTenantPermission::class.':'.NotificationsPermissions::INBOX_READ)
            ->name('notifications.inbox.read');
    });
