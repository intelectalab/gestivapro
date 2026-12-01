<?php

namespace App\Support\Audits;

use App\Models\Audit;
use App\Models\AuditReport;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\Organizations\Appearance;
use App\Support\Sbom\Technologies;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Informe de auditoría en PDF (S11-4): resumen ejecutivo, alcance y limitaciones, cumplimiento por
 * norma y dimensión, hallazgos con prioridad y plazo, pentest y firmas electrónicas simples del
 * auditor y del revisor. Lleva un QR a la página pública de verificación. Se guarda fuera de lo
 * público con su huella SHA-256 y no se cambia: una corrección es la versión siguiente.
 */
class ReportBuilder
{
    public function __construct(private readonly Audits $audits, private readonly Appearance $appearance) {}

    /** @param  Carbon|null  $at  fecha de emisión (solo la demostración la cambia) */
    public function issue(Audit $audit, User $reviewer, ?Carbon $at = null): AuditReport
    {
        $audit->loadMissing(['project:id,name,key,org_id', 'auditor:id,name', 'reviewer:id,name', 'version:id,name', 'scopes.standard']);
        $score = $this->audits->score($audit);
        $months = $this->audits->thresholds()['validity_months'];

        return DB::transaction(function () use ($audit, $reviewer, $score, $months, $at): AuditReport {
            $version = ((int) AuditReport::where('audit_id', $audit->id)->max('version')) + 1;
            $token = Str::random(48);
            $issuedAt = ($at ?? now())->copy()->startOfSecond();
            $validUntil = $issuedAt->copy()->addMonths(max(1, $months))->toDateString();
            $issuer = Organization::find($audit->org_id)?->name ?? 'GestivaPro';
            $verdict = $score['verdict'] ?? 'no_aprobado';
            $snapshot = [
                'code' => $audit->code,
                'title' => $audit->title,
                'client' => $audit->client_name,
                'provider' => $audit->provider_name,
                'issuer' => $issuer,
                'standards' => $this->standardsLabel($audit),
                'auditor' => $audit->auditor?->name,
                'reviewer' => $reviewer->name,
                'version' => $version,
                'score' => $score['total'] ?? 0,
                'verdict' => $verdict,
                'issued_at' => $issuedAt->toIso8601String(),
                'valid_until' => $validUntil,
                // S40 · Tecnologías y versiones del proyecto auditado.
                'technologies' => $audit->project_id && ($project = Project::find($audit->project_id)) ? app(Technologies::class)->forReport($project) : null,
            ];

            $pdf = $this->render($audit, $score, $snapshot, $this->verifyUrl($token));
            $sha = hash('sha256', $pdf);
            $path = "auditorias/{$audit->org_id}/{$audit->id}/v{$version}-{$sha}.pdf";
            Storage::disk('local')->put($path, $pdf);

            AuditReport::where('audit_id', $audit->id)->where('status', 'vigente')->update(['status' => 'reemplazado']);

            return AuditReport::create([
                'audit_id' => $audit->id, 'version' => $version, 'token' => $token, 'sha256' => $sha, 'path' => $path, 'snapshot' => $snapshot,
                'score' => $score['total'] ?? 0, 'score_label' => Str::limit($snapshot['standards'], 28, ''), 'verdict' => $verdict,
                'issued_by' => $reviewer->id, 'issued_by_name' => $reviewer->publicName(), 'issued_at' => $issuedAt, 'valid_until' => $validUntil, 'status' => 'vigente',
            ]);
        });
    }

    public static function verifyUrl(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/verificar/'.$token;
    }

    public function standardsLabel(Audit $audit): string
    {
        return $audit->scopes->map(fn ($s) => $s->standard->code === 'ASVS5' ? 'ASVS 5.0'.($s->level ? " N{$s->level}" : '') : self::withVersion($s->standard->name, $s->standard->version))->implode(', ');
    }

    /** «OWASP Top 10 2021», sin repetir el año si el nombre ya lo trae (ISO/IEC 27001:2022). */
    public static function withVersion(string $name, ?string $version): string
    {
        return $version && ! str_contains($name, $version) ? "{$name} {$version}" : $name;
    }

    /**
     * @param  array<string, mixed>  $score
     * @param  array<string, mixed>  $snapshot
     */
    private function render(Audit $audit, array $score, array $snapshot, string $url): string
    {
        $look = $this->appearance->current();
        $findings = $this->audits->findings($audit)->filter(fn (Finding $f) => $f->included)->values();
        $failed = AuditResult::with('control:id,code,title,standard_id,sort', 'control.standard:id,code')
            ->where('audit_id', $audit->id)->whereIn('result', ['no_cumple', 'parcial'])->get()
            ->sortBy(fn ($r) => [$r->control->standard_id, $r->control->sort])->take(150)->values();
        $qr = (new Writer(new ImageRenderer(new RendererStyle(180, 1), new SvgImageBackEnd)))->writeString($url);

        $html = view('audits.report', [
            'audit' => $audit,
            's' => $snapshot,
            'score' => $score,
            'findings' => $findings,
            'failed' => $failed,
            'url' => $url,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($qr),
            'brand' => $snapshot['issuer'],
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $look['primary'] ?? '') ? $look['primary'] : '#1D4F91',
            'verdicts' => Audit::VERDICTS,
            'dimensions' => AuditStandard::DIMENSIONS,
            'levels' => Finding::LEVELS_NAMES,
            'statuses' => Finding::STATUSES,
            'results' => AuditResult::RESULTS,
        ])->render();

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot([resource_path('views/audits')]);
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $pdf->addInfo('Title', "Informe {$snapshot['code']} v{$snapshot['version']}");
        $pdf->addInfo('Author', (string) $snapshot['issuer']);

        return (string) $pdf->output();
    }
}
