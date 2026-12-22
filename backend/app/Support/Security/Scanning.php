<?php

namespace App\Support\Security;

use App\Models\AiVerification;
use App\Models\DastPolicy;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Repository;
use App\Models\ScanArtifact;
use App\Models\ScanJob;
use App\Models\ScanProfile;
use App\Models\ScanRunner;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\ZapAuthProfile;
use App\Support\Ai\ReviewScope;
use App\Support\Ai\RunControl;
use App\Support\Ai\Verification;
use App\Support\AiAppSec\AiAppTests;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\PlanLimits;
use App\Support\Delivery\DeliverySettings;
use App\Support\Kits\KitProgress;
use App\Support\Network\PublicAddress;
use App\Support\Pentest\DastPolicies;
use App\Support\Projects\Activities;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Cola de escaneos del runner: qué motores aplican a cada tipo de activo, poner un escaneo en cola
 * (con sus reglas: ZAP solo con carta vigente, un ZIP necesita su archivo, uno a la vez por activo),
 * entregar trabajos a los runners y cortar los que pasaron su tiempo máximo.
 */
class Scanning
{
    /** D-SRV-5 · Pedidos por segundo de la revisión suave y de la completa de un servidor. */
    public const SERVER_RATE_SOFT = 50;

    public const SERVER_RATE_FULL = 150;

    /** Plantillas de Nuclei que no se usan en la revisión suave (no tumban ni cambian nada). */
    public const SERVER_SOFT_EXCLUDE = ['dos', 'intrusive', 'fuzz', 'brute-force', 'bruteforce'];

    /** Días que se guardan los archivos originales de resultados (S4-8). Los hallazgos se conservan. */
    public const ARTIFACT_DAYS = 180;

    public function __construct(private readonly OrgContext $context) {}

    /** @return list<string> */
    public static function enginesFor(string $kind): array
    {
        return match ($kind) {
            'url' => ['zap'],
            'api' => ['zap_api'],
            'movil' => ['mobsf'],
            'nube' => ['prowler'],
            // D-SRV-2: desde fuera, puertos abiertos (naabu) y servicios con vulnerabilidades conocidas (Nuclei);
            // D-SSH: desde dentro por SSH (Lynis y los paquetes del sistema con Trivy).
            'servidor' => ['naabu', 'nuclei', 'ssh'],
            'image' => ['trivy', 'syft'],
            default => ['opengrep', 'gitleaks', 'trivy', 'syft'],
        };
    }

    /** @return list<string> */
    public static function defaultEngines(string $kind): array
    {
        // Por SSH se revisa solo cuando hay acceso guardado: de fábrica, desde fuera.
        return $kind === 'servidor' ? ['naabu', 'nuclei'] : self::enginesFor($kind);
    }

