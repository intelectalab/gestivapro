<?php

namespace App\Console\Commands;

use App\Models\AiEvalProfile;
use App\Models\AiEvalSchedule;
use App\Models\Project;
use App\Models\User;
use App\Support\Ai\EvalProfiles;
use App\Support\Ai\Independence;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\DeliveryGate;
use App\Support\Kits\KitImporter;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * S51 (OPI-03) · Deja un proyecto listo para que GestivaPro supervise su propio desarrollo, en un solo paso y con
 * confirmación: le cambia el nombre, archiva los proyectos duplicados, marca la IA con la que programa el equipo (IAJ-01),
 * importa JUNTOS los CSV de los kits (si se importaran por separado, el segundo retiraría las historias del primero) y
 * programa el perfil «Auditoría» cada lunes a la hora de fábrica (IAJ-02). Sin --confirmar solo muestra lo que haría.
 *
 * Ejemplo: php artisan tfa:supervision-propia TSKF --nombre=GestivaPro --archivar=GTA --ia-programador=anthropic
 *          --kit=tests/fixtures/kits/GestivaPro_Jira_Importacion_v1.5.csv --kit=/root/GestivaPro_Jira_Importacion_v1.6_interno.csv
 *          --version-kit="1.8 + 1.9" --confirmar
 */
class OwnSupervision extends Command
{
    protected $signature = 'tfa:supervision-propia {proyecto : clave del proyecto} {--nombre= : nombre nuevo} {--archivar=* : claves de proyectos duplicados a archivar}
        {--ia-programador=* : proveedores de IA con que programa el equipo} {--kit=* : CSV de los kits, se importan juntos} {--version-kit= : versión del kit importado}
        {--perfil=Auditoría : perfil semanal que se programa} {--confirmar : hacer los cambios}';

    protected $description = 'Prepara el proyecto con que GestivaPro supervisa su propio desarrollo';

    public function handle(OrgContext $context, KitImporter $importer, EvalProfiles $profiles, OrgSettings $settings, AuditLogger $audit): int
    {
        $key = (string) $this->argument('proyecto');
        $project = $context->runAsSystem(fn () => Project::where('key', $key)->first());
        if (! $project) {
            $this->error("No existe el proyecto {$key}.");

            return self::FAILURE;
        }
        $apply = (bool) $this->option('confirmar');

        return $context->runForOrg($project->org_id, function () use ($project, $importer, $profiles, $settings, $audit, $apply): int {
            $actor = User::find($project->lead_id ?? $project->created_by);
            if (! $actor) {
                $this->error('El proyecto no tiene líder: asígnale uno antes.');

                return self::FAILURE;
            }

            // Kits: se leen todos y se juntan en un solo plan.
            $items = [];
            $names = [];
            foreach ((array) $this->option('kit') as $path) {
                $file = is_file($path) ? $path : base_path($path);
                if (! is_file($file)) {
                    $this->error("No encuentro el archivo {$path}.");

                    return self::FAILURE;
                }
                $parsed = $importer->parse((string) file_get_contents($file));
                if ($parsed['error']) {
                    $this->error(basename($file).': '.$parsed['error']);

                    return self::FAILURE;
                }
                $items = [...$items, ...$parsed['items']];
                $names[] = basename($file);
            }
            $plan = $items === [] ? null : $importer->plan($project, $items);
            if ($plan && $plan['errors'] > 0) {
                $this->error("Los CSV juntos tienen {$plan['errors']} filas con error: revísalos en Importar kit antes de seguir.");

                return self::FAILURE;
            }

            $generators = Independence::normalize((array) $this->option('ia-programador'));
            $archive = Project::whereIn('key', (array) $this->option('archivar'))->where('id', '!=', $project->id)->get();
            $name = $this->option('nombre');
            $this->line("Proyecto {$project->key}: «{$project->name}»".($name ? " → «{$name}»" : ''));
            foreach ($archive as $p) {
                $this->line("Archivar {$p->key} «{$p->name}»");
            }
            if ($generators !== []) {
                $this->line('IA del programador: '.implode(', ', $generators));
            }
            if ($plan) {
                $this->line('Kits ('.implode(' + ', $names).'): '.count(array_filter($plan['items'], fn ($i) => ($i['action'] ?? '') === 'crear')).' historias nuevas, '.count($plan['retire']).' retiradas');
            }
            $this->line("Programar «{$this->option('perfil')}» cada lunes a las ".$settings->get('ai_schedule')['time'].' (Lima)');
            if (! $apply) {
                $this->warn('No se cambió nada. Agrega --confirmar para hacerlo.');

                return self::SUCCESS;
            }

            if ($name) {
                $project->forceFill(['name' => mb_substr((string) $name, 0, 120)])->save();
            }
            foreach ($archive as $p) {
                $p->forceFill(['status' => 'archivado'])->save();
            }
            if ($generators !== []) {
                $policy = DeliveryGate::settings($project->id);
                $policy->fill(['generator_providers' => $generators, 'updated_by' => $actor->id]);
                $policy->org_id = $project->org_id;
                $policy->save();
            }
            if ($plan) {
                $importer->apply($project, $plan, $actor, ['file_name' => mb_substr(implode(' + ', $names), 0, 190), 'sha256' => hash('sha256', json_encode($items)), 'kit_version' => (string) ($this->option('version-kit') ?: '1.8 + 1.9')]);
            }
            $profiles->ensureDefaults();
            $profile = AiEvalProfile::where('name', (string) $this->option('perfil'))->first();
            if ($profile) {
                $schedule = AiEvalSchedule::firstOrNew(['project_id' => $project->id, 'profile_id' => $profile->id]);
                $schedule->fill(['frequency' => 'semanal', 'weekday' => 1, 'time' => $settings->get('ai_schedule')['time'], 'updated_by' => $actor->id]);
                $schedule->next_run_at = EvalProfiles::nextRun($schedule);
                $schedule->save();
            } else {
                $this->warn("No existe el perfil «{$this->option('perfil')}»: prográmalo en Análisis con IA › Perfiles y programación.");
            }
            $audit->record('project.own_supervision', "Preparó {$project->key} para que GestivaPro supervise su propio desarrollo", $project);
            $this->info('Listo.');

            return self::SUCCESS;
        });
    }
}
