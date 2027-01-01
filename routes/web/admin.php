<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AccountSettingsController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\ApiTokenController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FailedJobsController;
use App\Http\Controllers\Admin\OrganizationInvitationController;
use App\Http\Controllers\Admin\OrganizationLogoController;
use App\Http\Controllers\Admin\OrganizationMemberController;
use App\Http\Controllers\Admin\OrganizationSettingsController;
use App\Http\Controllers\Admin\PluginController;
use App\Http\Controllers\Admin\PluginMarketplaceController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\StorageSettingsController;
use App\Http\Controllers\Admin\UpdateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\ExchangeRateSettingsController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShippingSettingsController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\EnsurePluginAdministrator;
use App\Http\Middleware\EnsureUpdateAdministrator;
use Illuminate\Support\Facades\Route;

/*
 * Users, roles, plugins, settings, webhooks, activity log, and system update.
 * Loaded inside the `auth` group in routes/web.php.
 */

// User Management - Permission based
Route::get('/users', [UserController::class, 'index'])->name('users.index')->middleware('permission:view_users');
Route::get('/users/create', [UserController::class, 'create'])->name('users.create')->middleware('permission:create_users');
Route::post('/users', [UserController::class, 'store'])->name('users.store')->middleware('permission:create_users');
Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show')->middleware('permission:view_users');
Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit')->middleware('permission:edit_users');
Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update')->middleware('permission:edit_users');
Route::patch('/users/{user}', [UserController::class, 'update'])->middleware('permission:edit_users');
Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy')->middleware('permission:delete_users');

Route::prefix('organization')->name('organization.')->middleware('permission:manage_members')->group(function () {
    Route::get('members', [OrganizationMemberController::class, 'index'])->name('members.index');
    Route::get('members/addable', [OrganizationMemberController::class, 'addable'])->middleware('throttle:member-lookup')->name('members.addable');
    Route::post('members', [OrganizationMemberController::class, 'store'])->name('members.store');
    Route::patch('members/{member}', [OrganizationMemberController::class, 'update'])->whereNumber('member')->name('members.update');
    Route::delete('members/{member}', [OrganizationMemberController::class, 'destroy'])->whereNumber('member')->name('members.destroy');

    Route::post('invitations', [OrganizationInvitationController::class, 'store'])->middleware('throttle:organization-invitations')->name('invitations.store');
    Route::post('invitations/{invitation}/resend', [OrganizationInvitationController::class, 'resend'])->whereNumber('invitation')->middleware('throttle:organization-invitations')->name('invitations.resend');
    Route::delete('invitations/{invitation}', [OrganizationInvitationController::class, 'destroy'])->whereNumber('invitation')->name('invitations.destroy');
});

// Role Management - Permission based
Route::get('/roles', [RoleController::class, 'index'])->name('roles.index')->middleware('permission:view_roles');
Route::get('/roles/create', [RoleController::class, 'create'])->name('roles.create')->middleware('permission:create_roles');
Route::post('/roles', [RoleController::class, 'store'])->name('roles.store')->middleware('permission:create_roles');
Route::get('/roles/{role}', [RoleController::class, 'show'])->name('roles.show')->middleware('permission:view_roles');
Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit')->middleware('permission:edit_roles');
Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update')->middleware('permission:edit_roles');
Route::patch('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:edit_roles');
Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy')->middleware('permission:delete_roles');

// Plugins - Permission based. Plugins are installation-wide, so every change
// also needs the plugin administrator organization (see PluginAdministration).
// Adding or activating plugin code also needs an administrator.
Route::prefix('plugins')->name('plugins.')->middleware('permission:view_plugins')->group(function () {
    Route::get('/', [PluginController::class, 'index'])->name('index');

    // Marketplace: browse inventoros.com and install signed plugins in one click.
    Route::get('/marketplace', [PluginMarketplaceController::class, 'index'])->name('marketplace');

    Route::middleware(['permission:manage_plugins', EnsurePluginAdministrator::class])->group(function () {
        Route::post('/upload', [PluginController::class, 'upload'])->middleware(EnsurePluginAdministrator::CODE)->name('upload');

        // A plain throttle:N,1 counts every such route of the user together,
        // so these have their own counter (the third argument).
        Route::prefix('marketplace')->name('marketplace')->group(function () {
            Route::post('/connect', [PluginMarketplaceController::class, 'connect'])->middleware('throttle:10,1,marketplace')->name('.connect');
            Route::delete('/connect', [PluginMarketplaceController::class, 'disconnect'])->name('.disconnect');
            Route::post('/{slug}/install', [PluginMarketplaceController::class, 'install'])
                ->where('slug', '[A-Za-z0-9][A-Za-z0-9_-]*')->middleware([EnsurePluginAdministrator::CODE, 'throttle:10,1,marketplace'])->name('.install');
            Route::post('/{slug}/update', [PluginMarketplaceController::class, 'update'])
                ->where('slug', '[A-Za-z0-9][A-Za-z0-9_-]*')->middleware([EnsurePluginAdministrator::CODE, 'throttle:10,1,marketplace'])->name('.update');
        });

        Route::post('/{plugin}/activate', [PluginController::class, 'activate'])->middleware(EnsurePluginAdministrator::CODE)->name('activate');
        Route::post('/{plugin}/deactivate', [PluginController::class, 'deactivate'])->name('deactivate');
        Route::delete('/{plugin}', [PluginController::class, 'destroy'])->name('destroy');
    });
});