    /** @param  list<string>|null  $only  motores de este trabajo en vez de los del perfil (D-SSH-3: «ssh_prueba») */
    public function queue(SecAsset $asset, string $source, ?User $by, ?array $only = null): ScanJob
    {
        $profile = ScanProfile::where('asset_id', $asset->id)->first();
        $engines = $only !== null
            ? array_values(array_intersect($only, [...self::enginesFor($asset->kind), ...($asset->kind === 'servidor' ? ['ssh_prueba'] : [])]))
            : array_values(array_intersect($profile?->engines ?? self::defaultEngines($asset->kind), self::enginesFor($asset->kind)));

        $problem = match (true) {
            ! $asset->active => 'Ese activo está retirado.',
            $engines === [] => 'El perfil del activo no tiene motores.',
            $asset->kind === 'servidor' && ! $asset->letterOk() => $asset->auth_path ? 'La carta de autorización venció: el servidor no se revisa desde fuera hasta que subas una vigente.' : 'Falta la carta de autorización del dueño del servidor: sin ella no se revisa desde fuera.',
            in_array($asset->kind, SecAsset::NEEDS_LETTER, true) && ! $asset->letterOk() => $asset->auth_path ? 'La carta de autorización venció: ZAP está deshabilitado hasta que subas una vigente.' : 'Falta la carta de autorización del dueño del sitio: sin ella no se usa ZAP.',
            in_array($asset->kind, SecAsset::NEEDS_LETTER, true) && ($internal = PublicAddress::scanTargetProblem($asset->targetUrl())) !== null => $internal,
            ($domain = DomainVerifier::problem($asset)) !== null => $domain,
            // En un servidor, la intensidad solo cuenta cuando se revisa desde fuera (naabu o Nuclei).
            ($active = DastPolicies::problem($asset, $asset->kind === 'url' || ($asset->kind === 'servidor' && array_intersect(['naabu', 'nuclei'], $engines) !== []) ? ($profile?->zap_mode ?? 'pasivo') : null)) !== null => $active,
            // S35-2: con sesión iniciada en producción, solo pasivo, salvo autorización vigente del líder.
            $asset->kind === 'url' && ($profile?->zap_mode ?? 'pasivo') === 'activo' && ($auth = ZapAuthProfile::where('asset_id', $asset->id)->where('enabled', true)->where('test_status', 'ok')->first()) && ! $auth->activeAllowed() => 'Con sesión iniciada en producción solo se escanea en pasivo. El escaneo activo lo autoriza el líder con un motivo (Activos › Sesión de ZAP).',
            $asset->kind === 'zip' && ! $asset->file_path => 'Primero sube el archivo ZIP del activo.',
            $asset->kind === 'api' && ! $asset->file_path => 'Primero sube la definición OpenAPI de la API.',
            $asset->kind === 'movil' && ! $asset->file_path => 'Primero sube el archivo de la app (APK o IPA).',
            $asset->kind === 'nube' && ! $asset->secret_encrypted => 'Primero guarda las credenciales de solo lectura de la nube.',
            in_array('ssh', $engines, true) && ($ssh = ServerSsh::problem($asset)) !== null => $ssh,
            in_array('ssh_prueba', $engines, true) && ! ServerSsh::hasAccess($asset) => 'Primero guarda el acceso SSH del servidor.',
            ScanJob::where('asset_id', $asset->id)->whereIn('status', ['en_cola', 'corriendo'])->exists() => 'Ya hay un escaneo de este activo en cola o corriendo.',
            // S14-3: minutos de escaneo del mes y cuenta en solo lectura.
            default => app(PlanLimits::class)->limitMessage('scan_minutes', 0, $this->context->runAsSystem(fn () => Organization::find($asset->org_id))),
        };
        if ($problem) {
            // S31 (PEN-02): una prueba activa rechazada por la política queda en la bitácora.
            if (isset($active) && $active === $problem) {
                app(AuditLogger::class)->record('security.dast_rejected', "Rechazó un escaneo activo de {$asset->name}: {$problem}", $asset);
            }
            throw ValidationException::withMessages(['asset_id' => $problem]);
        }

        $job = new ScanJob([
            'project_id' => $asset->project_id,
            'asset_id' => $asset->id,
            'source' => $source,
            'status' => 'en_cola',
            'engines' => $engines,
            // En un servidor, «pasivo» es la revisión suave y «activo» la completa (D-SRV-5).
            'zap_mode' => in_array($asset->kind, ['url', 'servidor'], true) ? ($profile?->zap_mode ?? 'pasivo') : null,
            'timeout_min' => $profile?->timeout_min ?? 30,
            'requested_by' => $by?->id,
            'branch' => $asset->kind === 'repo' ? ($asset->branch ?: null) : null,
            'queued_at' => now(),
        ]);
        $job->org_id = $asset->org_id;
        $job->appendLog('En cola ('.($by ? "pedido por {$by->name}" : "programado: {$source}").') · motores: '.implode(', ', $engines));
        $job->save();
        $profile?->forceFill(['last_run_at' => now()])->save();
        Activities::log($asset->project, null, 'security.queue', "Puso en cola el escaneo de {$asset->name}");

        return $job;
    }

