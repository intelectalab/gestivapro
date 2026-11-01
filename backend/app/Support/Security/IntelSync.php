<?php

namespace App\Support\Security;

use App\Models\Finding;
use App\Models\VulnIntel;
use App\Support\Delivery\DeliverySettings;
use App\Support\Delivery\Findings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Inteligencia pública de vulnerabilidades (S4-13), igual para todas las organizaciones:
 *  - EPSS (FIRST): probabilidad de que una vulnerabilidad se explote en los próximos 30 días;
 *  - KEV (CISA): vulnerabilidades que ya se están explotando.
 * Se descargan una vez al día. En «modo sin internet» no sale ninguna conexión y los archivos se suben a mano.
 * Después de cada carga se recalcula la prioridad de los hallazgos abiertos con CVE.
 * OSV y la base de Trivy las usa el runner; aquí solo se guarda si están encendidas.
 */
class IntelSync
{
    public const SOURCES = ['epss', 'kev', 'osv', 'trivy'];

    public function __construct(private readonly OrgContext $context) {}

    /** @return array{offline: bool, enabled: array<string, bool>, epss: array<string, mixed>, kev: array<string, mixed>} */
    public static function state(): array
    {
        $value = json_decode((string) DB::table('platform_settings')->where('key', 'intel')->value('value'), true) ?: [];

        return [
            'offline' => (bool) ($value['offline'] ?? false),
            'enabled' => array_merge(array_fill_keys(self::SOURCES, true), $value['enabled'] ?? []),
            'epss' => $value['epss'] ?? [],
            'kev' => $value['kev'] ?? [],
        ];
    }

    /** @param  array<string, mixed>  $changes */
    public static function saveState(array $changes, ?int $userId = null): void
    {
        $value = array_replace_recursive(self::state(), $changes);
        DB::table('platform_settings')->updateOrInsert(['key' => 'intel'], ['value' => json_encode($value), 'updated_by' => $userId, 'updated_at' => now()]);
    }

    /** Descarga diaria. Devuelve un resumen por fuente. */
    public function sync(): array
    {
        $state = self::state();
        if ($state['offline']) {
            return ['epss' => 'modo sin internet', 'kev' => 'modo sin internet'];
        }
        $result = [];
        foreach (['epss', 'kev'] as $source) {
            if (! $state['enabled'][$source]) {
                $result[$source] = 'apagada';

                continue;
            }
            try {
                $response = Http::timeout(120)->connectTimeout(10)->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https']]])->get((string) config("services.intel.{$source}"));
                if (! $response->successful()) {
                    throw new ParseException("La descarga respondió {$response->status()}.");
                }
                $count = $this->import($source, $response->body());
                $result[$source] = "{$count} CVE";
            } catch (ConnectionException) {
                $result[$source] = $this->fail($source, 'No hay conexión con la fuente. Se reintenta mañana.');
            } catch (ParseException $e) {
                $result[$source] = $this->fail($source, $e->getMessage());
            }
        }

        return $result;
    }

    /** Carga un archivo de EPSS (CSV, también .gz) o de KEV (JSON). Devuelve cuántos CVE trae. */
    public function import(string $source, string $content): int
    {
        $count = $source === 'epss' ? $this->importEpss($content) : $this->importKev($content);
        self::saveState([$source => ['last_at' => now()->toIso8601String(), 'count' => $count, 'error' => null]]);
        $this->recompute();

        return $count;
    }

