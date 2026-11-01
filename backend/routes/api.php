<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\OrgSettingsController;
use App\Http\Controllers\Api\OrgUsersController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\RolesController;
use App\Http\Controllers\Api\SystemController;
use Illuminate\Support\Facades\Route;

/*
| Rutas públicas: apariencia, ingreso, recuperación e invitaciones. Todas con límite de pedidos.
*/
Route::get('/apariencia', [SystemController::class, 'appearance'])->name('api.appearance');
Route::get('/estado', [SystemController::class, 'status'])->name('api.status');
Route::get('/organizaciones/{orgId}/{kind}', [OrgSettingsController::class, 'image'])->whereIn('kind', ['logo', 'favicon'])->name('api.org.image');

Route::get('/auth/paso', [AuthController::class, 'pending'])->name('api.auth.pending');

Route::middleware('throttle:60,1')->group(function () {
    Route::post('/auth/ingresar', [AuthController::class, 'login'])->name('api.auth.login');
    Route::post('/auth/segundo-factor', [AuthController::class, 'mfa'])->name('api.auth.mfa');
    Route::post('/auth/codigo-correo', [AuthController::class, 'emailCode'])->name('api.auth.email_code');
    Route::post('/auth/codigo-correo/reenviar', [AuthController::class, 'resendEmailCode'])->name('api.auth.email_code.resend');
    Route::post('/auth/recuperar', [AuthController::class, 'forgot'])->name('api.auth.forgot');
    Route::post('/auth/restablecer', [AuthController::class, 'reset'])->name('api.auth.reset');
    Route::get('/invitaciones/{token}', [InvitationController::class, 'show'])->name('api.invitations.show');
    Route::post('/invitaciones/{token}', [InvitationController::class, 'accept'])->name('api.invitations.accept');
});

/*
| Con sesión. Lo mínimo para completar la cuenta (cambiar contraseña, activar segundo factor)
| no exige tener la cuenta lista.
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/yo', [AuthController::class, 'me'])->name('api.auth.me');
    Route::post('/auth/salir', [AuthController::class, 'logout'])->name('api.auth.logout');
    Route::put('/cuenta/contrasena', [AccountController::class, 'changePassword'])->middleware('throttle:10,1')->name('api.account.password');
    Route::get('/cuenta/segundo-factor', [AccountController::class, 'mfaStatus'])->name('api.account.mfa');
    Route::post('/cuenta/segundo-factor/iniciar', [AccountController::class, 'mfaStart'])->name('api.account.mfa.start');
    Route::post('/cuenta/segundo-factor/activar', [AccountController::class, 'mfaEnable'])->middleware('throttle:10,1')->name('api.account.mfa.enable');

    Route::middleware('ready')->group(function () {
        Route::post('/auth/organizacion', [AuthController::class, 'chooseOrganization'])->name('api.auth.org');
        Route::put('/cuenta/perfil', [AccountController::class, 'updateProfile'])->name('api.account.profile');
        Route::post('/cuenta/segundo-factor/codigos', [AccountController::class, 'mfaRecoveryCodes'])->middleware('throttle:10,1')->name('api.account.mfa.codes');
        Route::post('/cuenta/segundo-factor/desactivar', [AccountController::class, 'mfaDisable'])->middleware('throttle:10,1')->name('api.account.mfa.disable');

        // Configuración de la organización
        Route::prefix('org')->group(function () {
            Route::middleware('org:settings_manage')->group(function () {
                Route::get('/configuracion', [OrgSettingsController::class, 'show'])->name('api.org.settings');
                Route::put('/general', [OrgSettingsController::class, 'updateGeneral'])->name('api.org.general');
                Route::put('/apariencia', [OrgSettingsController::class, 'updateAppearance'])->name('api.org.appearance');
                Route::post('/imagen/{kind}', [OrgSettingsController::class, 'uploadImage'])->name('api.org.image.upload');
                Route::delete('/imagen/{kind}', [OrgSettingsController::class, 'deleteImage'])->name('api.org.image.delete');
                Route::put('/etiquetas', [OrgSettingsController::class, 'updateLabels'])->name('api.org.labels');
                Route::put('/modulos', [OrgSettingsController::class, 'updateModules'])->name('api.org.modules');
                Route::put('/acceso', [OrgSettingsController::class, 'updateAccess'])->name('api.org.access');
                Route::put('/correo', [OrgSettingsController::class, 'updateMail'])->name('api.org.mail');
                Route::post('/correo/prueba', [OrgSettingsController::class, 'testMail'])->middleware('throttle:5,1')->name('api.org.mail.test');
            });

            Route::middleware('org:users_manage')->group(function () {
                Route::get('/usuarios', [OrgUsersController::class, 'index'])->name('api.org.users');
                Route::post('/usuarios/invitar', [OrgUsersController::class, 'invite'])->middleware('throttle:20,1')->name('api.org.users.invite');
                Route::patch('/usuarios/{membership}', [OrgUsersController::class, 'update'])->name('api.org.users.update');
                Route::post('/invitaciones/{invitation}/reenviar', [OrgUsersController::class, 'resendInvitation'])->middleware('throttle:20,1')->name('api.org.invitations.resend');
                Route::delete('/invitaciones/{invitation}', [OrgUsersController::class, 'revokeInvitation'])->name('api.org.invitations.revoke');
            });

            Route::get('/roles', [RolesController::class, 'index'])->middleware('org:users_manage')->name('api.org.roles');
            Route::middleware('org:roles_manage')->group(function () {
                Route::post('/roles', [RolesController::class, 'store'])->name('api.org.roles.store');
                Route::put('/roles/{role}', [RolesController::class, 'update'])->name('api.org.roles.update');
                Route::delete('/roles/{role}', [RolesController::class, 'destroy'])->name('api.org.roles.destroy');
            });

            Route::get('/bitacora', [AuditLogController::class, 'index'])->middleware('org:audit_log_view')->name('api.org.audit');
        });

        // Plataforma (superadministrador)
        Route::prefix('plataforma')->middleware('platform')->group(function () {
            Route::get('/organizaciones', [PlatformController::class, 'organizations'])->name('api.platform.orgs');
            Route::post('/organizaciones', [PlatformController::class, 'storeOrganization'])->name('api.platform.orgs.store');
            Route::patch('/organizaciones/{organization}', [PlatformController::class, 'updateOrganization'])->name('api.platform.orgs.update');
            Route::get('/usuarios', [PlatformController::class, 'users'])->name('api.platform.users');
            Route::patch('/usuarios/{user}', [PlatformController::class, 'updateUser'])->name('api.platform.users.update');
        });
    });
});
