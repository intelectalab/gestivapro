<?php

use App\Models\Organization;
use App\Support\Organizations\ProvisionOrganization;
use Illuminate\Database\Migrations\Migration;

/**
 * Datos de fábrica nuevos de S2 para las organizaciones que ya existían:
 * el rol «Líder de proyectos» y los tipos de incidencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        $provision = app(ProvisionOrganization::class);
        foreach (Organization::all() as $org) {
            $provision->syncFactoryData($org);
        }
    }

    public function down(): void
    {
        // Nada que deshacer: los tipos y roles se borran con sus tablas.
    }
};
