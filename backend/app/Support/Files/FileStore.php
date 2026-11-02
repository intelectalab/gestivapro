<?php

namespace App\Support\Files;

use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Support\Billing\PlanLimits;
use App\Support\Projects\Activities;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Archivos del proyecto (S7a-1):
 *  - hasta 25 MB cada uno y 2 GB por organización (valor de prueba hasta que haya precios reales);
 *  - se revisa el contenido real, no la extensión: PDF, imágenes (PNG, JPG, GIF, WEBP), Office
 *    (docx, xlsx, pptx), texto/CSV y ZIP; nunca ejecutables, PHP, HTML ni SVG;
 *  - se guardan fuera de la carpeta pública, con su huella, y pasan por el antivirus antes de poder
 *    descargarse (mientras tanto quedan «en revisión»).
 */
class FileStore
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    public const ORG_QUOTA = 2 * 1024 * 1024 * 1024;

    public const CATEGORIES = ['diseno' => 'Diseño', 'actas' => 'Actas', 'evidencia' => 'Evidencia', 'auditoria' => 'Auditoría', 'otros' => 'Otros'];

    private const MIMES = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'txt' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown', 'zip' => 'application/zip'];

    public function __construct(private readonly Antivirus $antivirus) {}

    /**
     * @param  array{category?: string, issue_id?: int|null, finding_id?: int|null, source?: string}  $meta
     * @param  list<string>|null  $onlyKinds  limita los tipos (los formularios públicos aceptan solo imagen y PDF)
     */
    public function store(Project $project, UploadedFile $upload, array $meta, ?User $actor, ?array $onlyKinds = null, int $maxBytes = self::MAX_BYTES): ProjectFile
    {
        $bytes = (int) $upload->getSize();
        if ($bytes <= 0) {
            throw new RuntimeException('El archivo está vacío.');
        }
        if ($bytes > $maxBytes) {
            throw new RuntimeException('El archivo pasa de '.intdiv($maxBytes, 1024 * 1024).' MB.');
        }
        // S14-3: en SaaS manda el almacenamiento del plan; la interna y las dedicadas conservan el tope de 2 GB.
        $org = app(OrgContext::class)->runAsSystem(fn () => Organization::find($project->org_id));
        if ($org?->isBilled()) {
            $message = app(PlanLimits::class)->limitMessage('storage_gb', $bytes / 1024 ** 3, $org);
            if ($message !== null) {
                throw new RuntimeException($message);
            }
        } elseif ((int) ProjectFile::withTrashed()->sum('bytes') + $bytes > self::ORG_QUOTA) {
            throw new RuntimeException('La organización llegó a su límite de 2 GB de archivos. Borra archivos que ya no uses.');
        }
        $content = (string) file_get_contents($upload->getRealPath());
        $name = $this->safeName($upload->getClientOriginalName());
        [$ext, $kind] = $this->detect($content, $name);
        if ($onlyKinds !== null && ! in_array($kind, $onlyKinds, true)) {
            throw new RuntimeException('Aquí solo se aceptan '.implode(' o ', array_map(fn ($k) => $k === 'imagen' ? 'imágenes' : strtoupper($k), $onlyKinds)).'.');
        }

        $sha = hash('sha256', $content);
        $path = "archivos/{$project->org_id}/{$project->id}/{$sha}.{$ext}";
        Storage::disk('local')->put($path, $content);
        $file = ProjectFile::create([
            'project_id' => $project->id,
            'issue_id' => $meta['issue_id'] ?? null,
            'finding_id' => $meta['finding_id'] ?? null,
            'category' => $meta['category'] ?? 'otros',
            'name' => $name,
            'mime' => self::MIMES[$ext],
            'kind' => $kind,
            'bytes' => $bytes,
            'sha256' => $sha,
            'path' => $path,
            'source' => $meta['source'] ?? 'interno',
            'uploaded_by' => $actor?->id,
        ]);
        $this->scan($file, $content);
        Activities::log($project, null, 'file.upload', "Subió el archivo {$file->name}");

        return $file;
    }

    /** Pasa el archivo por el antivirus; si no responde, queda pendiente y lo reintenta el comando programado. */
    public function scan(ProjectFile $file, ?string $content = null): void
    {
        try {
            $result = $this->antivirus->scan($content ?? (string) Storage::disk('local')->get($file->path));
        } catch (Throwable $e) {
            $file->forceFill(['scan_status' => 'pendiente', 'scan_detail' => 'El antivirus no respondió; se reintenta solo.'])->save();

            return;
        }
        if ($result['clean']) {
            $file->forceFill(['scan_status' => 'limpio', 'scan_detail' => null, 'scanned_at' => now()])->save();

            return;
        }
        // Infectado: se borra el contenido y queda el registro para saber qué pasó.
        Storage::disk('local')->delete($file->path);
        $file->forceFill(['scan_status' => 'infectado', 'scan_detail' => mb_substr($result['detail'], 0, 250), 'scanned_at' => now()])->save();
        Activities::log($file->project, null, 'file.infected', "El antivirus bloqueó el archivo {$file->name} ({$result['detail']})");
    }

    /** @return array{0: string, 1: string} [extensión, tipo] según el contenido */
    public function detect(string $content, string $name): array
    {
        $head = substr($content, 0, 16);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            str_starts_with($head, '%PDF-') => ['pdf', 'pdf'],
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => ['png', 'imagen'],
            str_starts_with($head, "\xFF\xD8\xFF") => ['jpg', 'imagen'],
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => ['gif', 'imagen'],
            str_starts_with($head, 'RIFF') && substr($content, 8, 4) === 'WEBP' => ['webp', 'imagen'],
            str_starts_with($head, "PK\x03\x04") => $this->zipKind($content, $ext),
            $this->isPlainText($content) => [in_array($ext, ['csv', 'md'], true) ? $ext : 'txt', 'texto'],
            default => throw new RuntimeException('Ese tipo de archivo no se acepta. Sube PDF, imágenes, Word, Excel, PowerPoint, texto, CSV o ZIP.'),
        };
    }

    /** Office moderno es un ZIP con una estructura propia; un ZIP con ejecutables o páginas web se rechaza. */
    private function zipKind(string $content, string $ext): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tfz');
        file_put_contents($tmp, $content);
        $zip = new ZipArchive;
        try {
            if ($zip->open($tmp) !== true) {
                throw new RuntimeException('El archivo ZIP está dañado.');
            }
            $names = [];
            for ($i = 0; $i < min($zip->numFiles, 5000); $i++) {
                $names[] = (string) $zip->getNameIndex($i);
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        if (in_array('[Content_Types].xml', $names, true)) {
            foreach (['word/' => 'docx', 'xl/' => 'xlsx', 'ppt/' => 'pptx'] as $prefix => $officeExt) {
                if (collect($names)->contains(fn ($n) => str_starts_with($n, $prefix))) {
                    if (collect($names)->contains(fn ($n) => str_ends_with(strtolower($n), 'vbaproject.bin'))) {
                        throw new RuntimeException('Los documentos con macros no se aceptan.');
                    }

                    return [$officeExt, 'office'];
                }
            }
        }
        $blocked = collect($names)->first(fn ($n) => preg_match('/\.(php\d?|phtml|phar|exe|dll|bat|cmd|ps1|sh|js|vbs|jar|html?|svg|msi|com|scr)$/i', $n) === 1);
        if ($blocked) {
            throw new RuntimeException("El ZIP trae un archivo que no se acepta ({$blocked}).");
        }

        return ['zip', 'zip'];
    }

    private function isPlainText(string $content): bool
    {
        $sample = substr($content, 0, 8192);
        if ($sample === '' || str_contains($sample, "\0") || ! mb_check_encoding($sample, 'UTF-8') && ! mb_check_encoding($sample, 'ISO-8859-1')) {
            return false;
        }

        // Un «texto» que en realidad es una página web o código ejecutable se rechaza.
        return preg_match('/<\?php|<script|<html|<svg|<!doctype html|^#!/im', $sample) !== 1;
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\pL\pN ._()-]+/u', '_', $name) ?? 'archivo';

        return mb_substr(trim($name, ' .') ?: 'archivo', 0, 200);
    }
}
