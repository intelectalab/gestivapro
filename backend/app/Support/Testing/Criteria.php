<?php

namespace App\Support\Testing;

use App\Models\AcceptanceCriterion;
use App\Models\Issue;

/**
 * S29 (S29-1): cada criterio de aceptación tiene su propio número (tabla acceptance_criteria), y la lista con
 * casillas de la incidencia (issues.acceptance_criteria) sigue igual: cada elemento guarda su número en «cid».
 * Si un elemento llega sin número (por ejemplo, desde una pantalla vieja), se reconoce por su texto.
 */
class Criteria
{
    public static function sync(Issue $issue): void
    {
        $items = is_array($issue->acceptance_criteria) ? array_values($issue->acceptance_criteria) : [];
        $rows = AcceptanceCriterion::where('issue_id', $issue->id)->get()->keyBy('id');
        $used = [];
        $changed = false;

        foreach ($items as $i => $item) {
            $text = mb_substr(trim((string) ($item['text'] ?? '')), 0, 1000);
            if ($text === '') {
                continue;
            }
            $row = isset($item['cid']) && isset($rows[(int) $item['cid']]) && ! isset($used[(int) $item['cid']]) ? $rows[(int) $item['cid']] : null;
            $row ??= $rows->first(fn (AcceptanceCriterion $r) => ! isset($used[$r->id]) && $r->text === $text);
            $row ??= new AcceptanceCriterion(['issue_id' => $issue->id]);
            $row->fill(['position' => $i, 'text' => $text, 'done' => (bool) ($item['done'] ?? false)]);
            $row->org_id = $issue->org_id;
            $row->save();
            $used[$row->id] = true;
            if ((int) ($item['cid'] ?? 0) !== $row->id) {
                $items[$i]['cid'] = $row->id;
                $changed = true;
            }
        }
        // Lo que se quitó de la lista deja de ser criterio (sus casos quedan sin criterio, no se borran).
        $rows->reject(fn (AcceptanceCriterion $r) => isset($used[$r->id]))->each->delete();

        if ($changed) {
            $issue->acceptance_criteria = $items;
            $issue->saveQuietly();
        }
    }
}