    /**
     * Entrega al runner el trabajo en cola más antiguo que puede hacer (por clase y organización).
     *
     * @return array<string, mixed>|null datos del trabajo para el runner, o null si no hay
     */
    public function claim(ScanRunner $runner): ?array
    {
        return $this->context->runAsSystem(function () use ($runner): ?array {
            return DB::transaction(function () use ($runner): ?array {
                $job = ScanJob::with('asset')->where('status', 'en_cola')
                    ->when($runner->org_id, fn ($q) => $q->where('org_id', $runner->org_id))
                    // DAST: sitios y API (ZAP); nube: Prowler; servidores: naabu y Nuclei; código: lo demás (incluida la app móvil con MobSF).
                    ->whereHas('asset', fn ($q) => match ($runner->kind) {
                        'dast', 'ia' => $q->whereIn('kind', SecAsset::WEB),
                        'nube' => $q->where('kind', 'nube'),
                        'serv' => $q->where('kind', 'servidor'),
                        default => $q->whereNotIn('kind', [...SecAsset::NEEDS_LETTER, 'nube']),
                    })
                    // S34: las pruebas de IA solo las toma el runner «ia» (y el DAST nunca las toma).
                    ->when($runner->kind === 'ia', fn ($q) => $q->whereJsonContains('engines', 'llm_probe'))
                    ->when($runner->kind === 'dast', fn ($q) => $q->whereJsonDoesntContain('engines', 'llm_probe'))
                    // S37 (A): la revisión completa con IA solo la toma un runner de código 1.6.0 o más nuevo (D-GRA: elige los archivos y manda su huella).
                    ->when($runner->kind !== 'codigo' || ! version_compare((string) $runner->version, Verification::RUNNER_VERSION, '>='), fn ($q) => $q->whereJsonDoesntContain('engines', 'revision_ia'))
                    // S47 (KIT-04): la evidencia del avance del kit solo la busca un runner de código 1.2.0 o más nuevo.
                    ->when($runner->kind !== 'codigo' || ! version_compare((string) $runner->version, KitProgress::RUNNER_VERSION, '>='), fn ($q) => $q->whereJsonDoesntContain('engines', 'kit_ia'))
                    // D-SSH: la revisión y la prueba por SSH solo las hace un runner de servidores 1.5.0 o más nuevo.
                    ->when(! version_compare((string) $runner->version, ServerSsh::RUNNER_VERSION, '>='), fn ($q) => $q->whereJsonDoesntContain('engines', 'ssh')->whereJsonDoesntContain('engines', 'ssh_prueba'))
                    ->orderBy('queued_at')->lock('for update skip locked')->first(); // dos runners no toman el mismo
                if (! $job) {
                    return null;
                }
                // La carta pudo vencer mientras el trabajo esperaba.
                if (in_array($job->asset->kind, SecAsset::NEEDS_LETTER, true) && ! $job->asset->letterOk()) {
                    $job->appendLog('No se ejecutó: la carta de autorización ya no está vigente.');
                    $job->forceFill(['status' => 'fallo', 'error' => 'La carta de autorización venció.', 'finished_at' => now()])->save();

                    return null;
                }
                // S31 (PEN-02): la ventana de la política pudo cerrarse mientras esperaba.
                if (($window = $this->context->runForOrg($job->org_id, fn () => DastPolicies::problem($job->asset, $job->zap_mode))) !== null) {
                    $job->appendLog('No se ejecutó: '.$window);
                    $job->forceFill(['status' => 'fallo', 'error' => 'Fuera de la ventana o sin política de pruebas activas.', 'finished_at' => now()])->save();

                    return null;
                }
                // S26 (SEC-16): el dominio pudo dejar de estar verificado mientras esperaba.
                if (($domain = DomainVerifier::problem($job->asset)) !== null) {
                    $job->appendLog('No se ejecutó: '.$domain);
                    $job->forceFill(['status' => 'fallo', 'error' => 'El dominio no está verificado.', 'finished_at' => now()])->save();

                    return null;
                }
                // S25 (SEC-16): el nombre pudo pasar a apuntar a una red interna mientras esperaba.
                if (in_array($job->asset->kind, SecAsset::NEEDS_LETTER, true) && ($internal = PublicAddress::scanTargetProblem($job->asset->targetUrl())) !== null) {
                    $job->appendLog('No se ejecutó: '.$internal);
                    $job->forceFill(['status' => 'fallo', 'error' => 'La dirección es interna: no se escanea.', 'finished_at' => now()])->save();

                    return null;
                }

                $job->appendLog("Trabajo {$job->id} tomado por {$runner->name}");
                $job->forceFill(['status' => 'corriendo', 'runner_id' => $runner->id, 'started_at' => now(), 'attempts' => $job->attempts + 1])->save();

                return $this->payload($job);
            });
        });
    }

    /** Corta los trabajos que pasaron su tiempo máximo (más 5 minutos de margen). */
    public function expire(): int
    {
        return $this->context->runAsSystem(function (): int {
            $count = 0;
            foreach (ScanJob::where('status', 'corriendo')->get() as $job) {
                if ($job->started_at && $job->started_at->copy()->addMinutes($job->timeout_min + 5)->isPast()) {
                    $job->appendLog('Tiempo máximo excedido');
                    $job->forceFill(['status' => 'fallo', 'error' => 'Tiempo máximo excedido.', 'finished_at' => now()])->save();
                    // S37: una revisión completa con IA vinculada no queda abierta para siempre.
                    if (in_array('revision_ia', $job->engines ?? [], true)) {
                        $this->context->runForOrg($job->org_id, fn () => app(Verification::class)->failForJob($job, 'El runner pasó su tiempo máximo.'));
                    }
                    $count++;
                }
            }

            return $count;
        });
    }

