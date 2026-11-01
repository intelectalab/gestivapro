<?php

namespace App\Support\Trash;

use Illuminate\Database\Eloquent\Model;

/**
 * Anota quién envió el registro a la papelera (S7b-6). Se usa en los modelos con SoftDeletes.
 */
trait RecordsDeleter
{
    protected static function bootRecordsDeleter(): void
    {
        static::deleting(function (Model $model): void {
            if (! $model->isForceDeleting() && auth()->id()) {
                $model->forceFill(['deleted_by' => auth()->id()])->saveQuietly();
            }
        });
        static::restoring(function (Model $model): void {
            $model->deleted_by = null;
        });
    }
}
