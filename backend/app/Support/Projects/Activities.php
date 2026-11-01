<?php

namespace App\Support\Projects;

use App\Models\Activity;
use App\Models\Issue;
use App\Models\Project;

/** Registra lo que pasó en un proyecto (pantalla Actividad y pestaña Actividad de cada incidencia). */
class Activities
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function log(Project $project, ?Issue $issue, string $action, string $summary, ?array $data = null): void
    {
        Activity::create([
            'project_id' => $project->id,
            'issue_id' => $issue?->id,
            'user_id' => auth()->id(),
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
            'data' => $data,
        ]);
    }
}
