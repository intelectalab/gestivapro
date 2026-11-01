<?php

use App\Models\Vendor;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S12 · Proveedores: ficha de cada empresa que desarrolla software para la organización. Las
 * auditorías apuntan a su proveedor (los nombres que ya existían se unen por nombre normalizado).
 * Los hallazgos de dependencias sospechosas usan la categoría «sospecha» y el motor «dependencias».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('normalized', 200);
            $table->string('ruc', 11)->nullable();
            $table->string('contact', 200)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['org_id', 'normalized']);
        });
        Rls::enable('vendors');

        Schema::table('audits', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->after('provider_name')->constrained('vendors')->nullOnDelete();
        });

        // Une las auditorías que ya existían con su proveedor.
        DB::statement("SELECT set_config('app.bypass_rls', 'on', true)");
        foreach (DB::table('audits')->whereNotNull('provider_name')->get(['id', 'org_id', 'provider_name']) as $audit) {
            $normalized = self::normalize($audit->provider_name);
            if ($normalized === '') {
                continue;
            }
            $id = DB::table('vendors')->where('org_id', $audit->org_id)->where('normalized', $normalized)->value('id')
                ?? DB::table('vendors')->insertGetId(['org_id' => $audit->org_id, 'name' => trim($audit->provider_name), 'normalized' => $normalized, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audits')->where('id', $audit->id)->update(['vendor_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('audits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_id');
        });
        Schema::dropIfExists('vendors');
    }

    private static function normalize(string $name): string
    {
        return Vendor::normalize($name);
    }
};
