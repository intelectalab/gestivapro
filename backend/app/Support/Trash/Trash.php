<?php

namespace App\Support\Trash;

use App\Models\DocPage;
use App\Models\Issue;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Borrado definitivo de lo que está en la papelera (S7b-6): a los 30 días, solo; o antes, si el
 * Administrador lo vacía. Los archivos borran también su contenido. Los informes de auditoría nunca
 * pasan por aquí (se revocan, S11).
 */
class Trash
{
    public const DAYS = 30;

    public function forceDelete(Model $model): void
    {
        if ($model instanceof ProjectFile && ! ProjectFile::withTrashed()->where('sha256', $model->sha256)->where('project_id', $model->project_id)->whereKeyNot($model->id)->exists()) {
            Storage::disk('local')->delete($model->path);
        }
        $model->forceDelete();
    }

    /** @param  Carbon|null  $before  null = todo lo que está en la papelera de la organización actual */
    public function purge(?Carbon $before): int
    {
        $n = 0;
        foreach ([ProjectFile::class, DocPage::class, Issue::class, Project::class] as $class) {
            $class::onlyTrashed()->when($before, fn ($q) => $q->where('deleted_at', '<', $before))->orderBy('id')->each(function (Model $m) use (&$n) {
                $this->forceDelete($m);
                $n++;
            });
        }

        return $n;
    }
}