    private function importEpss(string $content): int
    {
        if (str_starts_with($content, "\x1f\x8b")) {
            $content = @gzdecode($content);
            if ($content === false) {
                throw new ParseException('El archivo de EPSS está dañado.');
            }
        }
        $lines = preg_split('/\r?\n/', $content) ?: [];
        $date = null;
        $rows = [];
        $count = 0;
        foreach ($lines as $line) {
            if (str_starts_with($line, '#')) {
                $date = preg_match('/score_date:(\d{4}-\d{2}-\d{2})/', $line, $m) === 1 ? $m[1] : $date;

                continue;
            }
            $cols = str_getcsv($line, ',', '"', '');
            if (count($cols) < 3 || preg_match('/^CVE-\d{4}-\d{4,}$/', $cols[0]) !== 1 || ! is_numeric($cols[1])) {
                continue;
            }
            $rows[] = ['cve' => $cols[0], 'epss' => min(1, max(0, (float) $cols[1])), 'percentile' => is_numeric($cols[2]) ? min(1, max(0, (float) $cols[2])) : null, 'epss_date' => $date, 'kev' => false, 'updated_at' => now()];
            if (count($rows) === 2000) {
                $count += $this->upsert($rows, ['epss', 'percentile', 'epss_date', 'updated_at']);
                $rows = [];
            }
        }
        $count += $this->upsert($rows, ['epss', 'percentile', 'epss_date', 'updated_at']);
        if ($count === 0) {
            throw new ParseException('El archivo no tiene datos de EPSS (se espera CSV con cve,epss,percentile).');
        }

        return $count;
    }

    private function importKev(string $content): int
    {
        $data = json_decode($content, true);
        if (! is_array($data) || ! isset($data['vulnerabilities']) || ! is_array($data['vulnerabilities'])) {
            throw new ParseException('El archivo no es el catálogo KEV de CISA (JSON con «vulnerabilities»).');
        }
        $rows = [];
        foreach ($data['vulnerabilities'] as $v) {
            $cve = (string) ($v['cveID'] ?? '');
            if (preg_match('/^CVE-\d{4}-\d{4,}$/', $cve) === 1) {
                $rows[$cve] = ['cve' => $cve, 'kev' => true, 'kev_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['dateAdded'] ?? '')) ? $v['dateAdded'] : null, 'updated_at' => now()];
            }
        }
        if ($rows === []) {
            throw new ParseException('El catálogo KEV vino vacío.');
        }
        DB::transaction(function () use ($rows): void {
            VulnIntel::where('kev', true)->whereNotIn('cve', array_keys($rows))->update(['kev' => false, 'kev_date' => null]);
            foreach (array_chunk(array_values($rows), 2000) as $chunk) {
                $this->upsert($chunk, ['kev', 'kev_date', 'updated_at']);
            }
        });

        return count($rows);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function upsert(array $rows, array $update): int
    {
        if ($rows !== []) {
            VulnIntel::upsert($rows, ['cve'], $update);
        }

        return count($rows);
    }

    /** Recalcula la prioridad de los hallazgos abiertos con CVE, en todas las organizaciones. */
    private function recompute(): void
    {
        $this->context->runAsSystem(function (): void {
            Finding::with('asset:id,criticality')->whereNotNull('cve')->whereIn('status', Finding::OPEN)->chunkById(500, function ($findings): void {
                $intel = VulnIntel::whereIn('cve', $findings->pluck('cve')->unique())->get()->keyBy('cve');
                foreach ($findings as $f) {
                    $p = Priority::compute($f->severity, $f->cve, $f->asset->criticality, $intel[$f->cve] ?? null, $f->cvss, DeliverySettings::forOrg($f->org_id));
                    if ($p['priority'] !== $f->priority || $p['reason'] !== $f->priority_reason) {
                        $f->forceFill(['priority' => $p['priority'], 'priority_reason' => $p['reason']] + ($p['priority'] !== $f->priority ? ['due_on' => Findings::dueOn($f->org_id, $p['priority'], $f->first_seen_at)] : []))->save();
                    }
                }
            });
        });
    }

    private function fail(string $source, string $message): string
    {
        try {
            self::saveState([$source => ['error' => $message, 'failed_at' => now()->toIso8601String()]]);
        } catch (Throwable) {
            // Si ni siquiera se puede anotar el error, se informa por consola.
        }

        return "error: {$message}";
    }
}
