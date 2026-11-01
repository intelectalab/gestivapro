<?php

namespace App\Support\Audits;

use App\Models\AuditControl;
use App\Models\AuditStandard;
use App\Support\Tenancy\OrgContext;
use RuntimeException;

/**
 * Catálogo de normas de fábrica (S11-1): las 9 de resources/audits/standards.json. Los requisitos de
 * ASVS 5.0 se cargan del JSON oficial de OWASP (versión v5.0.0_release, CC BY-SA 4.0, con atribución);
 * no se transcriben a mano. De las normas ISO solo se guarda el código y un título corto.
 */
class Catalog
{
    public const ASVS_FILE = 'audits/asvs-5.0.0-en.flat.json';

    public const ASVS_ATTRIBUTION = 'OWASP Application Security Verification Standard 5.0.0 · © OWASP Foundation · licencia CC BY-SA 4.0 · texto original en inglés';

    /** Dimensión del puntaje de cada norma de fábrica (S11-3). */
    private const DIMENSION = ['ASVS5' => 'seguridad', 'OWASP10' => 'seguridad', 'OWASPAPI10' => 'seguridad', 'OWASPLLM10' => 'seguridad', 'MASVS' => 'seguridad', 'ISO25010' => 'calidad', 'ISO27001' => 'procesos', 'LPDP29733' => 'cumplimiento', 'SBS504' => 'cumplimiento'];

    /** Controles que miden dependencias y no la norma en general. */
    private const DEPENDENCY_CONTROLS = ['OWASP10' => ['A06'], 'OWASPLLM10' => ['LLM03'], 'ISO27001' => []];

    public function __construct(private readonly OrgContext $context) {}

    /** Carga o actualiza las normas de fábrica. Se puede repetir sin duplicar. */
    public function syncFactory(): void
    {
        $this->context->runAsSystem(function (): void {
            $seed = json_decode((string) file_get_contents(resource_path('audits/standards.json')), true);
            foreach ($seed as $item) {
                $standard = AuditStandard::whereNull('org_id')->where('code', $item['code'])->first() ?? new AuditStandard(['code' => $item['code']]);
                $standard->fill([
                    'name' => $item['name'],
                    'version' => $item['version'] ?? null,
                    'source_url' => $item['source_url'] ?? null,
                    'dimension' => self::DIMENSION[$item['code']] ?? 'seguridad',
                    'has_levels' => $item['code'] === 'ASVS5',
                    'attribution' => $item['code'] === 'ASVS5' ? self::ASVS_ATTRIBUTION : null,
                ])->save();

                if ($item['code'] === 'ASVS5') {
                    $this->importAsvs($standard, resource_path(self::ASVS_FILE), $item['chapters'] ?? []);

                    continue;
                }
                foreach ($item['controls'] ?? [] as $i => [$code, $title]) {
                    $dependency = in_array($code, self::DEPENDENCY_CONTROLS[$item['code']] ?? [], true);
                    AuditControl::updateOrCreate(['standard_id' => $standard->id, 'code' => $code], ['title' => $title, 'sort' => $i, 'dimension' => $dependency ? 'dependencias' : null]);
                }
            }
        });
    }

    /**
     * Requisitos de ASVS desde el archivo plano oficial (requirements[]: chapter_id, section_name,
     * req_id, req_description, L). Los capítulos se muestran con su nombre en español.
     *
     * @param  list<string>  $spanishChapters  «V1 Codificación y saneamiento», …
     */
    public function importAsvs(AuditStandard $standard, string $path, array $spanishChapters = []): int
    {
        $data = json_decode((string) @file_get_contents($path), true);
        $rows = $data['requirements'] ?? null;
        if (! is_array($rows) || $rows === []) {
            throw new RuntimeException('El archivo no es el JSON plano oficial de ASVS (falta «requirements»).');
        }
        $names = [];
        foreach ($spanishChapters as $label) {
            if (preg_match('/^(V\d+)\s+(.+)$/u', $label, $m) === 1) {
                $names[$m[1]] = $m[2];
            }
        }
        $count = 0;
        foreach ($rows as $i => $row) {
            if (empty($row['req_id']) || empty($row['req_description']) || ! in_array((string) ($row['L'] ?? ''), ['1', '2', '3'], true)) {
                continue;
            }
            $chapter = $row['chapter_id'].' '.($names[$row['chapter_id']] ?? $row['chapter_name']);
            $dependency = stripos((string) ($row['section_name'] ?? ''), 'dependenc') !== false;
            AuditControl::updateOrCreate(['standard_id' => $standard->id, 'code' => $row['req_id']], [
                'chapter' => mb_substr($chapter, 0, 150),
                'title' => $row['req_description'],
                'level' => (int) $row['L'],
                'dimension' => $dependency ? 'dependencias' : null,
                'sort' => $i,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Controles de una norma propia desde un CSV «código;título[;capítulo]» (o con comas).
     *
     * @return list<array{code: string, title: string, chapter: ?string}>
     */
    public static function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? '';
        $lines = preg_split('/\r\n|\n|\r/', trim($content)) ?: [];
        $delimiter = substr_count($lines[0] ?? '', ';') >= substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $out = [];
        foreach ($lines as $n => $line) {
            $cols = array_map('trim', str_getcsv($line, $delimiter, '"', ''));
            if ($n === 0 && in_array(mb_strtolower($cols[0] ?? ''), ['codigo', 'código', 'code'], true)) {
                continue;
            }
            if (($cols[0] ?? '') === '' || ($cols[1] ?? '') === '') {
                continue;
            }
            $out[] = ['code' => mb_substr($cols[0], 0, 40), 'title' => mb_substr($cols[1], 0, 2000), 'chapter' => isset($cols[2]) && $cols[2] !== '' ? mb_substr($cols[2], 0, 150) : null];
        }

        return $out;
    }
}
