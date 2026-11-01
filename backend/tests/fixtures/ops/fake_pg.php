<?php

// Reemplaza a pg_dump, pg_restore y psql en las pruebas de copias (PlatformOpsTest).
// Uso: php fake_pg.php dump|restore|psql|fail
$mode = $argv[1] ?? '';
$input = in_array($mode, ['restore', 'psql'], true) ? stream_get_contents(STDIN) : '';

switch ($mode) {
    case 'dump':
        // Algo más de 1 MB para que el cifrado use varios bloques; la contraseña llega solo por entorno.
        echo 'PGDMP-FALSO|'.getenv('PGPASSWORD').'|'.getenv('PGOPTIONS').'|'.str_repeat('datos ', 200000);
        exit(0);
    case 'restore':
        exit(str_starts_with($input, 'PGDMP-FALSO') ? 0 : 1);
    case 'psql':
        echo str_contains($input, 'SELECT') ? "SET\n63 2\n" : '';
        exit(0);
    default:
        fwrite(STDERR, 'pg_dump: error: connection to server failed');
        exit(1);
}