    /**
     * S25 (SEC-20): vacía el fragmento de código de los hallazgos cerrados (cerrado, falso positivo o
     * riesgo aceptado) que llevan más días sin cambios que los que fijó su organización (365 de fábrica).
     */
    public function purgeSnippets(): int
    {
        return $this->context->runAsSystem(function (): int {
            $count = 0;
            $orgIds = Finding::whereNotIn('status', Finding::OPEN)->whereNotNull('snippet')->distinct()->pluck('org_id');
            foreach ($orgIds as $orgId) {
                $days = (int) (DeliverySettings::forOrg($orgId)['snippet_days'] ?? 365);
                $count += Finding::where('org_id', $orgId)->whereNotIn('status', Finding::OPEN)->whereNotNull('snippet')
                    ->where('updated_at', '<', now()->subDays($days))
                    ->update(['snippet' => null, 'snippet_purged_at' => now()]);
            }

            return $count;
        });
    }

    /** Borra los archivos originales de resultados de más de 180 días (los hallazgos no se tocan). */
    public function purgeArtifacts(): int
    {
        return $this->context->runAsSystem(function (): int {
            $count = 0;
            ScanArtifact::where('created_at', '<', now()->subDays(self::ARTIFACT_DAYS))->chunkById(200, function ($artifacts) use (&$count): void {
                foreach ($artifacts as $artifact) {
                    Storage::disk('local')->delete($artifact->path);
                    $artifact->delete();
                    $count++;
                }
            });

            return $count;
        });
    }

