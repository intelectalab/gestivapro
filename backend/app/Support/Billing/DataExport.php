<?php

namespace App\Support\Billing;

use App\Models\Membership;
use App\Models\ProjectFile;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * «Exportar todo» (S14-6): un ZIP con cada tabla de la organización en JSON, las incidencias y los
 * hallazgos también en CSV (para Excel) y los archivos adjuntos que pasaron el antivirus. Nunca incluye
 * claves, tokens ni contraseñas (ni siquiera cifradas). Se arma dentro de la organización: la seguridad
 * por filas impide que se cuele un dato de otra.
 */
class DataExport
{
    /** Columnas que nunca salen en la exportación. */
    private const SECRET = '/(password|secret|token|_encrypted$|_hash$|api_key|recovery|signature_key)/i';

    public function __construct(private readonly OrgContext $context) {}

    /** @return string ruta temporal del ZIP (quien llama lo borra después de enviarlo) */
    public function build(string $orgId): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tfa-export-');
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo armar el archivo de exportación.');
        }

        $this->context->runForOrg($orgId, function () use ($zip): void {
            $zip->addFromString('LEEME.txt', implode("\n", [
                'Exportación completa de la organización en Sello de Software ('.now()->format('d/m/Y H:i').').',
                'datos/*.json: una tabla por archivo, tal como está guardada (sin claves ni contraseñas).',
                'csv/: incidencias y hallazgos para abrir en Excel.',
                'adjuntos/: archivos subidos a los proyectos que pasaron el antivirus.',
            ]));
            foreach ($this->tables() as $table) {
                $rows = DB::table($table)->get()->map(fn ($r) => $this->clean((array) $r))->all();
                $zip->addFromString("datos/{$table}.json", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
            $people = Membership::query()->join('users', 'users.id', '=', 'memberships.user_id')->where('users.is_platform_admin', false)->get(['users.id', 'users.name', 'users.email', 'memberships.status', 'memberships.role_id'])->toArray();
            $zip->addFromString('datos/personas.json', json_encode($people, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            $this->csv($zip, 'csv/incidencias.csv', DB::table('issues')->join('projects', 'projects.id', '=', 'issues.project_id')
                ->orderBy('projects.key')->orderBy('issues.number')
                ->get(['projects.key as proyecto', 'issues.number as numero', 'issues.title as titulo', 'issues.priority as prioridad', 'issues.due_on as vence', 'issues.created_at as creada'])->map(fn ($r) => (array) $r)->all());
            $this->csv($zip, 'csv/hallazgos.csv', DB::table('findings')->join('projects', 'projects.id', '=', 'findings.project_id')
                ->orderBy('findings.id')->get(['projects.key as proyecto', 'findings.title as titulo', 'findings.severity as severidad', 'findings.status as estado', 'findings.first_seen_at as visto'])->map(fn ($r) => (array) $r)->all());

            foreach (ProjectFile::where('scan_status', 'limpio')->get(['id', 'name', 'path']) as $file) {
                if (Storage::disk('local')->exists($file->path)) {
                    $zip->addFile(Storage::disk('local')->path($file->path), "adjuntos/{$file->id}-".basename($file->name));
                }
            }
        });
        $zip->close();

        return $tmp;
    }

    /**
     * Quita las columnas secretas y, dentro de los valores JSON (ajustes de correo, del asistente…),
     * también las claves secretas anidadas.
     */
    private function clean(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            if (preg_match(self::SECRET, (string) $key)) {
                continue;
            }
            if (is_string($value) && ($value[0] ?? '') !== '' && in_array($value[0], ['{', '['], true) && is_array($decoded = json_decode($value, true))) {
                $value = $this->clean($decoded);
            } elseif (is_array($value)) {
                $value = $this->clean($value);
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /** @return list<string> tablas con org_id del esquema de la aplicación */
    private function tables(): array
    {
        return array_map(fn ($r) => $r->table_name, DB::select(<<<'SQL'
            SELECT table_name FROM information_schema.columns
            WHERE table_schema = current_schema() AND column_name = 'org_id' ORDER BY table_name
        SQL));
    }

    private function csv(ZipArchive $zip, string $name, array $rows): void
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // Excel abre bien las tildes
        if ($rows !== []) {
            fputcsv($out, array_keys($rows[0]), ';', '"', '');
        }
        foreach ($rows as $row) {
            // Una celda que empieza con = + - @ no se ejecuta como fórmula en Excel.
            fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row), ';', '"', '');
        }
        rewind($out);
        $zip->addFromString($name, (string) stream_get_contents($out));
        fclose($out);
    }
}
