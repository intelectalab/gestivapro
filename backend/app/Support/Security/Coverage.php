<?php

namespace App\Support\Security;

use App\Models\AiProfile;
use App\Models\AiTestRun;
use App\Models\Audit;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Support\Audits\Suggestions;
use Illuminate\Support\Collection;

/**
 * Cobertura ampliada del proyecto (S13): API (OWASP API Top 10 con ZAP y la definición OpenAPI), app
 * móvil (MASVS con MobSF), apps con IA (OWASP Top 10 para LLM, evaluado en una auditoría), nube
 * (Prowler) y datos personales (reglas propias, siempre enmascarados). Cada punto dice «N hallazgos»,
 * «Sin hallazgos» (se probó y no se encontró) o «Sin probar».
 */
class Coverage
{
    public const API = ['API1' => 'Acceso a objetos de otro usuario', 'API2' => 'Autenticación rota', 'API3' => 'Propiedades del objeto expuestas', 'API4' => 'Consumo sin límite', 'API5' => 'Funciones sin control de acceso', 'API6' => 'Flujos de negocio sensibles', 'API7' => 'Peticiones a otros servidores (SSRF)', 'API8' => 'Configuración insegura', 'API9' => 'Inventario de rutas', 'API10' => 'Consumo inseguro de otras API'];

    public const MASVS = ['MASVS-STORAGE' => 'Datos guardados sin cifrar en el teléfono', 'MASVS-CRYPTO' => 'Criptografía débil', 'MASVS-AUTH' => 'Autenticación', 'MASVS-NETWORK' => 'Conexiones sin HTTPS o sin validar el certificado', 'MASVS-PLATFORM' => 'Interacción con el sistema (permisos, WebView, componentes expuestos)', 'MASVS-CODE' => 'Calidad del código y claves dentro de la app', 'MASVS-RESILIENCE' => 'Protección contra ingeniería inversa', 'MASVS-PRIVACY' => 'Privacidad'];

