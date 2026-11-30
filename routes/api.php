<?php

use App\Http\Controllers\I18n\LocaleController;
use App\Http\Controllers\Identity\CurrentUserController;
use App\Http\Controllers\Identity\TwoFactorResetController;
use App\Http\Controllers\Identity\UserDeviceController;
use App\Http\Controllers\Lifecycle\StatusCatalogueController;
use App\Http\Controllers\Tenancy\BuildingContextController;
use App\Http\Controllers\Tenancy\OrganizationContextController;
use App\Http\Controllers\Tenancy\PlatformSwitchController;
use App\Http\Controllers\Tenancy\TenantContextController;
use Illuminate\Support\Facades\Route;

Route::group(['prefix' => 'v1', 'middleware' => 'web'], function (): void {
    Route::get('locale', [LocaleController::class, 'show'])->name('api.locale.show');
    Route::put('locale', [LocaleController::class, 'update'])->name('api.locale.update');
    Route::get('statuses', StatusCatalogueController::class)->name('api.statuses.index');

    Route::middleware('auth')->group(function (): void {
        Route::get('me', [CurrentUserController::class, 'show'])->name('api.me.show');

        Route::put('devices/{deviceUuid}', [UserDeviceController::class, 'update'])
            ->whereUuid('deviceUuid')
            ->name('api.devices.update');

        Route::post('users/{user}/two-factor-reset', [TwoFactorResetController::class, 'store'])
            ->middleware('password.confirm')
            ->name('api.users.two-factor-reset.store');

        Route::get('tenancy/context', [TenantContextController::class, 'show'])->name('api.tenancy.context.show');
        Route::put('tenancy/organization', [OrganizationContextController::class, 'update'])->name('api.tenancy.organization.update');
        Route::put('tenancy/building', [BuildingContextController::class, 'update'])->name('api.tenancy.building.update');
        Route::put('tenancy/platform-switch', [PlatformSwitchController::class, 'update'])->name('api.tenancy.platform-switch.update');
        Route::delete('tenancy/platform-switch', [PlatformSwitchController::class, 'destroy'])->name('api.tenancy.platform-switch.destroy');
    });
});
