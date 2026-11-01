<?php

namespace App\Console\Commands;

use App\Models\ProjectFile;
use App\Support\Files\FileStore;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** Reintenta el antivirus de los archivos que quedaron «en revisión» porque no respondía (cada 5 minutos). */
class FilesScan extends Command
{
    protected $signature = 'tfa:files-scan';

    protected $description = 'Pasa por el antivirus los archivos pendientes de revisión';

    public function handle(OrgContext $context, FileStore $store): int
    {
        $count = 0;
        $context->runAsSystem(function () use ($store, $context, &$count): void {
            ProjectFile::with('project')->where('scan_status', 'pendiente')->orderBy('id')->limit(200)->get()->each(function (ProjectFile $file) use ($store, $context, &$count): void {
                $context->runForOrg($file->org_id, fn () => $store->scan($file));
                $count += $file->scan_status !== 'pendiente' ? 1 : 0;
            });
        });
        $this->line("Archivos revisados: {$count}.");

        return self::SUCCESS;
    }
}
