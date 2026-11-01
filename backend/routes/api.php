<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CiUploadController;
use App\Http\Controllers\Api\GitHubWebhookController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\OpsController;
use App\Http\Controllers\Api\OrgPlanningController;
use App\Http\Controllers\Api\OrgSettingsController;
use App\Http\Controllers\Api\OrgUsersController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\Projects\CodeController;
use App\Http\Controllers\Api\Projects\DeliveryController;
use App\Http\Controllers\Api\Projects\DeploymentController;
use App\Http\Controllers\Api\Projects\DocController;
use App\Http\Controllers\Api\Projects\FileController;
use App\Http\Controllers\Api\Projects\FindingController;
use App\Http\Controllers\Api\Projects\FormController;
use App\Http\Controllers\Api\Projects\ImportController;
use App\Http\Controllers\Api\Projects\IntegrationController;
use App\Http\Controllers\Api\Projects\IssueController;
use App\Http\Controllers\Api\Projects\LifecycleController;
use App\Http\Controllers\Api\Projects\MyWorkController;
use App\Http\Controllers\Api\Projects\PlanningController;
use App\Http\Controllers\Api\Projects\ProjectConfigController;
use App\Http\Controllers\Api\Projects\ProjectController;
use App\Http\Controllers\Api\Projects\ProjectMemberController;
use App\Http\Controllers\Api\Projects\ProjectTeamController;
use App\Http\Controllers\Api\Projects\SecurityController;
use App\Http\Controllers\Api\Projects\SprintController;
use App\Http\Controllers\Api\Projects\VersionController;
use App\Http\Controllers\Api\RolesController;
use App\Http\Controllers\Api\RunnerApiController;
use App\Http\Controllers\Api\RunnersController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\TimeController;
use Illuminate\Support\Facades\Route;

/*
| Rutas públicas: apariencia, ingreso, recuperación e invitaciones. Todas con límite de pedidos.
*/
Route::get('/apariencia', [SystemController::class, 'appearance'])->name('api.appearance');
Route::get('/estado', [SystemController::class, 'status'])->name('api.status');
// S5 · Salud para un monitor externo: solo bien o mal, sin detalles.
Route::get('/salud', [OpsController::class, 'status'])->middleware('throttle:60,1')->name('api.health');
Route::get('/organizaciones/{orgId}/{kind}', [OrgSettingsController::class, 'image'])->whereIn('kind', ['logo', 'favicon', 'fondo'])->name('api.org.image');

