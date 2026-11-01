<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GitHubWebhookController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\OrgSettingsController;
use App\Http\Controllers\Api\OrgUsersController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\Projects\CodeController;
use App\Http\Controllers\Api\Projects\DeploymentController;
use App\Http\Controllers\Api\Projects\IntegrationController;
use App\Http\Controllers\Api\Projects\IssueController;
use App\Http\Controllers\Api\Projects\LifecycleController;
use App\Http\Controllers\Api\Projects\MyWorkController;
use App\Http\Controllers\Api\Projects\ProjectConfigController;
use App\Http\Controllers\Api\Projects\ProjectController;
use App\Http\Controllers\Api\Projects\ProjectMemberController;
use App\Http\Controllers\Api\Projects\SprintController;
use App\Http\Controllers\Api\Projects\VersionController;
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
    // Aviso entrante de GitHub: sin sesión, pero firmado con el secreto del repositorio (S3).
    Route::post('/github/webhook/{token}', GitHubWebhookController::class)->name('api.github.webhook');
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

        // Proyectos e incidencias (S2). Cada controlador revisa los permisos del proyecto.
        Route::middleware('org')->group(function () {
            Route::get('/mi-trabajo', [MyWorkController::class, 'index'])->name('api.my_work');
            Route::get('/org/tipos', [MyWorkController::class, 'types'])->name('api.org.types');
            Route::patch('/org/tipos/{type}', [MyWorkController::class, 'updateType'])->middleware('org:settings_manage')->name('api.org.types.update');

            Route::get('/ciclo-de-vida', [LifecycleController::class, 'portfolio'])->name('api.lifecycle');
            Route::get('/proyectos', [ProjectController::class, 'index'])->name('api.projects');
            Route::post('/proyectos', [ProjectController::class, 'store'])->name('api.projects.store');
            Route::get('/plantillas', [ProjectController::class, 'templates'])->name('api.templates');
            Route::delete('/plantillas/{template}', [ProjectController::class, 'destroyTemplate'])->name('api.templates.destroy');

            Route::prefix('proyectos/{project}')->group(function () {
                Route::get('/', [ProjectController::class, 'show'])->name('api.projects.show');
                Route::put('/', [ProjectController::class, 'update'])->name('api.projects.update');
                Route::delete('/', [ProjectController::class, 'destroy'])->name('api.projects.destroy');
                Route::post('/plantilla', [ProjectController::class, 'storeTemplate'])->name('api.projects.template');
                Route::get('/personas', [ProjectController::class, 'people'])->name('api.projects.people');

                Route::put('/flujo', [ProjectConfigController::class, 'saveWorkflow'])->name('api.projects.workflow');
                Route::post('/etiquetas', [ProjectConfigController::class, 'storeLabel'])->name('api.projects.labels.store');
                Route::delete('/etiquetas/{label}', [ProjectConfigController::class, 'destroyLabel'])->whereNumber('label')->name('api.projects.labels.destroy');
                Route::post('/componentes', [ProjectConfigController::class, 'storeComponent'])->name('api.projects.components.store');
                Route::delete('/componentes/{component}', [ProjectConfigController::class, 'destroyComponent'])->whereNumber('component')->name('api.projects.components.destroy');
                Route::post('/campos', [ProjectConfigController::class, 'storeField'])->name('api.projects.fields.store');
                Route::put('/campos/{field}', [ProjectConfigController::class, 'updateField'])->whereNumber('field')->name('api.projects.fields.update');
                Route::delete('/campos/{field}', [ProjectConfigController::class, 'destroyField'])->whereNumber('field')->name('api.projects.fields.destroy');

                Route::get('/equipo', [ProjectMemberController::class, 'index'])->name('api.projects.members');
                Route::post('/equipo', [ProjectMemberController::class, 'store'])->middleware('throttle:20,1')->name('api.projects.members.store');
                Route::patch('/equipo/{member}', [ProjectMemberController::class, 'update'])->whereNumber('member')->name('api.projects.members.update');
                Route::delete('/equipo/{member}', [ProjectMemberController::class, 'destroy'])->whereNumber('member')->name('api.projects.members.destroy');

                Route::post('/sprints', [SprintController::class, 'store'])->name('api.projects.sprints.store');
                Route::patch('/sprints/{sprint}', [SprintController::class, 'update'])->whereNumber('sprint')->name('api.projects.sprints.update');
                Route::delete('/sprints/{sprint}', [SprintController::class, 'destroy'])->whereNumber('sprint')->name('api.projects.sprints.destroy');

                // S3 · Código (GitHub)
                Route::get('/codigo', [CodeController::class, 'overview'])->name('api.code');
                Route::get('/codigo/commits', [CodeController::class, 'commits'])->name('api.code.commits');
                Route::get('/codigo/pr', [CodeController::class, 'pullRequests'])->name('api.code.prs');
                Route::get('/codigo/ci', [CodeController::class, 'ci'])->name('api.code.ci');
                Route::get('/codigo/releases', [CodeController::class, 'releases'])->name('api.code.releases');
                Route::patch('/codigo/releases/{release}', [CodeController::class, 'updateRelease'])->whereNumber('release')->name('api.code.releases.update');
                Route::get('/codigo/contribuidores', [CodeController::class, 'contributors'])->name('api.code.people');
                Route::get('/codigo/conexion', [CodeController::class, 'connection'])->name('api.code.connection');
                Route::put('/codigo/conexion', [CodeController::class, 'connect'])->middleware('throttle:10,1')->name('api.code.connect');
                Route::delete('/codigo/conexion', [CodeController::class, 'disconnect'])->name('api.code.disconnect');
                Route::post('/codigo/sincronizar', [CodeController::class, 'sync'])->middleware('throttle:6,1')->name('api.code.sync');
                Route::post('/codigo/webhook-secreto', [CodeController::class, 'hookSecret'])->middleware('throttle:10,1')->name('api.code.hook_secret');

                // S3 · Versiones, entornos y despliegues
                Route::get('/versiones', [VersionController::class, 'index'])->name('api.versions');
                Route::post('/versiones', [VersionController::class, 'store'])->name('api.versions.store');
                Route::patch('/versiones/{version}', [VersionController::class, 'update'])->whereNumber('version')->name('api.versions.update');
                Route::delete('/versiones/{version}', [VersionController::class, 'destroy'])->whereNumber('version')->name('api.versions.destroy');
                Route::get('/entornos', [DeploymentController::class, 'index'])->name('api.environments');
                Route::post('/entornos', [DeploymentController::class, 'storeEnvironment'])->name('api.environments.store');
                Route::delete('/entornos/{environment}', [DeploymentController::class, 'destroyEnvironment'])->whereNumber('environment')->name('api.environments.destroy');
                Route::post('/despliegues', [DeploymentController::class, 'store'])->middleware('throttle:10,1')->name('api.deployments.store');
                Route::patch('/despliegues/{deployment}', [DeploymentController::class, 'update'])->whereNumber('deployment')->name('api.deployments.update');

                // S3 · Ciclo de vida
                Route::get('/ciclo', [LifecycleController::class, 'show'])->name('api.projects.lifecycle');
                Route::put('/ciclo', [LifecycleController::class, 'configure'])->name('api.projects.lifecycle.configure');
                Route::post('/ciclo/avanzar', [LifecycleController::class, 'advance'])->name('api.projects.lifecycle.advance');
                Route::post('/ciclo/puertas/{gate}', [LifecycleController::class, 'approveGate'])->whereNumber('gate')->name('api.projects.lifecycle.gate');
                Route::delete('/ciclo/puertas/{gate}', [LifecycleController::class, 'revokeGate'])->whereNumber('gate')->name('api.projects.lifecycle.gate.revoke');
                Route::get('/ciclo/bitacora', [LifecycleController::class, 'log'])->name('api.projects.lifecycle.log');
                Route::get('/ciclo/trazabilidad', [LifecycleController::class, 'traceability'])->name('api.projects.lifecycle.trace');

                // S3 · Integraciones (webhooks de salida)
                Route::get('/integraciones', [IntegrationController::class, 'index'])->name('api.integrations');
                Route::post('/integraciones/webhooks', [IntegrationController::class, 'store'])->name('api.webhooks.store');
                Route::patch('/integraciones/webhooks/{webhook}', [IntegrationController::class, 'update'])->whereNumber('webhook')->name('api.webhooks.update');
                Route::delete('/integraciones/webhooks/{webhook}', [IntegrationController::class, 'destroy'])->whereNumber('webhook')->name('api.webhooks.destroy');
                Route::post('/integraciones/webhooks/{webhook}/probar', [IntegrationController::class, 'test'])->whereNumber('webhook')->middleware('throttle:10,1')->name('api.webhooks.test');

                Route::get('/actividad', [IssueController::class, 'activity'])->name('api.projects.activity');
                Route::get('/incidencias', [IssueController::class, 'index'])->name('api.issues');
                Route::post('/incidencias', [IssueController::class, 'store'])->name('api.issues.store');
                Route::get('/incidencias/{number}', [IssueController::class, 'show'])->whereNumber('number')->name('api.issues.show');
                Route::patch('/incidencias/{number}', [IssueController::class, 'update'])->whereNumber('number')->name('api.issues.update');
                Route::delete('/incidencias/{number}', [IssueController::class, 'destroy'])->whereNumber('number')->name('api.issues.destroy');
                Route::post('/incidencias/{number}/clonar', [IssueController::class, 'clone'])->whereNumber('number')->name('api.issues.clone');
                Route::post('/incidencias/{number}/comentarios', [IssueController::class, 'comment'])->whereNumber('number')->middleware('throttle:30,1')->name('api.issues.comment');
                Route::patch('/incidencias/{number}/comentarios/{comment}', [IssueController::class, 'updateComment'])->whereNumber(['number', 'comment'])->name('api.issues.comment.update');
                Route::delete('/incidencias/{number}/comentarios/{comment}', [IssueController::class, 'destroyComment'])->whereNumber(['number', 'comment'])->name('api.issues.comment.destroy');
            });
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
