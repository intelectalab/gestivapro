<?php

namespace App\Console\Commands;

use App\Support\Audit\AuditChain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** S26 (TEC-10): revisa todas las cadenas de la bitácora y deja el resultado para Plataforma › Auditoría. */
class AuditVerify extends Command
{
    protected $signature = 'tfa:audit-verify';

    protected $description = 'Revisa que la bitácora encadenada no se haya alterado';

    public function handle(AuditChain $chain): int
    {
        $results = $chain->verifyAll();
        $broken = array_values(array_filter($results, fn (array $r) => ! $r['ok']));
        DB::table('platform_settings')->updateOrInsert(['key' => 'audit_chain'], ['value' => json_encode([
            'at' => now()->toIso8601String(), 'chains' => count($results), 'rows' => array_sum(array_column($results, 'rows')), 'broken' => $broken,
        ]), 'updated_at' => now()]);

        foreach ($broken as $b) {
            $this->error("Cadena {$b['chain']} rota en el registro #{$b['broken_at']}: {$b['reason']}");
        }
        $this->info(count($results).' cadenas revisadas · '.($broken ? count($broken).' rotas' : 'todas intactas'));

        return $broken ? self::FAILURE : self::SUCCESS;
    }
}
