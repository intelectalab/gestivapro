<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AiChatController;
use App\Http\Controllers\Api\AiProfilesController;
use App\Http\Controllers\Api\AiReviewersController;
use App\Http\Controllers\Api\AiSettingsController;
use App\Http\Controllers\Api\AiUsageController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\CiUploadController;
use App\Http\Controllers\Api\CommsController;
use App\Http\Controllers\Api\DefectController;
use App\Http\Controllers\Api\GitHubWebhookController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\HelpQueriesController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\OpsController;
use App\Http\Controllers\Api\OrgPlanningController;
use App\Http\Controllers\Api\OrgSettingsController;
use App\Http\Controllers\Api\OrgUsersController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PlatformBillingController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PlatformMailController;
use App\Http\Controllers\Api\PlatformModeController;
use App\Http\Controllers\Api\PlatformOperationController;
use App\Http\Controllers\Api\PlatformPaymentsController;
use App\Http\Controllers\Api\PlatformWatchController;
use App\Http\Controllers\Api\PortfolioBoardController;
use App\Http\Controllers\Api\Projects\AiAppSecController;
use App\Http\Controllers\Api\Projects\AiController;
use App\Http\Controllers\Api\Projects\AiFixController;
use App\Http\Controllers\Api\Projects\AiScheduleController;
use App\Http\Controllers\Api\Projects\AiSupervisorController;
use App\Http\Controllers\Api\Projects\AiVerificationController;
use App\Http\Controllers\Api\Projects\AutomationController;
use App\Http\Controllers\Api\Projects\CodeController;
use App\Http\Controllers\Api\Projects\DeliveryController;
use App\Http\Controllers\Api\Projects\DeliveryRecordController;
use App\Http\Controllers\Api\Projects\DeploymentController;
use App\Http\Controllers\Api\Projects\DocController;
use App\Http\Controllers\Api\Projects\FileController;
use App\Http\Controllers\Api\Projects\FindingController;
use App\Http\Controllers\Api\Projects\FormController;
use App\Http\Controllers\Api\Projects\GanttController;
use App\Http\Controllers\Api\Projects\ImportController;
use App\Http\Controllers\Api\Projects\IntegrationController;
use App\Http\Controllers\Api\Projects\IssueController;
use App\Http\Controllers\Api\Projects\KitImportController;
use App\Http\Controllers\Api\Projects\LifecycleController;
use App\Http\Controllers\Api\Projects\MyWorkController;
use App\Http\Controllers\Api\Projects\PentestController;
use App\Http\Controllers\Api\Projects\PlanningController;
use App\Http\Controllers\Api\Projects\ProjectConfigController;
use App\Http\Controllers\Api\Projects\ProjectController;
use App\Http\Controllers\Api\Projects\ProjectMemberController;
use App\Http\Controllers\Api\Projects\ProjectReportsController;
use App\Http\Controllers\Api\Projects\ProjectTeamController;
use App\Http\Controllers\Api\Projects\SbomController;
use App\Http\Controllers\Api\Projects\SecurityController;
use App\Http\Controllers\Api\Projects\SprintController;
use App\Http\Controllers\Api\Projects\TechnologyController;
use App\Http\Controllers\Api\Projects\TestingController;
use App\Http\Controllers\Api\Projects\ThreatModelController;
use App\Http\Controllers\Api\Projects\VersionController;
use App\Http\Controllers\Api\Projects\ZapAuthController;
use App\Http\Controllers\Api\QualityController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\RolesController;
use App\Http\Controllers\Api\RunnerApiController;
use App\Http\Controllers\Api\RunnersController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SignupController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\TimeController;
use App\Http\Controllers\Api\TrashController;
use App\Http\Controllers\Api\VendorController;
use App\Models\AiProvider;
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

// S11 · Verificación pública de un informe de auditoría (el QR del PDF): sin sesión, límite por IP.
Route::get('/verificar/{token}', [AuditController::class, 'verify'])->middleware('throttle:verificar')->name('api.audits.verify');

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
    // S14 · Registro público (apagado de fábrica) y confirmación del correo.
    Route::get('/registro', [SignupController::class, 'show'])->middleware('commercial')->name('api.signup');
    Route::post('/registro/confirmar', [SignupController::class, 'confirm'])->middleware('throttle:10,1')->middleware('commercial')->name('api.signup.confirm');
    // Aviso entrante de GitHub: sin sesión, pero firmado con el secreto del repositorio (S3).
    Route::post('/github/webhook/{token}', GitHubWebhookController::class)->name('api.github.webhook');
});

// S14-1: pocos registros por IP (además del campo trampa y el tiempo mínimo). S14-4: avisos de Mercado Pago, firmados.
Route::post('/registro', [SignupController::class, 'store'])->middleware('throttle:5,60')->middleware('commercial')->name('api.signup.store');
Route::post('/pagos/mercadopago/aviso', [SignupController::class, 'mercadoPago'])->middleware('throttle:240,1')->middleware('commercial')->name('api.billing.webhook');

/*
| S4 · Sin sesión, con token propio: el CI envía resultados y los runners piden trabajos.
*/
Route::post('/v1/escaneos', CiUploadController::class)->middleware('throttle:ci')->name('api.ci.scans');
Route::get('/v1/escaneos/{scan}', [CiUploadController::class, 'status'])->whereNumber('scan')->middleware('throttle:ci')->name('api.ci.scans.status');
Route::get('/v1/reglas', [CiUploadController::class, 'rules'])->middleware('throttle:ci')->name('api.ci.rules');
Route::get('/v1/compuerta', [CiUploadController::class, 'gate'])->middleware('throttle:ci')->name('api.ci.gate');
Route::post('/v1/pruebas', [CiUploadController::class, 'tests'])->middleware('throttle:ci')->name('api.ci.tests');
Route::post('/v1/contrato', [CiUploadController::class, 'contract'])->middleware('throttle:ci')->name('api.ci.contract');
Route::prefix('runner')->middleware('throttle:runner')->group(function () {
    Route::post('/trabajos/{job}/ping', [RunnerApiController::class, 'ping'])->whereNumber('job')->name('api.runner.ping');
    Route::get('/configuracion', [RunnerApiController::class, 'config'])->name('api.runner.config');
    Route::get('/reglas', [RunnerApiController::class, 'rules'])->name('api.runner.rules');
    Route::post('/prueba-regla', [RunnerApiController::class, 'claimRuleTest'])->name('api.runner.rule_test');
    Route::post('/prueba-sesion', [RunnerApiController::class, 'claimLoginTest'])->name('api.runner.login_test');
    Route::post('/prueba-sesion/{profile}', [RunnerApiController::class, 'loginTestResult'])->whereNumber('profile')->name('api.runner.login_test.result');
    Route::post('/prueba-regla/{rule}', [RunnerApiController::class, 'ruleTestResult'])->whereNumber('rule')->name('api.runner.rule_test.result');
    Route::post('/trabajo', [RunnerApiController::class, 'claim'])->name('api.runner.claim');
    Route::get('/trabajos/{job}/archivo', [RunnerApiController::class, 'download'])->whereNumber('job')->name('api.runner.download');
    Route::post('/trabajos/{job}/registro', [RunnerApiController::class, 'log'])->whereNumber('job')->name('api.runner.log');
    Route::post('/trabajos/{job}/resultados', [RunnerApiController::class, 'finish'])->whereNumber('job')->name('api.runner.finish');
    // S37 (A): el runner entrega las partes de la revisión completa con IA y avisa cuando terminó.
    Route::post('/trabajos/{job}/revision-ia', [RunnerApiController::class, 'reviewPart'])->whereNumber('job')->name('api.runner.review_part');
    Route::post('/trabajos/{job}/revision-ia/fin', [RunnerApiController::class, 'reviewDone'])->whereNumber('job')->name('api.runner.review_done');
    // S47 (KIT-04): evidencia del avance del kit (runner de código 1.2.0)
    Route::post('/trabajos/{job}/kit-ia', [RunnerApiController::class, 'kitEvidence'])->whereNumber('job')->name('api.runner.kit_evidence');
    Route::post('/trabajos/{job}/kit-ia/fin', [RunnerApiController::class, 'kitDone'])->whereNumber('job')->name('api.runner.kit_done');
});