    /** @return array<string, mixed> */
    public function summary(Project $project): array
    {
        $assets = SecAsset::where('project_id', $project->id)->where('active', true)->get();
        $findings = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->get(['id', 'asset_id', 'title', 'category', 'engine', 'rule_id', 'cwe', 'priority', 'file', 'line', 'location', 'snippet']);
        $ran = ScanJob::whereIn('asset_id', $assets->pluck('id')->all() ?: [0])->where('status', 'terminado')->where('scope', 'principal')->get(['asset_id'])->pluck('asset_id')->unique();

        return [
            'api' => $this->api($assets->where('kind', 'api'), $findings, $ran),
            'movil' => $this->mobile($assets->where('kind', 'movil'), $findings, $ran),
            'llm' => $this->llm($project),
            'nube' => $this->cloud($assets->where('kind', 'nube'), $findings, $ran),
            'datos' => $findings->where('category', 'datos')->sortBy(fn ($f) => ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3][$f->priority] ?? 9)->take(50)
                ->map(fn (Finding $f) => ['id' => $f->id, 'title' => $f->title, 'where' => $f->file ? $f->file.($f->line ? ':'.$f->line : '') : $f->location, 'masked' => $f->snippet, 'priority' => $f->priority])->values(),
        ];
    }

    private function api(Collection $assets, Collection $findings, Collection $ran): array
    {
        $own = $findings->whereIn('asset_id', $assets->pluck('id')->all());
        $tested = $assets->pluck('id')->intersect($ran)->isNotEmpty();
        $map = Suggestions::API10;

        return [
            'assets' => $assets->map(fn (SecAsset $a) => ['id' => $a->id, 'name' => $a->name, 'has_spec' => $a->file_path !== null, 'spec_name' => $a->meta['file_name'] ?? null, 'has_auth' => $a->secret_encrypted !== null, 'authorization_valid' => $a->authorizationValid()])->values(),
            'categories' => collect(self::API)->map(function ($label, $code) use ($own, $tested, $map) {
                $n = isset($map[$code]) ? $own->filter(fn ($f) => $f->cwe && in_array((int) preg_replace('/\D/', '', $f->cwe), $map[$code], true))->count() : 0;

                return ['code' => $code, 'label' => $label, 'findings' => $n, 'state' => $n > 0 ? 'hallazgos' : ($tested && isset($map[$code]) ? 'sin_hallazgos' : 'sin_probar')];
            })->values(),
        ];
    }

    private function mobile(Collection $assets, Collection $findings, Collection $ran): array
    {
        $own = $findings->whereIn('asset_id', $assets->pluck('id')->all())->where('category', 'movil');
        $tested = $assets->pluck('id')->intersect($ran)->isNotEmpty();
        $by = $own->groupBy(fn (Finding $f) => self::masvsFor($f->title.' '.$f->rule_id.' '.$f->location));

        return [
            'assets' => $assets->map(fn (SecAsset $a) => ['id' => $a->id, 'name' => $a->name, 'has_file' => $a->file_path !== null, 'file_name' => $a->meta['file_name'] ?? null])->values(),
            'categories' => collect(self::MASVS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label, 'findings' => ($by[$code] ?? collect())->count(), 'state' => ($by[$code] ?? collect())->isNotEmpty() ? 'hallazgos' : ($tested ? 'sin_hallazgos' : 'sin_probar')])->values(),
        ];
    }

    /** Categoría MASVS a partir del título o la sección de MobSF. */
    public static function masvsFor(string $text): string
    {
        $t = mb_strtolower($text);

        return match (true) {
            (bool) preg_match('/cleartext|http:|ssl|tls|certific|network|pinning|sin https/', $t) => 'MASVS-NETWORK',
            (bool) preg_match('/hardcoded|secret|api key|clave|password|contraseña/', $t) => 'MASVS-CODE',
            (bool) preg_match('/storage|shared ?pref|sqlite|external|backup|sin cifrar|log/', $t) => 'MASVS-STORAGE',
            (bool) preg_match('/cipher|crypto|md5|sha-?1|ecb|random|cifrado/', $t) => 'MASVS-CRYPTO',
            (bool) preg_match('/biometric|authenticat|autentica/', $t) => 'MASVS-AUTH',
            (bool) preg_match('/root|debugg|obfusc|tamper|emulator|depura/', $t) => 'MASVS-RESILIENCE',
            (bool) preg_match('/privacy|tracker|privacidad/', $t) => 'MASVS-PRIVACY',
            (bool) preg_match('/intent|webview|exported|activity|provider|deeplink|permission|permiso/', $t) => 'MASVS-PLATFORM',
            default => 'MASVS-CODE',
        };
    }

    private function llm(Project $project): array
    {
        $std = AuditStandard::whereNull('org_id')->where('code', 'OWASPLLM10')->first();
        $audit = $std ? Audit::where('project_id', $project->id)->whereHas('scopes', fn ($q) => $q->where('standard_id', $std->id))->orderByDesc('id')->first() : null;
        $controls = $std ? $std->controls()->get() : collect();
        $results = $audit ? AuditResult::where('audit_id', $audit->id)->whereIn('control_id', $controls->pluck('id'))->get()->keyBy('control_id') : collect();

        return [
            'audit' => $audit ? ['id' => $audit->id, 'code' => $audit->code, 'title' => $audit->title, 'status' => $audit->status] : null,
            'standard_id' => $std?->id,
            'controls' => $controls->map(fn ($c) => ['code' => $c->code, 'title' => $c->title, 'result' => $results[$c->id]->result ?? 'pendiente'])->values(),
            'apps' => $this->aiApps($project),
        ];
    }

    /**
     * S36 · EXT-01: la lista manual para LLM se complementa con las pruebas automáticas de S34. Por cada
     * activo del proyecto con perfil IA, su última ejecución (sin casos ni respuestas, solo el resultado).
     *
     * @return list<array{id: int, name: string, environment: string|null, last_run: array<string, mixed>|null}>
     */
    private function aiApps(Project $project): array
    {
        $assets = SecAsset::where('project_id', $project->id)->whereIn('kind', SecAsset::NEEDS_LETTER)->where('active', true)->orderBy('name')->get(['id', 'name']);
        $profiles = AiProfile::whereIn('asset_id', $assets->pluck('id')->all() ?: [0])->get(['asset_id', 'environment'])->keyBy('asset_id');
        // Solo la última ejecución de cada activo (un proyecto puede tener miles).
        $latest = AiTestRun::selectRaw('max(id)')->whereIn('asset_id', $profiles->keys()->all() ?: [0])->groupBy('asset_id');
        $runs = AiTestRun::whereIn('id', $latest)->get(['id', 'asset_id', 'status', 'total', 'passed', 'pass_pct', 'regression', 'created_at'])->keyBy('asset_id');

        return $assets->filter(fn (SecAsset $a) => $profiles->has($a->id))->map(fn (SecAsset $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'environment' => $profiles[$a->id]->environment,
            'last_run' => ($r = $runs[$a->id] ?? null) ? [
                'status' => $r->status, 'total' => $r->total, 'passed' => $r->passed, 'pass_pct' => $r->pass_pct,
                'regression' => (bool) $r->regression, 'created_at' => $r->created_at?->toIso8601String(),
            ] : null,
        ])->values()->all();
    }

    private function cloud(Collection $assets, Collection $findings, Collection $ran): array
    {
        $own = $findings->whereIn('asset_id', $assets->pluck('id')->all())->where('category', 'nube');

        return [
            'assets' => $assets->map(fn (SecAsset $a) => ['id' => $a->id, 'name' => $a->name, 'provider' => $a->meta['provider'] ?? null, 'has_credentials' => $a->secret_encrypted !== null, 'tested' => $ran->contains($a->id)])->values(),
            'groups' => $own->groupBy('title')->map(fn ($g, $title) => ['title' => $title, 'findings' => $g->count(), 'priority' => $g->sortBy(fn ($f) => ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3][$f->priority] ?? 9)->first()->priority])->sortByDesc('findings')->values()->take(20),
        ];
    }
}
