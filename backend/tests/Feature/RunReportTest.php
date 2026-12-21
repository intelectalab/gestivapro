<?php

namespace Tests\Feature;

use App\Models\AiVerification;
use App\Models\AiVerificationFinding;
use App\Models\Finding;
use App\Models\FindingOccurrence;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Reports\RunReport;
use App\Support\Tenancy\OrgContext;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\Options;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * PDF del resultado de cada corrida terminada en Perfiles y escaneos (D-PDF-1..6): escaneos de runner, del CI o subidos
 * y análisis con IA. Lleva el estado de hoy, no lleva fragmentos de código, queda en la bitácora con su huella y
 * solo lo descarga quien ve esos resultados.
 */
class RunReportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private int $projectId;

    private int $assetId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        [$this->projectId, $this->assetId] = app(OrgContext::class)->runForOrg($this->org->id, function (): array {
            $project = Project::where('key', 'PCL')->firstOrFail();
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'portal', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'alta']);

            return [$project->id, $asset->id];
        });
    }

    /** @param  array<string, mixed>  $attributes */
    private function job(array $attributes = []): ScanJob
    {
        return $this->asSystem(fn () => ScanJob::forceCreate($attributes + [
            'org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'source' => 'manual', 'status' => 'terminado',
            'engines' => ['semgrep', 'trivy'], 'branch' => 'main', 'scope' => 'principal', 'commit_sha' => str_repeat('c', 40), 'requested_by' => $this->leader->id,
            'summary' => ['nuevos' => 2, 'repetidos' => 0, 'cerrados' => 0, 'componentes' => 0, 'motores' => ['semgrep', 'trivy']],
            'queued_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(4), 'finished_at' => now(),
        ]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function finding(ScanJob $job, array $attributes): Finding
    {
        return $this->asSystem(function () use ($job, $attributes): Finding {
            $f = Finding::forceCreate($attributes + [
                'org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'fingerprint' => bin2hex(random_bytes(16)),
                'category' => 'sast', 'engine' => 'semgrep', 'status' => 'nuevo', 'first_seen_job_id' => $job->id, 'last_seen_job_id' => $job->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
            FindingOccurrence::forceCreate(['org_id' => $this->org->id, 'finding_id' => $f->id, 'job_id' => $job->id, 'engine' => $f->engine]);

            return $f;
        });
    }

    /** Arma el HTML del PDF dentro de la organización, como lo hace el pedido real. */
    private function html(string $method, string $model, int $id): string
    {
        return app(OrgContext::class)->runForOrg($this->org->id, fn () => app(RunReport::class)->{$method}($model::findOrFail($id), $this->leader));
    }

    public function test_a_finished_scan_downloads_as_pdf_with_todays_status_and_without_code(): void
    {
        $job = $this->job();
        $sql = $this->finding($job, ['title' => 'Inyección SQL en el buscador', 'severity' => 'alta', 'priority' => 'critica', 'file' => 'app/Search.php', 'line' => 42,
            'snippet' => 'DB::select("SELECT * FROM pagos WHERE id = $id") // CODIGO_SECRETO_1', 'description' => 'Usa parámetros enlazados en la consulta.']);
        $this->finding($job, ['title' => 'Librería con CVE', 'category' => 'sca', 'engine' => 'trivy', 'severity' => 'media', 'priority' => 'media', 'package' => 'guzzlehttp/guzzle', 'fixed_version' => '7.9.1', 'cve' => 'CVE-2026-0001']);
        // Un hallazgo de otro escaneo no entra.
        $this->finding($this->job(), ['title' => 'De otro escaneo', 'severity' => 'baja', 'priority' => 'baja']);
        // Hoy ya está en corrección: el PDF lo dice (D-PDF-4).
        $this->asSystem(fn () => $sql->forceFill(['status' => 'en_correccion', 'due_on' => now()->addDays(7)])->save());

        $html = $this->html('scanHtml', ScanJob::class, $job->id);
        $this->assertStringContainsString('Inyección SQL en el buscador', $html);
        $this->assertStringContainsString('En corrección', $html);
        $this->assertStringContainsString('app/Search.php:42', $html);
        $this->assertStringContainsString('Actualizar guzzlehttp/guzzle a 7.9.1', $html);
        $this->assertStringNotContainsString('De otro escaneo', $html);
        $this->assertStringNotContainsString('CODIGO_SECRETO_1', $html, 'sin fragmentos de código (D-PDF-1)');
        $this->assertLessThan(strpos($html, 'Librería con CVE'), strpos($html, 'Inyección SQL'), 'de mayor a menor prioridad');

        $pdf = $this->get("/api/proyectos/PCL/seguridad/escaneos/{$job->id}/informe.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(hash('sha256', $pdf->getContent()), $pdf->headers->get('X-Report-Sha256'));
        $this->assertStringContainsString("escaneo-PCL-{$job->id}.pdf", (string) $pdf->headers->get('Content-Disposition'));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'security.scan_report')->count()));
    }

    /** 21/12/2026: con rutas largas, «Otras IA» y «Estado» salían fuera de la hoja y los textos llegaban recortados. */
    public function test_nada_queda_fuera_de_la_hoja_ni_recortado_con_rutas_y_textos_largos(): void
    {
        $path = 'apps/api/app/Modules/Integrations/Infrastructure/Connectors/'.str_repeat('SincronizacionDeAsignaciones', 5).'Controller.php';
        $long = implode(' ', array_map(fn ($i) => "palabra{$i}", range(1, 400))).' FINAL';
        $run = $this->asSystem(fn () => AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'kind' => 'completa', 'status' => 'terminado', 'scope' => ['folders' => [$path]], 'summary' => [], 'finished_at' => now()]));
        $job = $this->job();
        $this->asSystem(function () use ($run, $path, $long): void {
            foreach (['critica', 'alta', 'alta'] as $i => $level) {
                AiVerificationFinding::forceCreate(['org_id' => $this->org->id, 'verification_id' => $run->id, 'kind' => 'sospecha', 'severity' => $level, 'certainty' => 'media', 'requirement' => 'Permisos en el servidor', 'file' => $path, 'line' => 270 + $i,
                    'evidence' => $long, 'suggested_test' => str_repeat('sinespacios', 100).' '.$long, 'status' => 'descartada', 'decision_note' => 'NOTA-DE-DECISION', 'consensus' => $i ? 'confirmada' : null, 'second_opinion' => [['verdict' => 'confirma']]]);
            }
        });
        $this->finding($job, ['title' => 'Imagen con root', 'severity' => 'alta', 'priority' => 'alta', 'file' => $path, 'description' => "<p>Agrega 'USER <usuario sin privilegios>'.</p> ".$long]);
        $this->finding($job, ['title' => 'Librería', 'engine' => 'trivy', 'severity' => 'alta', 'priority' => 'alta', 'package' => 'vendor/paquete', 'package_version' => '1.2.3']);

        $ai = $this->html('aiHtml', AiVerification::class, $run->id);
        $this->assertSame(3, substr_count($ai, ' FINAL'.' — Nota de quien decidió: NOTA-DE-DECISION'));
        $this->assertSame(6, substr_count($ai, ' FINAL'), 'la evidencia y la prueba llegan enteras');
        $this->assertStringContainsString('Alta: 1 a 2 de 2', $ai);
        $scan = $this->html('scanHtml', ScanJob::class, $job->id);
        $this->assertStringContainsString(e("'USER <usuario sin privilegios>'"), $scan);
        $this->assertStringContainsString('FINAL', $scan);
        $this->assertStringContainsString('vendor/paquete 1.2.3', $scan);

        foreach (['IA' => $ai, 'escaneo' => $scan] as $name => $html) {
            $this->assertSame([], $this->outside($html), "PDF de {$name}");
        }
    }

    public function test_mas_de_mil_filas_salen_todas_en_varios_pdf(): void
    {
        $run = $this->asSystem(fn () => AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'kind' => 'completa', 'status' => 'terminado', 'scope' => [], 'summary' => ['findings' => ['alta' => 900, 'baja' => 305]], 'finished_at' => now()]));
        $this->asSystem(fn () => collect(range(1, 1205))->map(fn ($i) => ['org_id' => $this->org->id, 'verification_id' => $run->id, 'kind' => 'mejora', 'severity' => $i <= 900 ? 'alta' : 'baja', 'certainty' => 'alta', 'requirement' => "Fila-{$i}-fin", 'evidence' => 'x', 'created_at' => now(), 'updated_at' => now()])
            ->chunk(500)->each(fn ($c) => DB::table('ai_verification_findings')->insert($c->values()->all())));

        $part = fn (int $n) => app(OrgContext::class)->runForOrg($this->org->id, fn () => app(RunReport::class)->aiHtml(AiVerification::findOrFail($run->id), $this->leader, $n));
        preg_match_all('/Fila-(\d+)-fin/', $part(1), $one);
        preg_match_all('/Fila-(\d+)-fin/', $two = $part(2), $rest);
        $this->assertSame([1000, 205], [count($one[1]), count($rest[1])]);
        $this->assertCount(1205, array_unique([...$one[1], ...$rest[1]]));
        $this->assertStringContainsString('PDF 2 de 2: observaciones 1.001 a 1.205 de 1.205', $two);
        $this->assertStringContainsString('Baja: 101 a 150 de 305', $two);

        $this->assertSame(2, collect($this->getJson('/api/proyectos/PCL/verificacion-ia')->assertOk()->json('data.runs'))->firstWhere('id', $run->id)['pdf_files']);
        $url = "/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf";
        $this->assertStringContainsString("analisis-ia-PCL-{$run->id}-parte-2-de-2.pdf", (string) $this->get("{$url}?parte=2")->assertOk()->headers->get('Content-Disposition'));
        $this->getJson("{$url}?parte=3")->assertStatus(422);
        $this->getJson("{$url}?parte=abc")->assertStatus(422);
    }

    /**
     * Textos que se salen de la hoja o de su celda al armar el PDF.
     *
     * @return list<string>
     */
    private function outside(string $html): array
    {
        $bad = [];
        $pdf = new Dompdf(new Options(['defaultFont' => 'DejaVu Sans']));
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->setCallbacks([['event' => 'end_frame', 'f' => function (Frame $frame, Canvas $canvas) use (&$bad): void {
            if ($frame->get_node()->nodeName !== '#text' || trim($frame->get_node()->nodeValue) === '') {
                return;
            }
            [$x, $y] = [$frame->get_position('x'), $frame->get_position('y')];
            $right = $x + $frame->get_margin_width();
            for ($cell = $frame->get_parent(); $cell && $cell->get_node()->nodeName !== 'td'; $cell = $cell->get_parent());
            $limit = $cell ? $cell->get_position('x') + $cell->get_margin_width() : $canvas->get_width();
            if ($right > min($limit, $canvas->get_width()) + 1 || $y + $frame->get_margin_height() > $canvas->get_height()) {
                $bad[] = mb_substr($frame->get_node()->nodeValue, 0, 60);
            }
        }]]);
        $pdf->render();

        return array_slice($bad, 0, 5);
    }

    public function test_only_finished_scans_and_branch_scans_show_what_the_branch_brings(): void
    {
        foreach (['en_cola', 'corriendo', 'fallo', 'cancelado'] as $status) {
            $job = $this->job(['status' => $status, 'finished_at' => null]);
            $this->get("/api/proyectos/PCL/seguridad/escaneos/{$job->id}/informe.pdf", ['Accept' => 'application/json'])->assertStatus(422);
        }

        $branch = $this->job(['scope' => 'rama', 'branch' => 'feature/pagos', 'source_branch' => 'feature/pagos', 'pr_number' => 12, 'summary' => ['nuevos' => 1, 'repetidos' => 0, 'ya_no_aparecen' => 1, 'componentes' => 0],
            'branch_diff' => ['new_count' => 1, 'gone_count' => 1, 'new' => [['title' => 'Clave escrita en el código', 'severity' => 'alta', 'engine' => 'gitleaks', 'file' => 'config/app.php', 'line' => 3]], 'gone' => [['title' => 'XSS corregido', 'engine' => 'semgrep', 'file' => 'web/a.tsx']]]]);
        $html = $this->html('scanHtml', ScanJob::class, $branch->id);
        $this->assertStringContainsString('Pull request #12 · feature/pagos', $html);
        $this->assertStringContainsString('Clave escrita en el código', $html);
        $this->assertStringContainsString('Ya no aparecen en la rama (1)', $html);
        $this->get("/api/proyectos/PCL/seguridad/escaneos/{$branch->id}/informe.pdf")->assertOk();
    }

    public function test_an_ai_run_downloads_with_the_other_ais_and_a_warning_when_it_stopped_at_the_cap(): void
    {
        $run = $this->asSystem(fn () => AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'kind' => 'completa', 'status' => 'terminado',
            'scope' => ['asset_id' => $this->assetId, 'focus' => 'codigo', 'folders' => ['app'], 'independent' => true], 'parts_total' => 3, 'parts_done' => 3, 'tokens_used' => 12000,
            'summary' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'reviewers' => [['name' => 'DeepSeek', 'model' => 'deepseek-chat']], 'part_errors' => [['part' => 2, 'error' => 'cortada']]],
            'requested_by' => $this->leader->id, 'finished_at' => now()]));
        $this->asSystem(function () use ($run): void {
            AiVerificationFinding::forceCreate(['org_id' => $this->org->id, 'verification_id' => $run->id, 'kind' => 'sospecha', 'severity' => 'baja', 'certainty' => 'media', 'requirement' => 'Falta paginar la lista', 'file' => 'app/List.php', 'line' => 9, 'evidence' => 'La consulta trae todo.']);
            AiVerificationFinding::forceCreate(['org_id' => $this->org->id, 'verification_id' => $run->id, 'kind' => 'sospecha', 'severity' => 'critica', 'certainty' => 'alta', 'requirement' => 'Cualquiera ve los pagos de otro', 'file' => 'app/Pay.php', 'line' => 20,
                'evidence' => 'No revisa el dueño del pago.', 'status' => 'confirmada', 'consensus' => 'confirmada', 'second_opinion' => [['name' => 'DeepSeek', 'verdict' => 'confirma']]]);
        });

        $html = $this->html('aiHtml', AiVerification::class, $run->id);
        $this->assertStringContainsString('Cualquiera ve los pagos de otro', $html);
        $this->assertStringContainsString('La mayoría confirma (1 de 1)', $html);
        $this->assertStringContainsString('DeepSeek', $html);
        $this->assertStringContainsString('1 parte no se pudo revisar', $html, 'avisa las partes cortadas');
        $this->assertLessThan(strpos($html, 'Falta paginar'), strpos($html, 'Cualquiera ve los pagos'), 'de mayor a menor gravedad');

        $pdf = $this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'ai.run_report')->count()));

        // Detenido por el tope: sale, con aviso. En curso no sale; el avance del kit tiene su propio informe.
        $this->asSystem(fn () => $run->forceFill(['status' => 'en_tope', 'parts_done' => 1])->save());
        $this->assertStringContainsString('se detuvo al llegar al tope', $this->html('aiHtml', AiVerification::class, $run->id));
        $this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf")->assertOk();
        $this->asSystem(fn () => $run->forceFill(['status' => 'corriendo'])->save());
        $this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf", ['Accept' => 'application/json'])->assertStatus(422);
        $this->asSystem(fn () => $run->forceFill(['status' => 'terminado', 'kind' => 'kit'])->save());
        $this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf", ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_people_from_another_organization_or_outside_the_project_cannot_download(): void
    {
        $job = $this->job();
        $run = $this->asSystem(fn () => AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'kind' => 'completa', 'status' => 'terminado', 'scope' => [], 'summary' => [], 'finished_at' => now()]));

        $other = $this->makeOrg('otra', 'Otra');
        $this->actingInOrg($this->makeMember($other, 'admin'), $other);
        $this->get("/api/proyectos/PCL/seguridad/escaneos/{$job->id}/informe.pdf", ['Accept' => 'application/json'])->assertNotFound();
        $this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf", ['Accept' => 'application/json'])->assertNotFound();

        // Alguien de la organización que no es del proyecto privado.
        $this->actingInOrg($this->makeMember($this->org, 'usuario'), $this->org);
        $this->assertContains($this->get("/api/proyectos/PCL/seguridad/escaneos/{$job->id}/informe.pdf", ['Accept' => 'application/json'])->status(), [403, 404]);
        $this->assertContains($this->get("/api/proyectos/PCL/verificacion-ia/{$run->id}/resultado.pdf", ['Accept' => 'application/json'])->status(), [403, 404]);

        // Un id de otro proyecto de la misma organización tampoco.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTR', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->get("/api/proyectos/OTR/seguridad/escaneos/{$job->id}/informe.pdf", ['Accept' => 'application/json'])->assertNotFound();
        $this->get("/api/proyectos/OTR/verificacion-ia/{$run->id}/resultado.pdf", ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(0, $this->asSystem(fn () => DB::table('audit_logs')->whereIn('action', ['security.scan_report', 'ai.run_report'])->count()));
    }
}