/*
| Con sesión. Lo mínimo para completar la cuenta (cambiar contraseña, activar segundo factor)
| no exige tener la cuenta lista.
*/
Route::middleware(['auth:sanctum', 'throttle:usuario'])->group(function () {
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
                Route::get('/entregas/perfiles', [OrgSettingsController::class, 'deliveryProfiles'])->name('api.org.delivery_profiles');
                // S30 · IA por uso, política de datos y tope mensual (SUP-01).
                Route::get('/ia', [AiSettingsController::class, 'index'])->name('api.org.ai_settings');
                // S39-1 · IA revisoras (varias, se eligen en cada análisis).
                Route::get('/ia/revisores', [AiReviewersController::class, 'index'])->name('api.org.ai_reviewers');
                Route::put('/ia/revisores/ajustes', [AiReviewersController::class, 'updateRules'])->middleware('throttle:20,1')->name('api.org.ai_reviewers.rules');
                Route::post('/ia/revisores', [AiReviewersController::class, 'store'])->middleware('throttle:20,1')->name('api.org.ai_reviewers.store');
                Route::put('/ia/revisores/{reviewer}', [AiReviewersController::class, 'update'])->whereNumber('reviewer')->middleware('throttle:20,1')->name('api.org.ai_reviewers.update');
                Route::delete('/ia/revisores/{reviewer}', [AiReviewersController::class, 'destroy'])->whereNumber('reviewer')->name('api.org.ai_reviewers.destroy');
                Route::put('/ia/tope', [AiSettingsController::class, 'budget'])->name('api.org.ai_settings.budget');
                // S48 (AYU-03) · Quiénes responden las consultas a una persona
                Route::get('/consultas/responsables', [HelpQueriesController::class, 'responders'])->name('api.org.help_responders');
                Route::put('/consultas/responsables', [HelpQueriesController::class, 'updateResponders'])->name('api.org.help_responders.update');
                // S48 (IAJ-03) · Consumo de IA por proyecto y tope propio de cada proyecto
                Route::get('/ia/consumo', [AiUsageController::class, 'index'])->name('api.org.ai_usage');
                Route::put('/ia/consumo/{project}', [AiUsageController::class, 'updateCap'])->name('api.org.ai_usage.cap');
                Route::post('/ia/probar', [AiSettingsController::class, 'test'])->middleware('throttle:10,1')->name('api.org.ai_settings.test');
                Route::put('/ia/supervisor-otras', [AiSettingsController::class, 'supervisorCrossUpdate'])->middleware('throttle:20,1')->name('api.org.ai_settings.supervisor_cross');
                Route::put('/ia/{usage}', [AiSettingsController::class, 'update'])->whereIn('usage', array_keys(AiProvider::USAGES))->name('api.org.ai_settings.update');
                Route::put('/entregas/perfiles', [OrgSettingsController::class, 'updateDeliveryProfiles'])->name('api.org.delivery_profiles.update');
                Route::put('/politica-licencias', [SbomController::class, 'updatePolicy'])->name('api.org.licenses');
                Route::put('/auditorias', [OrgSettingsController::class, 'updateAudits'])->name('api.org.audits');
                // S12 · Asistente con IA (clave propia de la organización)
                Route::get('/asistente', [VendorController::class, 'assistant'])->name('api.org.ai');
                Route::put('/asistente', [VendorController::class, 'updateAssistant'])->middleware('throttle:10,1')->name('api.org.ai.update');
                // S7b · Recordatorios y plantillas de correo
                Route::get('/recordatorios', [CommsController::class, 'reminders'])->name('api.org.reminders');
                Route::put('/recordatorios', [CommsController::class, 'updateReminders'])->name('api.org.reminders.update');
                Route::get('/plantillas-correo', [CommsController::class, 'templates'])->name('api.org.templates');
                Route::put('/plantillas-correo/{key}', [CommsController::class, 'updateTemplate'])->name('api.org.templates.update');
                Route::delete('/plantillas-correo/{key}', [CommsController::class, 'resetTemplate'])->name('api.org.templates.reset');
                Route::post('/plantillas-correo/{key}/vista-previa', [CommsController::class, 'previewTemplate'])->name('api.org.templates.preview');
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
            Route::post('/bitacora/verificar', [AuditLogController::class, 'verify'])->middleware(['org:audit_log_view', 'throttle:6,1'])->name('api.org.audit.verify');
            Route::get('/bitacora/exportar', [AuditLogController::class, 'export'])->middleware(['org:audit_log_view', 'throttle:10,1'])->name('api.org.audit.export');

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

            // S38-7 · Chat con la IA del asistente: dentro de la organización, solo sobre proyectos a los que la persona tiene acceso.
            Route::get('/ia/estado', [AiChatController::class, 'status'])->middleware('throttle:60,1')->name('api.ia.status');
            // S48 (AYU-01, AYU-03) · Consultas: ayuda con los artículos (con o sin IA) y preguntar a una persona
            Route::get('/ayuda/estado', [HelpController::class, 'status'])->name('api.help.status');
            Route::post('/ayuda/consulta', [HelpController::class, 'ask'])->middleware('throttle:20,1')->name('api.help.ask');
            Route::get('/ayuda/consultas', [HelpQueriesController::class, 'index'])->name('api.help.queries');
            Route::post('/ayuda/consultas', [HelpQueriesController::class, 'store'])->middleware('throttle:10,1')->name('api.help.queries.store');
            Route::get('/ayuda/consultas/{query}', [HelpQueriesController::class, 'show'])->whereNumber('query')->name('api.help.queries.show');
            Route::post('/ayuda/consultas/{query}/mensajes', [HelpQueriesController::class, 'reply'])->whereNumber('query')->middleware('throttle:30,1')->name('api.help.queries.reply');
            Route::post('/ayuda/consultas/{query}/cerrar', [HelpQueriesController::class, 'close'])->whereNumber('query')->name('api.help.queries.close');
            Route::get('/ayuda/articulos-por-escribir', [HelpQueriesController::class, 'missing'])->name('api.help.missing');
            Route::post('/ia/chat', [AiChatController::class, 'chat'])->middleware('throttle:20,1')->name('api.ia.chat');

            // S8 · Reportes, exportaciones, envíos programados y dashboards
            Route::get('/reportes', [ReportsController::class, 'index'])->name('api.reports');
            Route::get('/reportes/{report}', [ReportsController::class, 'show'])->whereAlpha('report')->name('api.reports.show');
            Route::get('/reportes/{report}/descargar.{format}', [ReportsController::class, 'export'])->whereAlpha('report')->whereIn('format', ['csv', 'xlsx', 'pdf'])->middleware('throttle:30,1')->name('api.reports.export');
            Route::post('/reportes-programados', [ReportsController::class, 'storeSchedule'])->name('api.reports.schedule');
            Route::delete('/reportes-programados/{schedule}', [ReportsController::class, 'destroySchedule'])->whereNumber('schedule')->name('api.reports.schedule.destroy');
            Route::get('/dashboards', [ReportsController::class, 'dashboards'])->name('api.dashboards');
            Route::post('/dashboards', [ReportsController::class, 'storeDashboard'])->name('api.dashboards.store');
            Route::put('/dashboards/{dashboard}', [ReportsController::class, 'updateDashboard'])->whereNumber('dashboard')->name('api.dashboards.update');
            Route::delete('/dashboards/{dashboard}', [ReportsController::class, 'destroyDashboard'])->whereNumber('dashboard')->name('api.dashboards.destroy');
            Route::get('/widgets/{type}', [ReportsController::class, 'widget'])->name('api.widgets');

            // S12 · Proveedores
            Route::get('/proveedores', [VendorController::class, 'index'])->name('api.vendors');
            Route::get('/proveedores/{vendor}', [VendorController::class, 'show'])->whereNumber('vendor')->name('api.vendors.show');
            Route::put('/proveedores/{vendor}', [VendorController::class, 'update'])->whereNumber('vendor')->middleware('org:settings_manage')->name('api.vendors.update');

            // S11 · Auditorías, normas, pentest, informe y portal del cliente
            // S14-3: tras bajar de plan se sigue viendo lo que existe; crear y cambiar pide un plan con auditorías.
            Route::middleware('plan:audits,write')->group(function () {
                Route::get('/auditorias', [AuditController::class, 'index'])->name('api.audits');
                Route::post('/auditorias', [AuditController::class, 'store'])->middleware('throttle:20,1')->name('api.audits.store');
                Route::get('/auditorias/acceso', [AuditController::class, 'access'])->name('api.audits.access');
                Route::get('/auditorias/normas', [AuditController::class, 'standards'])->name('api.audits.standards');
                Route::post('/auditorias/normas', [AuditController::class, 'storeStandard'])->middleware(['org:settings_manage', 'throttle:10,1'])->name('api.audits.standards.store');
                Route::delete('/auditorias/normas/{standard}', [AuditController::class, 'destroyStandard'])->whereNumber('standard')->middleware('org:settings_manage')->name('api.audits.standards.destroy');
                Route::get('/auditorias/biblioteca', [AuditController::class, 'library'])->name('api.audits.library');
                Route::get('/auditorias/opciones/{project}', [AuditController::class, 'projectOptions'])->name('api.audits.options');
                Route::prefix('auditorias/{audit}')->whereNumber('audit')->group(function () {
                    Route::get('/', [AuditController::class, 'show'])->name('api.audits.show');
                    Route::put('/', [AuditController::class, 'update'])->name('api.audits.update');
                    Route::delete('/', [AuditController::class, 'destroy'])->name('api.audits.destroy');
                    Route::get('/controles', [AuditController::class, 'controls'])->name('api.audits.controls');
                    Route::post('/controles/lote', [AuditController::class, 'evaluateBulk'])->middleware('throttle:30,1')->name('api.audits.controls.bulk');
                    Route::post('/controles/{control}', [AuditController::class, 'evaluate'])->whereNumber('control')->middleware('throttle:120,1')->name('api.audits.controls.evaluate');
                    Route::get('/hallazgos', [AuditController::class, 'findings'])->name('api.audits.findings');
                    Route::patch('/hallazgos/{finding}', [AuditController::class, 'updateFinding'])->whereNumber('finding')->name('api.audits.findings.update');
                    Route::post('/pentest', [AuditController::class, 'storePentest'])->middleware('throttle:30,1')->name('api.audits.pentest');
                    Route::post('/estado', [AuditController::class, 'transition'])->middleware('throttle:20,1')->name('api.audits.transition');
                    Route::get('/informes/{report}/pdf', [AuditController::class, 'download'])->whereNumber('report')->middleware('throttle:30,1')->name('api.audits.download');
                    Route::post('/comentarios', [AuditController::class, 'comment'])->middleware('throttle:30,1')->name('api.audits.comment');
                });
            });
            Route::middleware('plan:portal')->group(function () {
                Route::get('/portal', [AuditController::class, 'portal'])->name('api.portal');
                Route::get('/portal/{audit}', [AuditController::class, 'portalShow'])->whereNumber('audit')->name('api.portal.show');
            });

            // S7b · Búsqueda, filtros y papelera
            Route::get('/buscar', [SearchController::class, 'search'])->middleware('throttle:60,1')->name('api.search');
            Route::get('/filtros/incidencias', [SearchController::class, 'issues'])->name('api.filters.issues');
            Route::post('/filtros', [SearchController::class, 'storeFilter'])->name('api.filters.store');
            Route::delete('/filtros/{filter}', [SearchController::class, 'destroyFilter'])->whereNumber('filter')->name('api.filters.destroy');
            Route::get('/papelera', [TrashController::class, 'index'])->name('api.trash');
            Route::post('/papelera/{type}/{id}/restaurar', [TrashController::class, 'restore'])->whereNumber('id')->name('api.trash.restore');
            Route::delete('/papelera/{type}/{id}', [TrashController::class, 'destroy'])->whereNumber('id')->name('api.trash.destroy');
            Route::delete('/papelera', [TrashController::class, 'empty'])->name('api.trash.empty');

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
            Route::put('/inicio/preferencias', [HomeController::class, 'savePrefs'])->name('api.home.prefs');
            // S34b · Errores recurrentes (LEC-01 a LEC-03).
            Route::get('/defectos', [DefectController::class, 'index'])->name('api.defects');
            Route::post('/defectos', [DefectController::class, 'store'])->name('api.defects.store');
            Route::patch('/defectos/{pattern}', [DefectController::class, 'update'])->whereNumber('pattern')->name('api.defects.update');
            Route::post('/defectos/{pattern}/curar', [DefectController::class, 'curate'])->whereNumber('pattern')->name('api.defects.curate');
            Route::post('/defectos/{pattern}/apariciones', [DefectController::class, 'occurrence'])->whereNumber('pattern')->name('api.defects.occurrence');
            Route::post('/defectos/reglas', [DefectController::class, 'storeRule'])->name('api.defects.rules.store');
            Route::get('/defectos/reglas/{rule}', [DefectController::class, 'showRule'])->whereNumber('rule')->name('api.defects.rules.show');
            Route::post('/defectos/reglas/{rule}', [DefectController::class, 'ruleAction'])->whereNumber('rule')->name('api.defects.rules.action');
            Route::get('/entregas', [HomeController::class, 'semaphore'])->name('api.semaphore');
            Route::get('/expedientes', [HomeController::class, 'deliveries'])->name('api.deliveries.all');
            Route::get('/calidad', [QualityController::class, 'index'])->name('api.quality');
            // S48 (CAR-01) · Cartera: todos los proyectos que la persona ve, ordenados por riesgo
            Route::get('/cartera', [PortfolioBoardController::class, 'index'])->name('api.portfolio_board');
            Route::put('/cartera/avisos', [PortfolioBoardController::class, 'updateAlerts'])->name('api.portfolio_board.alerts');
            // S49 (IAJ-02) · Perfiles de evaluación con IA (Administrador y líderes de proyectos).
            Route::get('/ia/perfiles', [AiProfilesController::class, 'index'])->name('api.ai_profiles');
            Route::post('/ia/perfiles', [AiProfilesController::class, 'store'])->middleware('throttle:20,1')->name('api.ai_profiles.store');
            Route::put('/ia/perfiles/horario', [AiProfilesController::class, 'updateTime'])->name('api.ai_profiles.time');
            Route::put('/ia/perfiles/{profile}', [AiProfilesController::class, 'update'])->whereNumber('profile')->middleware('throttle:20,1')->name('api.ai_profiles.update');
            Route::delete('/ia/perfiles/{profile}', [AiProfilesController::class, 'destroy'])->whereNumber('profile')->name('api.ai_profiles.destroy');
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
                Route::get('/cabecera', [ProjectController::class, 'header'])->name('api.projects.header');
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
                Route::get('/riesgo-ia', [AiController::class, 'risk'])->name('api.ai.risk');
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

                // S8 · Informes del proyecto
                Route::get('/informes', [ProjectReportsController::class, 'show'])->name('api.projects.reports');

                // S7b · Automatización y seguir incidencias
                Route::get('/automatizacion', [AutomationController::class, 'index'])->name('api.automation');
                Route::post('/automatizacion', [AutomationController::class, 'store'])->name('api.automation.store');
                Route::put('/automatizacion/{rule}', [AutomationController::class, 'update'])->whereNumber('rule')->name('api.automation.update');
                Route::delete('/automatizacion/{rule}', [AutomationController::class, 'destroy'])->whereNumber('rule')->name('api.automation.destroy');
                Route::post('/incidencias/{number}/seguir', [IssueController::class, 'follow'])->whereNumber('number')->name('api.issues.follow');
                Route::delete('/incidencias/{number}/seguir', [IssueController::class, 'unfollow'])->whereNumber('number')->name('api.issues.unfollow');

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
                // S46 (KIT-01, KIT-02) · Importar kit (CSV de Jira de un kit)
                Route::post('/kit/vista-previa', [KitImportController::class, 'preview'])->middleware('throttle:20,1')->name('api.kit.preview');
                Route::post('/kit', [KitImportController::class, 'confirm'])->middleware('throttle:10,1')->name('api.kit.confirm');
                Route::get('/kit/importaciones', [KitImportController::class, 'index'])->name('api.kit.imports');
                Route::get('/equipos', [ProjectTeamController::class, 'index'])->name('api.project_teams');
                Route::put('/equipos', [ProjectTeamController::class, 'link'])->name('api.project_teams.link');
                Route::post('/equipos/invitar', [ProjectTeamController::class, 'invite'])->name('api.project_teams.invite');

                // S6 · Planificación del proyecto
                // S32 y S33 · Cronograma profesional (GAN-01 a GAN-06).
                Route::get('/gantt', [GanttController::class, 'show'])->name('api.planning.gantt');
                Route::post('/gantt/vista-previa', [GanttController::class, 'preview'])->name('api.gantt.preview');
                Route::post('/gantt/mover', [GanttController::class, 'move'])->name('api.gantt.move');
                Route::post('/gantt/deshacer', [GanttController::class, 'undo'])->name('api.gantt.undo');
                Route::patch('/gantt/tareas/{number}', [GanttController::class, 'setTask'])->whereNumber('number')->name('api.gantt.task');
                Route::post('/gantt/enlaces', [GanttController::class, 'storeLink'])->name('api.gantt.links.store');
                Route::patch('/gantt/enlaces/{dependency}', [GanttController::class, 'updateLink'])->whereNumber('dependency')->name('api.gantt.links.update');
                Route::post('/gantt/lineas-base', [GanttController::class, 'storeBaseline'])->name('api.gantt.baselines.store');
                Route::delete('/gantt/lineas-base/{baseline}', [GanttController::class, 'destroyBaseline'])->whereNumber('baseline')->name('api.gantt.baselines.destroy');
                Route::post('/gantt/vistas', [GanttController::class, 'storeView'])->name('api.gantt.views.store');
                Route::put('/gantt/vistas/{view}', [GanttController::class, 'updateView'])->whereNumber('view')->name('api.gantt.views.update');
                Route::delete('/gantt/vistas/{view}', [GanttController::class, 'destroyView'])->whereNumber('view')->name('api.gantt.views.destroy');
                Route::get('/gantt/calendario', [GanttController::class, 'calendar'])->name('api.gantt.calendar');
                Route::put('/gantt/calendario', [GanttController::class, 'updateCalendar'])->name('api.gantt.calendar.update');
                Route::put('/gantt/reprogramacion', [GanttController::class, 'updateReschedule'])->name('api.gantt.reschedule');
                Route::get('/gantt/exportar', [GanttController::class, 'export'])->name('api.gantt.export');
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
                // S28 · Expedientes de entrega por pull request (ENT-01, ENT-02).
                Route::get('/entregas', [DeliveryRecordController::class, 'index'])->name('api.deliveries');
                Route::get('/entregas/politica', [DeliveryRecordController::class, 'policy'])->name('api.deliveries.policy');
                Route::put('/entregas/politica', [DeliveryRecordController::class, 'updatePolicy'])->name('api.deliveries.policy.update');
                Route::get('/entregas/{delivery}', [DeliveryRecordController::class, 'show'])->whereNumber('delivery')->name('api.deliveries.show');
                Route::post('/entregas/{delivery}/evaluar', [DeliveryRecordController::class, 'evaluate'])->whereNumber('delivery')->middleware('throttle:20,1')->name('api.deliveries.evaluate');
                Route::post('/entregas/{delivery}/controles/{control}', [DeliveryRecordController::class, 'decide'])->whereNumber('delivery')->where('control', '[a-z_]+')->name('api.deliveries.decide');
                Route::post('/entregas/{delivery}/vincular', [DeliveryRecordController::class, 'link'])->whereNumber('delivery')->name('api.deliveries.link');
                Route::post('/entregas/{delivery}/revision-diseno', [DeliveryRecordController::class, 'designReview'])->whereNumber('delivery')->name('api.deliveries.design_review');
                Route::post('/entregas/{delivery}/revision-diseno/decidir', [DeliveryRecordController::class, 'decideDesignReview'])->whereNumber('delivery')->name('api.deliveries.design_review.decide');
                Route::put('/entregas/rutas-sensibles', [DeliveryRecordController::class, 'sensitivePaths'])->name('api.deliveries.sensitive_paths');
                Route::post('/entregas/{delivery}/bloqueo', [DeliveryRecordController::class, 'block'])->whereNumber('delivery')->name('api.deliveries.block');
                // S29 · Aprobación, excepciones y QA manual (ENT-03, PRU-01).
                Route::post('/entregas/{delivery}/decision', [DeliveryRecordController::class, 'decision'])->whereNumber('delivery')->middleware('throttle:10,1')->name('api.deliveries.decision');
                Route::post('/entregas/{delivery}/excepciones', [DeliveryRecordController::class, 'exception'])->whereNumber('delivery')->name('api.deliveries.exception');
                Route::delete('/entregas/{delivery}/excepciones/{exception}', [DeliveryRecordController::class, 'revokeException'])->whereNumber(['delivery', 'exception'])->name('api.deliveries.exception.revoke');
                Route::post('/entregas/{delivery}/manual', [DeliveryRecordController::class, 'manualRun'])->whereNumber('delivery')->name('api.deliveries.manual');
                // S29 · Pruebas (PRU-01, PRU-02).
                Route::get('/pruebas', [TestingController::class, 'index'])->name('api.tests');
                Route::get('/pruebas/ejecuciones/{run}', [TestingController::class, 'run'])->whereNumber('run')->name('api.tests.run');
                Route::post('/pruebas/casos', [TestingController::class, 'store'])->name('api.tests.cases.store');
                Route::patch('/pruebas/casos/{case}', [TestingController::class, 'update'])->whereNumber('case')->name('api.tests.cases.update');
                Route::delete('/pruebas/casos/{case}', [TestingController::class, 'destroy'])->whereNumber('case')->name('api.tests.cases.destroy');
                Route::post('/pruebas/casos/{case}/aprobar', [TestingController::class, 'approve'])->whereNumber('case')->name('api.tests.cases.approve');
                Route::post('/pruebas/resultados/{result}/clasificar', [TestingController::class, 'classify'])->whereNumber('result')->name('api.tests.classify');
                Route::get('/incidencias/{number}/criterios', [TestingController::class, 'criteria'])->whereNumber('number')->name('api.tests.criteria');
                Route::post('/criterios/{criterion}/manual', [TestingController::class, 'manualCriterion'])->whereNumber('criterion')->name('api.tests.criteria.manual');
                // S30 · Supervisor IA, propuestas de casos y mapa de suites (SUP-02, SUP-03, PRU-03, PRU-04).
                Route::post('/entregas/{delivery}/supervisor', [AiSupervisorController::class, 'review'])->whereNumber('delivery')->middleware('throttle:6,1')->name('api.supervisor.review');
                Route::get('/entregas/{delivery}/observaciones', [AiSupervisorController::class, 'observations'])->whereNumber('delivery')->name('api.supervisor.observations');
                Route::post('/observaciones/{observation}/decision', [AiSupervisorController::class, 'decide'])->whereNumber('observation')->name('api.supervisor.decide');
                Route::post('/observaciones/{observation}/{to}', [AiSupervisorController::class, 'convert'])->whereNumber('observation')->whereIn('to', ['incidencia', 'caso'])->name('api.supervisor.convert');
                // S37 · Verificación con IA: avance (B) y revisión completa (A)
                // S50 (COR-01, COR-02) · Correcciones con IA como pull request.
                Route::get('/correcciones', [AiFixController::class, 'index'])->name('api.ai_fixes');
                Route::post('/correcciones/estimar', [AiFixController::class, 'estimate'])->middleware('throttle:20,1')->name('api.ai_fixes.estimate');
                Route::post('/correcciones', [AiFixController::class, 'store'])->middleware('throttle:6,1')->name('api.ai_fixes.store');
                Route::post('/correcciones/{fix}/cerrar', [AiFixController::class, 'close'])->whereNumber('fix')->name('api.ai_fixes.close');
                Route::put('/correcciones/repositorio', [AiFixController::class, 'toggle'])->name('api.ai_fixes.toggle');
                // S49 (IAJ-02) · Programación de los perfiles de evaluación en el proyecto.
                Route::get('/perfiles-ia', [AiScheduleController::class, 'index'])->name('api.ai_schedules');
                Route::put('/perfiles-ia/{profile}', [AiScheduleController::class, 'update'])->whereNumber('profile')->name('api.ai_schedules.update');
                Route::post('/perfiles-ia/{profile}/correr', [AiScheduleController::class, 'run'])->whereNumber('profile')->middleware('throttle:6,1')->name('api.ai_schedules.run');
                Route::get('/verificacion-ia', [AiVerificationController::class, 'index'])->name('api.verification');
                Route::post('/verificacion-ia/estimar', [AiVerificationController::class, 'estimate'])->middleware('throttle:20,1')->name('api.verification.estimate');
                Route::post('/verificacion-ia', [AiVerificationController::class, 'store'])->middleware('throttle:6,1')->name('api.verification.store');
                Route::get('/verificacion-ia/{verification}', [AiVerificationController::class, 'show'])->whereNumber('verification')->name('api.verification.show');
                Route::post('/verificacion-ia/{verification}/pausar', [AiVerificationController::class, 'pause'])->whereNumber('verification')->name('api.verification.pause');
                Route::delete('/verificacion-ia/{verification}', [AiVerificationController::class, 'destroy'])->whereNumber('verification')->name('api.verification.destroy');
                Route::post('/verificacion-ia/{verification}/detener', [AiVerificationController::class, 'cancel'])->whereNumber('verification')->name('api.verification.cancel');
                Route::post('/verificacion-ia/{verification}/reanudar', [AiVerificationController::class, 'resume'])->whereNumber('verification')->middleware('throttle:10,1')->name('api.verification.resume');
                Route::post('/verificacion-ia/items/{item}/revision', [AiVerificationController::class, 'reviewItem'])->whereNumber('item')->name('api.verification.item');
                // S47 (KIT-04, KIT-05) · De acuerdo / No de acuerdo e informe del avance del kit
                Route::post('/verificacion-ia/items/{item}/acuerdo', [AiVerificationController::class, 'agreeItem'])->whereNumber('item')->middleware('throttle:60,1')->name('api.verification.agreement');
                Route::get('/verificacion-ia/{verification}/informe.{format}', [AiVerificationController::class, 'kitReport'])->whereNumber('verification')->whereIn('format', ['xlsx', 'pdf'])->middleware('throttle:20,1')->name('api.verification.kit_report');
                // PDF del resultado de un análisis con IA (código, pantallas, ciberseguridad o avance) para mandarlo al encargado
                Route::get('/verificacion-ia/{verification}/resultado.pdf', [AiVerificationController::class, 'runReport'])->whereNumber('verification')->middleware('throttle:20,1')->name('api.verification.run_report');
                Route::post('/verificacion-ia/observaciones/{finding}/decision', [AiVerificationController::class, 'decideFinding'])->whereNumber('finding')->name('api.verification.finding');
                Route::post('/verificacion-ia/observaciones/{finding}/{to}', [AiVerificationController::class, 'convertFinding'])->whereNumber('finding')->whereIn('to', ['incidencia', 'caso'])->name('api.verification.finding.convert');
                Route::post('/incidencias/{number}/proponer-casos', [AiSupervisorController::class, 'propose'])->whereNumber('number')->middleware('throttle:6,1')->name('api.tests.propose');
                Route::get('/pruebas/mapa', [AiSupervisorController::class, 'impactMap'])->name('api.tests.map');
                Route::post('/pruebas/mapa', [AiSupervisorController::class, 'storeRule'])->name('api.tests.map.store');
                Route::delete('/pruebas/mapa/{rule}', [AiSupervisorController::class, 'destroyRule'])->whereNumber('rule')->name('api.tests.map.destroy');
                Route::put('/pruebas/suite-base', [AiSupervisorController::class, 'baseSuite'])->name('api.tests.base');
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
                Route::post('/integraciones/webhooks/{webhook}/secreto', [IntegrationController::class, 'rotate'])->whereNumber('webhook')->middleware('throttle:10,1')->name('api.webhooks.rotate');

                // S4 · Seguridad
                Route::prefix('seguridad')->group(function () {
                    Route::get('/', [SecurityController::class, 'summary'])->name('api.security');
                    Route::get('/activos', [SecurityController::class, 'assets'])->name('api.security.assets');
                    // S34 · Apps con IA (IAS-01 a IAS-04).
                    Route::get('/ia', [AiAppSecController::class, 'index'])->name('api.aiappsec');
                    Route::put('/ia/{asset}/perfil', [AiAppSecController::class, 'saveProfile'])->whereNumber('asset')->name('api.aiappsec.profile');
                    Route::post('/ia/{asset}/ejecutar', [AiAppSecController::class, 'run'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.aiappsec.run');
                    Route::get('/ia/conjuntos/{dataset}', [AiAppSecController::class, 'dataset'])->whereNumber('dataset')->name('api.aiappsec.dataset');
                    Route::post('/ia/conjuntos', [AiAppSecController::class, 'storeDataset'])->name('api.aiappsec.datasets.store');
                    Route::get('/ia/ejecuciones/{run}', [AiAppSecController::class, 'showRun'])->whereNumber('run')->name('api.aiappsec.run.show');
                    Route::post('/activos', [SecurityController::class, 'storeAsset'])->name('api.security.assets.store');
                    Route::patch('/activos/{asset}', [SecurityController::class, 'updateAsset'])->whereNumber('asset')->name('api.security.assets.update');
                    Route::post('/activos/{asset}/carta', [SecurityController::class, 'uploadAuthorization'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.letter');
                    Route::get('/activos/{asset}/carta', [SecurityController::class, 'downloadAuthorization'])->whereNumber('asset')->name('api.security.assets.letter.download');
                    // D-SRV-2 · Script para revisar un servidor desde dentro (Trivy y Lynis)
                    Route::get('/activos/{asset}/script-servidor', [SecurityController::class, 'serverScript'])->whereNumber('asset')->name('api.security.assets.server_script');
                    Route::post('/activos/{asset}/archivo', [SecurityController::class, 'uploadZip'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.zip');
                    Route::put('/activos/{asset}/perfil', [SecurityController::class, 'updateProfile'])->whereNumber('asset')->name('api.security.assets.profile');
                    Route::get('/escaneos', [SecurityController::class, 'jobs'])->name('api.security.jobs');
                    Route::get('/escaneos/{job}', [SecurityController::class, 'job'])->whereNumber('job')->name('api.security.jobs.show');
                    // PDF del resultado de un escaneo terminado, para mandarlo al encargado
                    Route::get('/escaneos/{job}/informe.pdf', [SecurityController::class, 'report'])->whereNumber('job')->middleware('throttle:20,1')->name('api.security.jobs.report');
                    // S10 · Componentes y licencias
                    Route::get('/componentes', [SbomController::class, 'index'])->name('api.sbom');
                    // S40 · Tecnologías y versiones (fin de soporte de lenguajes y frameworks).
                    Route::get('/tecnologias', [TechnologyController::class, 'index'])->middleware('throttle:30,1')->name('api.security.technologies');
                    Route::post('/tecnologias/revisar', [TechnologyController::class, 'refresh'])->middleware('throttle:6,1')->name('api.security.technologies.refresh');
                    // S13 · Cobertura ampliada, credenciales y modelo de amenazas
                    Route::get('/cobertura', [SecurityController::class, 'coverage'])->name('api.security.coverage');
                    Route::put('/activos/{asset}/credenciales', [SecurityController::class, 'credentials'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.credentials');
                    // D-SSH · Probar la conexión SSH de un servidor y confirmar su huella
                    Route::post('/activos/{asset}/ssh/probar', [SecurityController::class, 'sshTest'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.ssh_test');
                    Route::post('/activos/{asset}/ssh/huella', [SecurityController::class, 'sshConfirm'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.assets.ssh_confirm');
                    // S35 · ZAP con sesión iniciada (SEC-21).
                    Route::get('/activos/{asset}/sesion', [ZapAuthController::class, 'show'])->whereNumber('asset')->name('api.security.zap_auth');
                    Route::put('/activos/{asset}/sesion', [ZapAuthController::class, 'save'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.zap_auth.save');
                    Route::post('/activos/{asset}/sesion/probar', [ZapAuthController::class, 'test'])->whereNumber('asset')->middleware('throttle:10,1')->name('api.security.zap_auth.test');
                    Route::post('/activos/{asset}/sesion/autorizar-activo', [ZapAuthController::class, 'authorizeActive'])->whereNumber('asset')->name('api.security.zap_auth.authorize');
                    Route::delete('/activos/{asset}/sesion', [ZapAuthController::class, 'destroy'])->whereNumber('asset')->name('api.security.zap_auth.destroy');
                    Route::get('/modelo-amenazas', [ThreatModelController::class, 'show'])->name('api.threats');
                    Route::put('/modelo-amenazas', [ThreatModelController::class, 'update'])->name('api.threats.update');
                    Route::post('/modelo-amenazas/amenazas', [ThreatModelController::class, 'storeThreat'])->middleware('throttle:60,1')->name('api.threats.store');
                    Route::put('/modelo-amenazas/amenazas/{threat}', [ThreatModelController::class, 'updateThreat'])->whereNumber('threat')->name('api.threats.item.update');
                    Route::delete('/modelo-amenazas/amenazas/{threat}', [ThreatModelController::class, 'destroyThreat'])->whereNumber('threat')->name('api.threats.item.destroy');
                    Route::post('/modelo-amenazas/aprobar', [ThreatModelController::class, 'approve'])->middleware('throttle:10,1')->name('api.threats.approve');
                    Route::get('/componentes/{asset}/exportar/{format}', [SbomController::class, 'export'])->whereNumber('asset')->whereIn('format', ['cyclonedx', 'spdx'])->name('api.sbom.export');
                    // S5 · Hallazgos
                    Route::get('/hallazgos', [FindingController::class, 'index'])->name('api.findings');
                    Route::post('/hallazgos/lote', [FindingController::class, 'bulk'])->middleware('throttle:20,1')->name('api.findings.bulk');
                    Route::get('/hallazgos/{finding}', [FindingController::class, 'show'])->whereNumber('finding')->name('api.findings.show');
                    Route::patch('/hallazgos/{finding}', [FindingController::class, 'update'])->whereNumber('finding')->name('api.findings.update');
                    Route::post('/hallazgos/{finding}/asistente', [AiController::class, 'suggest'])->whereNumber('finding')->middleware('throttle:20,1')->name('api.findings.ai');
                    Route::post('/hallazgos/{finding}/incidencia', [FindingController::class, 'createIssue'])->whereNumber('finding')->name('api.findings.issue');
                    Route::post('/hallazgos/{finding}/decision', [FindingController::class, 'decide'])->whereNumber('finding')->name('api.findings.decide');
                    Route::delete('/hallazgos/{finding}/decision', [FindingController::class, 'revokeDecision'])->whereNumber('finding')->name('api.findings.decide.revoke');
                    // S31 · Preparación para pentest (PEN-01, PEN-02, PEN-03).
                    Route::get('/matriz', [PentestController::class, 'matrix'])->name('api.pentest.matrix');
                    Route::put('/matriz', [PentestController::class, 'setup'])->name('api.pentest.setup');
                    Route::post('/matriz/actualizar', [PentestController::class, 'refresh'])->middleware('throttle:10,1')->name('api.pentest.refresh');
                    Route::patch('/matriz/{row}', [PentestController::class, 'evaluate'])->whereNumber('row')->name('api.pentest.evaluate');
                    Route::get('/activos/{asset}/politica', [PentestController::class, 'policy'])->whereNumber('asset')->name('api.pentest.policy');
                    Route::put('/activos/{asset}/politica', [PentestController::class, 'updatePolicy'])->whereNumber('asset')->name('api.pentest.policy.update');
                    Route::post('/escaneos/{job}/detener', [PentestController::class, 'stop'])->whereNumber('job')->name('api.pentest.stop');
                    Route::get('/informes', [PentestController::class, 'reports'])->name('api.pentest.reports');
                    Route::post('/preparacion', [PentestController::class, 'issueReadiness'])->middleware('throttle:6,1')->name('api.pentest.readiness');
                    Route::post('/calidad/{version}', [PentestController::class, 'issueQuality'])->whereNumber('version')->middleware('throttle:6,1')->name('api.quality.report');
                    Route::get('/informes/{report}/pdf', [PentestController::class, 'download'])->whereNumber('report')->name('api.pentest.download');
                    Route::post('/informes/{report}/publicar', [PentestController::class, 'publish'])->whereNumber('report')->name('api.pentest.publish');
                    Route::post('/activos/{asset}/dominio', [SecurityController::class, 'verifyDomain'])->whereNumber('asset')->middleware('throttle:dominio')->name('api.security.assets.domain');
                    Route::post('/escaneos', [SecurityController::class, 'scanNow'])->middleware('throttle:20,1')->name('api.security.jobs.store');
                    Route::post('/escaneos/subir', [SecurityController::class, 'upload'])->middleware('throttle:20,1')->name('api.security.jobs.upload');
                    Route::delete('/escaneos/{job}', [SecurityController::class, 'destroyJob'])->whereNumber('job')->name('api.security.jobs.destroy');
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
                Route::post('/incidencias/lote', [IssueController::class, 'bulk'])->middleware('throttle:30,1')->name('api.issues.bulk');
                Route::delete('/incidencias/{number}', [IssueController::class, 'destroy'])->whereNumber('number')->name('api.issues.destroy');
                Route::post('/incidencias/{number}/clonar', [IssueController::class, 'clone'])->whereNumber('number')->name('api.issues.clone');
                Route::post('/incidencias/{number}/comentarios', [IssueController::class, 'comment'])->whereNumber('number')->middleware('throttle:30,1')->name('api.issues.comment');
                Route::patch('/incidencias/{number}/comentarios/{comment}', [IssueController::class, 'updateComment'])->whereNumber(['number', 'comment'])->name('api.issues.comment.update');
                Route::delete('/incidencias/{number}/comentarios/{comment}', [IssueController::class, 'destroyComment'])->whereNumber(['number', 'comment'])->name('api.issues.comment.destroy');
            });
        });

        // S14 · Plan, pagos y cuenta (sigue abierto en solo lectura: es por donde se paga). S46 (OPI-01): 404 en modo interna.
        Route::prefix('plan')->middleware(['commercial', 'org:settings_manage'])->group(function () {
            Route::get('/', [BillingController::class, 'show'])->name('api.billing.show');
            Route::put('/datos', [BillingController::class, 'updateDetails'])->middleware('throttle:20,1')->name('api.billing.details');
            Route::post('/pagar', [BillingController::class, 'pay'])->middleware('throttle:10,1')->name('api.billing.pay');
            Route::post('/revisar', [BillingController::class, 'sync'])->middleware('throttle:10,1')->name('api.billing.sync');
            Route::post('/pagos/{payment}/cancelar', [BillingController::class, 'cancelPending'])->whereNumber('payment')->name('api.billing.cancel');
            Route::get('/comprobantes/{invoice}/{kind}', [BillingController::class, 'invoiceFile'])->whereNumber('invoice')->whereIn('kind', ['pdf', 'xml', 'cdr'])->middleware('throttle:30,1')->name('api.billing.invoice');
            Route::post('/exportar', [BillingController::class, 'export'])->middleware('throttle:3,10')->name('api.billing.export');
            Route::post('/cerrar', [BillingController::class, 'close'])->middleware('throttle:5,1')->name('api.billing.close');
            Route::post('/reactivar', [BillingController::class, 'reopen'])->middleware('throttle:5,1')->name('api.billing.reopen');
        });

        // Plataforma (superadministrador)
        Route::prefix('plataforma')->middleware('platform')->group(function () {
            // S9 · Actividad, incidentes, IP bloqueadas y bitácora global (lectura con usuario de solo lectura)
            Route::get('/actividad', [PlatformWatchController::class, 'activity'])->name('api.platform.activity');
            Route::get('/incidentes', [PlatformWatchController::class, 'incidents'])->name('api.platform.incidents');
            Route::post('/ip-bloqueadas', [PlatformWatchController::class, 'block'])->middleware('throttle:20,1')->name('api.platform.ip_block');
            Route::delete('/ip-bloqueadas/{block}', [PlatformWatchController::class, 'unblock'])->whereNumber('block')->name('api.platform.ip_unblock');
            Route::get('/bitacora', [PlatformWatchController::class, 'audit'])->middleware('throttle:60,1')->name('api.platform.audit');
            Route::post('/bitacora/verificar', [PlatformWatchController::class, 'verifyChains'])->middleware('throttle:3,1')->name('api.platform.audit.verify');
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
            // S46 (OPI-01) · General: modo de la instalación (uso interno o SaaS)
            Route::get('/general', [PlatformModeController::class, 'show'])->name('api.platform.general');
            // S51 (OPI-02) · Operación: colas y tareas de IA a la vez.
            Route::get('/operacion', [PlatformOperationController::class, 'show'])->name('api.platform.operation');
            Route::put('/operacion', [PlatformOperationController::class, 'update'])->middleware('throttle:10,1')->name('api.platform.operation.update');
            Route::put('/general', [PlatformModeController::class, 'update'])->middleware('throttle:10,1')->name('api.platform.general.update');
            // S14 · Negocio y planes
            Route::get('/negocio', [PlatformBillingController::class, 'show'])->middleware('commercial')->name('api.platform.business');
            Route::put('/planes/{plan}', [PlatformBillingController::class, 'updatePlan'])->where('plan', '[a-z]+')->middleware('commercial')->name('api.platform.plans.update');
            Route::put('/registro', [PlatformBillingController::class, 'updateSignup'])->middleware('commercial')->name('api.platform.signup');
            Route::post('/textos-legales', [PlatformBillingController::class, 'storeLegal'])->middleware('throttle:20,1')->middleware('commercial')->name('api.platform.legal');
            Route::post('/pagos/{payment}/confirmar', [PlatformBillingController::class, 'confirmTransfer'])->whereNumber('payment')->middleware('throttle:30,1')->middleware('commercial')->name('api.platform.payments.confirm');
            Route::post('/pagos/{payment}/rechazar', [PlatformBillingController::class, 'rejectTransfer'])->whereNumber('payment')->middleware('commercial')->name('api.platform.payments.reject');
            Route::post('/pagos/{payment}/devolver', [PlatformBillingController::class, 'refund'])->whereNumber('payment')->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.refund');
            Route::post('/comprobantes/{invoice}/reintentar', [PlatformBillingController::class, 'retryInvoice'])->whereNumber('invoice')->middleware('throttle:20,1')->middleware('commercial')->name('api.platform.invoices.retry');
            Route::post('/organizaciones/{organization}/prueba', [PlatformBillingController::class, 'extendTrial'])->middleware('throttle:20,1')->middleware('commercial')->name('api.platform.orgs.trial');
            // Cobros y facturación: cuenta de Mercado Pago y facturación electrónica (apagada de fábrica)
            Route::get('/cobros', [PlatformPaymentsController::class, 'show'])->middleware('commercial')->name('api.platform.payments');
            // C-1: correo general de la plataforma (el .env queda de respaldo).
            Route::get('/correo', [PlatformMailController::class, 'show'])->name('api.platform.mail');
            Route::put('/correo', [PlatformMailController::class, 'update'])->middleware('throttle:10,1')->name('api.platform.mail.update');
            Route::post('/correo/probar', [PlatformMailController::class, 'test'])->middleware('throttle:10,1')->name('api.platform.mail.test');
            Route::delete('/correo', [PlatformMailController::class, 'destroy'])->middleware('throttle:10,1')->name('api.platform.mail.destroy');
            Route::put('/cobros/mercadopago', [PlatformPaymentsController::class, 'updateMercadoPago'])->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.mp');
            Route::post('/cobros/mercadopago/probar', [PlatformPaymentsController::class, 'testMercadoPago'])->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.mp.test');
            Route::delete('/cobros/mercadopago', [PlatformPaymentsController::class, 'destroyMercadoPago'])->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.mp.destroy');
            Route::put('/cobros/mifact', [PlatformPaymentsController::class, 'updateMifact'])->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.mifact');
            Route::post('/cobros/mifact/probar', [PlatformPaymentsController::class, 'testMifact'])->middleware('throttle:10,1')->middleware('commercial')->name('api.platform.payments.mifact.test');
        });
    });
});