    /** Lo que el runner necesita para un trabajo. El token de GitHub va solo aquí y solo mientras dura el trabajo. */
    private function payload(ScanJob $job): array
    {
        $asset = $job->asset;
        $zapAuth = null;
        if ($asset->kind === 'url' && ($auth = $this->context->runForOrg($job->org_id, fn () => ZapAuthProfile::where('asset_id', $asset->id)->where('enabled', true)->where('test_status', 'ok')->first()))) {
            // S35 (SEC-21): la sesión de ZAP va solo en este trabajo; el runner no la escribe en su registro.
            $zapAuth = ['method' => $auth->method, 'login_url' => $auth->login_url, 'login_body' => $auth->login_body, 'logged_in_regex' => $auth->logged_in_regex, 'logged_out_regex' => $auth->logged_out_regex, 'check_path' => $auth->check_path, 'exclude' => $auth->exclude_paths ?? [], 'users' => $auth->users()];
            $job->forceFill(['with_session' => true])->save();
            $job->appendLog('Con sesión iniciada: '.count($auth->users()).' usuario(s) de prueba ('.implode(', ', array_column($auth->users(), 'role')).').');
        }
        if (in_array('llm_probe', $job->engines ?? [], true)) {
            $source = $this->context->runForOrg($job->org_id, fn () => app(AiAppTests::class)->payload($job));
            if (($policy = DastPolicy::where('asset_id', $asset->id)->first())) {
                $source['policy'] = ['max_rps' => $policy->max_rps, 'max_minutes' => $policy->max_minutes];
            }

            return ['id' => $job->id, 'engines' => $job->engines, 'timeout_min' => $job->timeout_min, 'source' => $source];
        }
        $source = match ($asset->kind) {
            'repo' => ['type' => 'git', 'url' => $asset->ref.'.git', 'branch' => $job->branch, 'token' => $this->repoToken($asset)],
            'zip' => ['type' => 'zip', 'download' => "/api/runner/trabajos/{$job->id}/archivo", 'sha256' => $asset->file_sha256],
            'image' => ['type' => 'image', 'image' => $asset->ref],
            'url' => ['type' => 'url', 'url' => $asset->ref, 'zap_mode' => $job->zap_mode, 'zap_auth' => $zapAuth],
            // S13: la definición OpenAPI y la app se bajan con el token del runner; las credenciales van solo en este trabajo.
            'api' => ['type' => 'api', 'url' => $asset->ref, 'spec' => "/api/runner/trabajos/{$job->id}/archivo", 'auth_header' => $asset->secret_encrypted ? Crypt::decryptString($asset->secret_encrypted) : null],
            'movil' => ['type' => 'movil', 'download' => "/api/runner/trabajos/{$job->id}/archivo", 'name' => $asset->meta['file_name'] ?? 'app.apk', 'sha256' => $asset->file_sha256],
            'nube' => ['type' => 'nube', 'provider' => $asset->meta['provider'] ?? 'aws', 'credentials' => $asset->secret_encrypted ? json_decode(Crypt::decryptString($asset->secret_encrypted), true) : null],
            // D-SRV-5: suave = 1000 puertos comunes, sin pruebas intrusivas y con poco ritmo; completo = todos los puertos.
            'servidor' => ['type' => 'servidor', 'host' => $asset->ref] + ($job->zap_mode === 'activo'
                ? ['intensity' => 'completo', 'ports' => 'all', 'rate' => self::SERVER_RATE_FULL, 'exclude_tags' => ['dos']]
                : ['intensity' => 'suave', 'ports' => 'top1000', 'rate' => self::SERVER_RATE_SOFT, 'exclude_tags' => self::SERVER_SOFT_EXCLUDE]),
        };
        // D-SSH: el acceso va solo en este trabajo, con la llave de host confirmada (en la prueba, la confirmada si la hay).
        $sshEngines = array_intersect(['ssh', 'ssh_prueba'], $job->engines ?? []);
        if ($asset->kind === 'servidor' && $sshEngines !== []) {
            $secret = $this->context->runForOrg($job->org_id, fn () => ServerSsh::secret($asset));
            $source['ssh'] = $secret === null ? null : $secret + ['host_key' => $asset->meta['ssh_host']['key'] ?? null];
            $job->appendLog('Con acceso SSH como '.($secret['user'] ?? '?').' (puerto '.($secret['port'] ?? 22).'); la clave no se muestra.');
            $job->save();
        }
        // El ritmo de la política de pruebas activas manda si es menor.
        if ($asset->kind === 'servidor' && ($policy = DastPolicy::where('asset_id', $asset->id)->first()) && $policy->max_rps) {
            $source['rate'] = min($source['rate'], (int) $policy->max_rps);
        }

        // S31 (PEN-02): rutas, ritmo y tiempo máximo de las pruebas activas.
        if (DastPolicies::isActive($asset, $job->zap_mode) && ($policy = DastPolicy::where('asset_id', $asset->id)->first())) {
            $source['policy'] = ['include' => $policy->include_paths ?? [], 'exclude' => $policy->exclude_paths ?? [], 'max_rps' => $policy->max_rps, 'max_minutes' => $policy->max_minutes];
        }

        // S37 (A): carpetas elegidas y límites de la revisión completa con IA.
        if (in_array('revision_ia', $job->engines ?? [], true)) {
            $run = $this->context->runForOrg($job->org_id, fn () => AiVerification::where('scan_job_id', $job->id)->first());
            $source['review'] = ['folders' => $run?->scope['folders'] ?? [], 'max_parts' => $run ? RunControl::maxParts($run) : 1, 'max_file_bytes' => Verification::MAX_FILE_BYTES]
                + $this->context->runForOrg($job->org_id, fn () => ReviewScope::from((array) $run?->scope)->runnerRules($asset));
            if ($run && isset($run->scope['resume'])) {
                // D-TAR: al reanudar, el runner se salta lo que esta corrida ya revisó.
                $source['review']['known'] = (object) ($this->context->runForOrg($job->org_id, fn () => RunControl::reviewedFiles($run)) + (array) ($source['review']['known'] ?? []));
            }
        }

        // S47 (KIT-04): qué historias buscar (su código y las palabras de sus criterios) y los límites por historia.
        if (in_array('kit_ia', $job->engines ?? [], true)) {
            $run = $this->context->runForOrg($job->org_id, fn () => AiVerification::where('scan_job_id', $job->id)->first());
            $source['kit'] = ['stories' => array_values((array) ($run?->scope['stories'] ?? [])), 'max_files' => KitProgress::MAX_FILES, 'max_chars' => KitProgress::MAX_CHARS,
                'max_file_bytes' => Verification::MAX_FILE_BYTES, 'per_post' => KitProgress::STORIES_PER_POST];
        }

        return ['id' => $job->id, 'engines' => $job->engines, 'timeout_min' => $job->timeout_min, 'source' => $source];
    }

    /** Token del repositorio de GitHub del proyecto (S3), si el activo es ese mismo repositorio. */
    private function repoToken(SecAsset $asset): ?string
    {
        $repo = Repository::where('project_id', $asset->project_id)->first();
        if (! $repo || ! $repo->hasToken()) {
            return null;
        }

        return strtolower(rtrim($asset->ref, '/')) === strtolower('https://github.com/'.$repo->fullName()) ? (string) $repo->token_encrypted : null;
    }
}
