<?php

namespace App\Support\Testing;

use App\Models\Project;
use App\Models\QaTestCase;
use App\Models\TestResult;
use App\Models\TestRun;
use App\Support\Security\ResultParser;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * S29 (PRU-01, RN-180): resultados de pruebas en JUnit XML que envía el CI.
 *  - El XML se lee sin cargar entidades externas ni de red (XXE).
 *  - Los mensajes de fallo pasan por el limpiador de secretos y de datos personales antes de guardarse.
 *  - Una prueba que falla y luego pasa en un reintento guarda el primer fallo y queda «pasó al reintentar».
 *  - Cada resultado se liga a su caso automático por «clase::nombre» (match_name).
 */
class TestResults
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @param  array{commit?: string|null, tested_commit?: string|null, suite?: string|null, environment?: string|null}  $meta */
    public function ingest(Project $project, string $xml, array $meta): TestRun
    {
        $cases = $this->parse($xml);
        $run = new TestRun([
            'project_id' => $project->id,
            'commit_sha' => isset($meta['commit']) ? strtolower($meta['commit']) : null,
            'tested_sha' => isset($meta['tested_commit']) ? strtolower($meta['tested_commit']) : (isset($meta['commit']) ? strtolower($meta['commit']) : null),
            'suite' => isset($meta['suite']) ? Str::limit($meta['suite'], 120, '') : null,
            'environment' => isset($meta['environment']) ? Str::limit($meta['environment'], 60, '') : null,
            'source' => 'ci',
        ]);
        $run->org_id = $project->org_id;
        $run->save();

        $known = QaTestCase::where('project_id', $project->id)->where('kind', 'automatica')->whereNotNull('match_name')->pluck('id', 'match_name');
        $totals = ['pass' => 0, 'fail' => 0, 'error' => 0, 'skipped' => 0, 'retried' => 0];
        $byName = [];
        foreach ($cases as $c) {
            $byName[$c['name']][] = $c;
        }
        foreach ($byName as $name => $attempts) {
            $last = end($attempts);
            $failedBefore = count($attempts) > 1 && collect($attempts)->slice(0, -1)->contains(fn ($a) => in_array($a['status'], ['fail', 'error'], true));
            $record = $failedBefore && $last['status'] === 'pass' ? collect($attempts)->first(fn ($a) => in_array($a['status'], ['fail', 'error'], true)) : $last;
            $result = new TestResult([
                'run_id' => $run->id,
                'case_id' => $known[$name] ?? null,
                'name' => Str::limit($name, 500, ''),
                'status' => $failedBefore && $last['status'] === 'pass' ? 'pass' : $record['status'],
                'retried_pass' => $failedBefore && $last['status'] === 'pass',
                'message' => $record['message'] ? Str::limit(ResultParser::redactText(ResultParser::maskPersonalData($record['message'])), 2000, '…') : null,
                'duration_ms' => $record['ms'],
            ]);
            $result->org_id = $project->org_id;
            $result->save();
            $totals[$result->status]++;
            if ($result->retried_pass) {
                $totals['retried']++;
            }
        }
        $run->forceFill(['totals' => $totals])->save();

        return $run;
    }

    /**
     * @return list<array{name: string, status: string, message: string|null, ms: int|null}>
     */
    public function parse(string $xml): array
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'El archivo de pruebas puede pesar hasta 20 MB.']);
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw ValidationException::withMessages(['file' => 'El JUnit no puede declarar DOCTYPE ni entidades.']);
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            throw ValidationException::withMessages(['file' => 'El archivo no es un JUnit XML válido.']);
        }
        $out = [];
        foreach ($doc->xpath('//testcase') ?: [] as $tc) {
            $class = trim((string) ($tc['classname'] ?? ''));
            $name = trim((string) ($tc['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $status = match (true) {
                isset($tc->failure) => 'fail',
                isset($tc->error) => 'error',
                isset($tc->skipped) => 'skipped',
                default => 'pass',
            };
            $node = $tc->failure ?? $tc->error ?? null;
            $message = $node !== null ? trim(((string) ($node['message'] ?? '')).' '.trim((string) $node)) : null;
            $out[] = ['name' => $class !== '' ? "{$class}::{$name}" : $name, 'status' => $status, 'message' => $message ?: null, 'ms' => isset($tc['time']) ? (int) round(((float) $tc['time']) * 1000) : null];
        }
        if ($out === []) {
            throw ValidationException::withMessages(['file' => 'El JUnit no trae ningún caso de prueba (<testcase>).']);
        }

        return $out;
    }
}