// Settings - Permission based
Route::get('/organizations/{organization}/logo', [OrganizationLogoController::class, 'show'])->name('organization.logo');

Route::prefix('settings')->name('settings.')->group(function () {
    // Settings hub. Open to every signed-in user: it links to account
    // settings and two-factor (everyone) and hides the admin-only sections.
    Route::get('/', [SettingsController::class, 'hub'])->name('index');

    Route::get('/storage', [StorageSettingsController::class, 'index'])->name('storage.index');
    Route::post('/storage/check', [StorageSettingsController::class, 'check'])->middleware('throttle:6,1,storage-check')->name('storage.check');

    // Failed queue jobs of the whole installation, so gated like updates.
    Route::prefix('failed-jobs')->name('failed-jobs.')->middleware(['permission:manage_organization', EnsureUpdateAdministrator::class])->group(function () {
        Route::get('/', [FailedJobsController::class, 'index'])->name('index');
        Route::post('/retry-all', [FailedJobsController::class, 'retryAll'])->name('retry-all');
        Route::post('/{uuid}/retry', [FailedJobsController::class, 'retry'])->where('uuid', '[A-Za-z0-9-]+')->name('retry');
        Route::delete('/{uuid}', [FailedJobsController::class, 'destroy'])->where('uuid', '[A-Za-z0-9-]+')->name('destroy');
    });

    // Organization Settings
    Route::prefix('organization')->name('organization.')->middleware('permission:view_settings')->group(function () {
        Route::get('/', [OrganizationSettingsController::class, 'index'])->name('index');
        Route::post('/logo', [OrganizationLogoController::class, 'store'])->middleware('permission:manage_organization')->name('logo.store');
        Route::delete('/logo', [OrganizationLogoController::class, 'destroy'])->middleware('permission:manage_organization')->name('logo.destroy');
        Route::patch('/general', [OrganizationSettingsController::class, 'updateGeneral'])->middleware('permission:manage_organization')->name('update.general');
        Route::patch('/regional', [OrganizationSettingsController::class, 'updateRegional'])->middleware('permission:manage_organization')->name('update.regional');
        Route::patch('/approvals', [OrganizationSettingsController::class, 'updateApprovals'])->middleware('permission:manage_organization')->name('update.approvals');
        Route::patch('/backorders', [OrganizationSettingsController::class, 'updateBackorders'])->middleware('permission:manage_organization')->name('update.backorders');
        Route::patch('/scanning', [OrganizationSettingsController::class, 'updateScanning'])->middleware('permission:manage_organization')->name('update.scanning');
        Route::patch('/portal', [OrganizationSettingsController::class, 'updatePortal'])->middleware('permission:manage_organization')->name('update.portal');

        // Organization users are managed in /users; keep old links working.
        Route::redirect('/users', '/users', 301);
    });

    // Dashboard Widget Preferences (accessible by all authenticated users)
    Route::patch('/dashboard-widgets', [DashboardController::class, 'updateWidgets'])
        ->name('dashboard-widgets.update');

    // Account Settings (accessible by all authenticated users)
    Route::prefix('account')->name('account.')->group(function () {
        Route::get('/', [AccountSettingsController::class, 'index'])->name('index');
        Route::patch('/profile', [AccountSettingsController::class, 'updateProfile'])->name('update.profile');
        Route::patch('/password', [AccountSettingsController::class, 'updatePassword'])->name('update.password');
        Route::patch('/notifications', [AccountSettingsController::class, 'updateNotifications'])->name('update.notifications');
        Route::patch('/preferences', [AccountSettingsController::class, 'updatePreferences'])->name('update.preferences');
        Route::patch('/locale', [AccountSettingsController::class, 'updateLocale'])->name('update.locale');
    });

    // API tokens (every signed-in user manages their own)
    Route::prefix('api-tokens')->name('api-tokens.')->group(function () {
        Route::get('/', [ApiTokenController::class, 'index'])->name('index');
        Route::post('/', [ApiTokenController::class, 'store'])->name('store');
        Route::delete('/{tokenId}', [ApiTokenController::class, 'destroy'])->whereNumber('tokenId')->name('destroy');
    });

    // Exchange rates (provider, sync, manual rates) for purchase orders in
    // a supplier's currency.
    Route::prefix('exchange-rates')->name('exchange-rates.')->middleware('permission:manage_exchange_rates')->group(function () {
        Route::get('/', [ExchangeRateSettingsController::class, 'index'])->name('index');
        Route::patch('/', [ExchangeRateSettingsController::class, 'update'])->name('update');
        Route::post('/sync', [ExchangeRateSettingsController::class, 'sync'])->middleware('throttle:6,1,exchange-rate-sync')->name('sync');
        Route::post('/rates', [ExchangeRateSettingsController::class, 'storeRate'])->name('rates.store');
        Route::delete('/rates/{rate}', [ExchangeRateSettingsController::class, 'destroyRate'])->whereNumber('rate')->name('rates.destroy');
    });

    // Email Settings (admin only)
    Route::middleware('permission:manage_organization')->group(function () {
        Route::get('/email', [SettingsController::class, 'email'])->name('email.index');
        Route::post('/email', [SettingsController::class, 'updateEmail'])->name('email.update');
        Route::post('/email/test', [SettingsController::class, 'testEmail'])->middleware('throttle:6,1,email-test')->name('email.test');

        // Shipping (EasyPost credentials, ship-from defaults)
        Route::get('/shipping', [ShippingSettingsController::class, 'index'])->name('shipping.index');
        Route::patch('/shipping', [ShippingSettingsController::class, 'update'])->name('shipping.update');
        Route::post('/shipping/webhook-token', [ShippingSettingsController::class, 'rotateWebhookToken'])->name('shipping.webhook-token');
    });
});

