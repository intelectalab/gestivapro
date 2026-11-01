<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Seeder;

/**
 * Datos iniciales: solo la organización interna. Las personas se crean desde el
 * sistema (S1) para que ninguna contraseña quede escrita en el código.
 */
class DatabaseSeeder extends Seeder
{
    public function run(ProvisionOrganization $provision, OrgContext $context): void
    {
        $exists = $context->runAsSystem(fn () => Organization::where('slug', 'gsc')->exists());

        if (! $exists) {
            $provision->handle(['slug' => 'gsc', 'name' => 'GRUPO DE SOLUCIONES CREATIVAS', 'kind' => 'interna']);
        }
    }
}