// S7a · Formularios: los públicos se responden sin iniciar sesión (límite por IP); los internos piden sesión.
Route::get('/formularios/{token}', [FormController::class, 'showPublic'])->middleware('throttle:formulario-ver')->name('api.forms.public');
Route::post('/formularios/{token}', [FormController::class, 'submitPublic'])->middleware('throttle:formulario-enviar')->name('api.forms.public.submit');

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
| S4 · Sin sesión, con token propio: el CI envía resultados y los runners piden trabajos.
*/
Route::post('/v1/escaneos', CiUploadController::class)->middleware('throttle:30,1')->name('api.ci.scans');
Route::get('/v1/reglas', [CiUploadController::class, 'rules'])->middleware('throttle:30,1')->name('api.ci.rules');
Route::prefix('runner')->middleware('throttle:240,1')->group(function () {
    Route::get('/configuracion', [RunnerApiController::class, 'config'])->name('api.runner.config');
    Route::get('/reglas', [RunnerApiController::class, 'rules'])->name('api.runner.rules');
    Route::post('/trabajo', [RunnerApiController::class, 'claim'])->name('api.runner.claim');
    Route::get('/trabajos/{job}/archivo', [RunnerApiController::class, 'download'])->whereNumber('job')->name('api.runner.download');
    Route::post('/trabajos/{job}/registro', [RunnerApiController::class, 'log'])->whereNumber('job')->name('api.runner.log');
    Route::post('/trabajos/{job}/resultados', [RunnerApiController::class, 'finish'])->whereNumber('job')->name('api.runner.finish');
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
                Route::put('/seguridad-entrega', [OrgSettingsController::class, 'updateDelivery'])->name('api.org.delivery');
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

            // S4 · Integraciones externas y runners propios de la organización
            Route::middleware('org:settings_manage')->group(function () {
                Route::get('/integraciones', [RunnersController::class, 'orgIndex'])->name('api.org.integrations');
                Route::post('/runners', [RunnersController::class, 'orgStore'])->middleware('throttle:10,1')->name('api.org.runners.store');
                Route::delete('/runners/{runner}', [RunnersController::class, 'orgRevoke'])->whereNumber('runner')->name('api.org.runners.revoke');
            });
        });

        // Proyectos e incidencias (S2). Cada controlador revisa los permisos del proyecto.
        Route::middleware('org')->group(function () {
            Route::get('/mi-trabajo', [MyWorkController::class, 'index'])->name('api.my_work');

            // S7a · Personas y equipos
            Route::get('/personas/{user}', [PeopleController::class, 'show'])->whereNumber('user')->name('api.people.show');
            Route::put('/personas/{user}/github', [PeopleController::class, 'updateGithub'])->whereNumber('user')->name('api.people.github');
            Route::get('/equipos', [PeopleController::class, 'teams'])->name('api.teams');
            Route::post('/equipos', [PeopleController::class, 'storeTeam'])->name('api.teams.store');
            Route::put('/equipos/{team}', [PeopleController::class, 'updateTeam'])->whereNumber('team')->name('api.teams.update');
            Route::delete('/equipos/{team}', [PeopleController::class, 'destroyTeam'])->whereNumber('team')->name('api.teams.destroy');

            // S6 · Planificación de la organización y registro de horas
            Route::get('/hoja-de-ruta', [OrgPlanningController::class, 'roadmap'])->name('api.roadmap');
            Route::get('/calendario', [OrgPlanningController::class, 'calendar'])->name('api.calendar');
            Route::get('/carga', [OrgPlanningController::class, 'workload'])->name('api.workload');
            Route::put('/carga/{user}', [OrgPlanningController::class, 'updateCapacity'])->whereNumber('user')->name('api.workload.capacity');
            Route::get('/objetivos', [OrgPlanningController::class, 'objectives'])->name('api.objectives');
            Route::post('/objetivos', [OrgPlanningController::class, 'storeObjective'])->name('api.objectives.store');
            Route::put('/objetivos/{objective}', [OrgPlanningController::class, 'updateObjective'])->whereNumber('objective')->name('api.objectives.update');
            Route::delete('/objetivos/{objective}', [OrgPlanningController::class, 'destroyObjective'])->whereNumber('objective')->name('api.objectives.destroy');
            Route::patch('/resultados-clave/{keyResult}', [OrgPlanningController::class, 'updateKeyResult'])->whereNumber('keyResult')->name('api.key_results.update');
            Route::get('/portafolios', [OrgPlanningController::class, 'portfolios'])->name('api.portfolios');
            Route::post('/portafolios', [OrgPlanningController::class, 'storePortfolio'])->name('api.portfolios.store');
            Route::put('/portafolios/{portfolio}', [OrgPlanningController::class, 'updatePortfolio'])->whereNumber('portfolio')->name('api.portfolios.update');
            Route::delete('/portafolios/{portfolio}', [OrgPlanningController::class, 'destroyPortfolio'])->whereNumber('portfolio')->name('api.portfolios.destroy');
            Route::get('/tiempo', [TimeController::class, 'index'])->name('api.time');
            Route::post('/tiempo', [TimeController::class, 'store'])->middleware('throttle:60,1')->name('api.time.store');
            Route::patch('/tiempo/{entry}', [TimeController::class, 'update'])->whereNumber('entry')->name('api.time.update');
            Route::delete('/tiempo/{entry}', [TimeController::class, 'destroy'])->whereNumber('entry')->name('api.time.destroy');
            Route::post('/tiempo/temporizador', [TimeController::class, 'startTimer'])->middleware('throttle:30,1')->name('api.time.timer.start');
            Route::delete('/tiempo/temporizador', [TimeController::class, 'stopTimer'])->name('api.time.timer.stop');

            // S5 · Inicio, semáforo de entregas y avisos
            Route::get('/inicio', [HomeController::class, 'home'])->name('api.home');
            Route::get('/entregas', [HomeController::class, 'semaphore'])->name('api.semaphore');
            Route::get('/avisos', [HomeController::class, 'notices'])->name('api.notices');
            Route::post('/avisos/leidos', [HomeController::class, 'readAllNotices'])->name('api.notices.read_all');
            Route::post('/avisos/{notice}/leido', [HomeController::class, 'readNotice'])->whereNumber('notice')->name('api.notices.read');
            Route::get('/avisos/preferencias', [HomeController::class, 'noticePrefs'])->name('api.notices.prefs');
            Route::put('/avisos/preferencias', [HomeController::class, 'updateNoticePrefs'])->name('api.notices.prefs.update');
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

                // S7a · Archivos, documentación, formularios, importar y equipos vinculados
                Route::get('/archivos', [FileController::class, 'index'])->name('api.files');
                Route::post('/archivos', [FileController::class, 'store'])->middleware('throttle:30,1')->name('api.files.store');
                Route::get('/archivos/{file}/descargar', [FileController::class, 'download'])->whereNumber('file')->name('api.files.download');
                Route::patch('/archivos/{file}', [FileController::class, 'update'])->whereNumber('file')->name('api.files.update');
                Route::delete('/archivos/{file}', [FileController::class, 'destroy'])->whereNumber('file')->name('api.files.destroy');
                Route::get('/documentacion', [DocController::class, 'index'])->name('api.docs');
                Route::post('/documentacion', [DocController::class, 'store'])->name('api.docs.store');
                Route::get('/documentacion/{page}', [DocController::class, 'show'])->whereNumber('page')->name('api.docs.show');
                Route::put('/documentacion/{page}', [DocController::class, 'update'])->whereNumber('page')->name('api.docs.update');
                Route::delete('/documentacion/{page}', [DocController::class, 'destroy'])->whereNumber('page')->name('api.docs.destroy');
                Route::get('/documentacion/{page}/versiones/{version}', [DocController::class, 'version'])->whereNumber(['page', 'version'])->name('api.docs.version');
                Route::post('/documentacion/{page}/versiones/{version}/recuperar', [DocController::class, 'restore'])->whereNumber(['page', 'version'])->name('api.docs.restore');
                Route::post('/documentacion/{page}/evidencia-f7', [DocController::class, 'markF7'])->whereNumber('page')->name('api.docs.f7');
                Route::get('/formularios', [FormController::class, 'index'])->name('api.forms');
                Route::post('/formularios', [FormController::class, 'store'])->name('api.forms.store');
                Route::put('/formularios/{form}', [FormController::class, 'update'])->whereNumber('form')->name('api.forms.update');
                Route::delete('/formularios/{form}', [FormController::class, 'destroy'])->whereNumber('form')->name('api.forms.destroy');
                Route::post('/formularios/{form}/enlace', [FormController::class, 'rotate'])->whereNumber('form')->name('api.forms.rotate');
                Route::get('/formularios/{form}/envios', [FormController::class, 'submissions'])->whereNumber('form')->name('api.forms.submissions');
                Route::get('/importar/plantilla', [ImportController::class, 'template'])->name('api.import.template');
                Route::post('/importar/vista-previa', [ImportController::class, 'preview'])->middleware('throttle:20,1')->name('api.import.preview');
                Route::post('/importar', [ImportController::class, 'confirm'])->middleware('throttle:10,1')->name('api.import.confirm');
                Route::get('/equipos', [ProjectTeamController::class, 'index'])->name('api.project_teams');
                Route::put('/equipos', [ProjectTeamController::class, 'link'])->name('api.project_teams.link');
                Route::post('/equipos/invitar', [ProjectTeamController::class, 'invite'])->name('api.project_teams.invite');

                // S6 · Planificación del proyecto
                Route::get('/gantt', [PlanningController::class, 'gantt'])->name('api.planning.gantt');
                Route::get('/calendario', [PlanningController::class, 'calendar'])->name('api.planning.calendar');
                Route::get('/dependencias', [PlanningController::class, 'dependencies'])->name('api.planning.deps');
                Route::post('/dependencias', [PlanningController::class, 'storeDependency'])->name('api.planning.deps.store');
                Route::delete('/dependencias/{dependency}', [PlanningController::class, 'destroyDependency'])->whereNumber('dependency')->name('api.planning.deps.destroy');
                Route::get('/carga', [PlanningController::class, 'workload'])->name('api.planning.workload');
                Route::put('/carga/{member}', [PlanningController::class, 'updateCapacity'])->whereNumber('member')->name('api.planning.workload.capacity');
                Route::get('/riesgos', [PlanningController::class, 'risks'])->name('api.risks');
                Route::post('/riesgos', [PlanningController::class, 'storeRisk'])->name('api.risks.store');
                Route::patch('/riesgos/{risk}', [PlanningController::class, 'updateRisk'])->whereNumber('risk')->name('api.risks.update');
                Route::delete('/riesgos/{risk}', [PlanningController::class, 'destroyRisk'])->whereNumber('risk')->name('api.risks.destroy');

                // S5 · Entrega y Estándar mínimo
                Route::get('/entrega', [DeliveryController::class, 'show'])->name('api.delivery');
                Route::post('/entrega/forzar', [DeliveryController::class, 'force'])->middleware('throttle:10,1')->name('api.delivery.force');
                Route::post('/entrega/puntos/{code}', [DeliveryController::class, 'check'])->where('code', '[SFsf][0-9]{1,2}')->middleware('throttle:30,1')->name('api.delivery.check');
                Route::delete('/entrega/puntos/{code}', [DeliveryController::class, 'uncheck'])->where('code', '[SFsf][0-9]{1,2}')->name('api.delivery.uncheck');
                Route::get('/entrega/puntos/{code}/archivo', [DeliveryController::class, 'evidence'])->where('code', '[SFsf][0-9]{1,2}')->name('api.delivery.evidence');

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

                // S4 · Seguridad
                Route::prefix('seguridad')->group(function () {
                    Route::get('/', [SecurityController::class, 'summary'])->name('api.security');
                    Route::get('/activos', [SecurityController::class, 'assets'])->name('api.security.assets');
                    Route::post('/activos', [SecurityController::class, 'storeAsset'])->name('api.security.assets.store');
                    Route::patch('/activos/{asset}', [SecurityController::class, 'updateAsset'])->whereNumber('asset')->name('api.security.assets.update');
                    Route::post('/activos/{asset}/carta', [SecurityController::class, 'uploadAuthorization'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.letter');
                    Route::get('/activos/{asset}/carta', [SecurityController::class, 'downloadAuthorization'])->whereNumber('asset')->name('api.security.assets.letter.download');
                    Route::post('/activos/{asset}/archivo', [SecurityController::class, 'uploadZip'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.zip');
                    Route::put('/activos/{asset}/perfil', [SecurityController::class, 'updateProfile'])->whereNumber('asset')->name('api.security.assets.profile');
                    Route::get('/escaneos', [SecurityController::class, 'jobs'])->name('api.security.jobs');
                    // S5 · Hallazgos
                    Route::get('/hallazgos', [FindingController::class, 'index'])->name('api.findings');
                    Route::post('/hallazgos/lote', [FindingController::class, 'bulk'])->middleware('throttle:20,1')->name('api.findings.bulk');
                    Route::get('/hallazgos/{finding}', [FindingController::class, 'show'])->whereNumber('finding')->name('api.findings.show');
                    Route::patch('/hallazgos/{finding}', [FindingController::class, 'update'])->whereNumber('finding')->name('api.findings.update');
                    Route::post('/hallazgos/{finding}/incidencia', [FindingController::class, 'createIssue'])->whereNumber('finding')->name('api.findings.issue');
                    Route::post('/hallazgos/{finding}/decision', [FindingController::class, 'decide'])->whereNumber('finding')->name('api.findings.decide');
                    Route::delete('/hallazgos/{finding}/decision', [FindingController::class, 'revokeDecision'])->whereNumber('finding')->name('api.findings.decide.revoke');
                    Route::post('/escaneos', [SecurityController::class, 'scanNow'])->middleware('throttle:20,1')->name('api.security.jobs.store');
                    Route::post('/escaneos/subir', [SecurityController::class, 'upload'])->middleware('throttle:20,1')->name('api.security.jobs.upload');
                    Route::post('/escaneos/{job}/cancelar', [SecurityController::class, 'cancel'])->whereNumber('job')->name('api.security.jobs.cancel');
                    Route::post('/escaneos/{job}/reintentar', [SecurityController::class, 'retry'])->whereNumber('job')->name('api.security.jobs.retry');
                    Route::get('/ci', [SecurityController::class, 'ci'])->name('api.security.ci');
                    Route::post('/ci/tokens', [SecurityController::class, 'createToken'])->middleware('throttle:10,1')->name('api.security.ci.tokens.store');
                    Route::delete('/ci/tokens/{token}', [SecurityController::class, 'revokeToken'])->whereNumber('token')->name('api.security.ci.tokens.revoke');
                });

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
            Route::get('/runners', [RunnersController::class, 'platformIndex'])->name('api.platform.runners');
            Route::post('/runners', [RunnersController::class, 'platformStore'])->middleware('throttle:10,1')->name('api.platform.runners.store');
            Route::delete('/runners/{runner}', [RunnersController::class, 'platformRevoke'])->whereNumber('runner')->name('api.platform.runners.revoke');
            Route::put('/integraciones', [RunnersController::class, 'updateIntel'])->name('api.platform.intel');
            Route::post('/integraciones/{source}/archivo', [RunnersController::class, 'uploadIntel'])->whereIn('source', ['epss', 'kev'])->middleware('throttle:10,1')->name('api.platform.intel.upload');
            Route::post('/integraciones/sincronizar', [RunnersController::class, 'syncIntel'])->middleware('throttle:3,1')->name('api.platform.intel.sync');
            // S5 · copias y salud
            Route::get('/copias', [OpsController::class, 'index'])->name('api.platform.backups');
            Route::post('/copias', [OpsController::class, 'store'])->middleware('throttle:10,1')->name('api.platform.backups.store');
            Route::post('/copias/{backup}/descargar', [OpsController::class, 'download'])->whereNumber('backup')->middleware('throttle:10,1')->name('api.platform.backups.download');
            Route::get('/salud', [OpsController::class, 'health'])->name('api.platform.health');
        });
    });
});