// Webhooks
Route::middleware('permission:manage_organization')->group(function () {
    // Create and edit are modals on the index and show pages.
    Route::resource('webhooks', WebhookController::class)->except(['create', 'edit']);
    Route::post('webhooks/{webhook}/regenerate-secret', [WebhookController::class, 'regenerateSecret'])->name('webhooks.regenerate-secret');
    Route::post('webhooks/{webhook}/test', [WebhookController::class, 'test'])->name('webhooks.test');
    Route::post('webhook-deliveries/{delivery}/retry', [WebhookController::class, 'retryDelivery'])->name('webhook-deliveries.retry');
});

// Activity Log - Permission based
Route::get('/activity-log', [ActivityLogController::class, 'index'])
    ->middleware('permission:view_activity_log')
    ->name('activity-log.index');
Route::get('/activity-log/export', [ActivityLogController::class, 'export'])
    ->middleware('permission:view_activity_log')
    ->name('activity-log.export');

// System Update - Admin only
Route::prefix('admin/update')->name('admin.update.')->middleware(['permission:manage_organization', EnsureUpdateAdministrator::class])->group(function () {
    Route::get('/', [UpdateController::class, 'index'])->name('index');
    Route::get('/check', [UpdateController::class, 'check'])->name('check');
    Route::get('/status', [UpdateController::class, 'status'])->name('status');
    Route::post('/prepare', [UpdateController::class, 'prepare'])->name('prepare');
    Route::post('/perform', [UpdateController::class, 'update'])->name('perform');
    Route::post('/withdraw', [UpdateController::class, 'withdraw'])->name('withdraw');
    Route::post('/backup', [UpdateController::class, 'backup'])->name('backup');
    Route::get('/backups', [UpdateController::class, 'listBackups'])->name('backups.list');
    Route::post('/restore', [UpdateController::class, 'restore'])->name('restore');
    Route::post('/recover', [UpdateController::class, 'recover'])->name('recover');
    Route::post('/discard', [UpdateController::class, 'discard'])->name('discard');
    Route::delete('/backup', [UpdateController::class, 'deleteBackup'])->name('backup.delete');
});
