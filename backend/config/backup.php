<?php

/*
 * Copias de seguridad y aviso de caída (S5 · F3 y F4).
 *
 * Los comandos de PostgreSQL se escriben como texto con marcadores {host} {port} {user} {db}; se
 * separan por espacios (sin pasar por la consola), así que ningún valor puede llevar espacios.
 * La contraseña nunca va en el comando: se pasa en la variable de entorno PGPASSWORD.
 *
 * En un servidor con PostgreSQL instalado basta con los valores de fábrica. En local, pg_dump solo
 * existe dentro del contenedor tfa_db: ver BACKUP_DUMP_COMMAND en backend/.env.example.
 */

return [
    // Dónde se guardan las copias (disco local, fuera de la carpeta pública).
    'path' => 'backups',

    // Clave de cifrado. Vacía = se deriva de APP_KEY (si cambias APP_KEY, las copias viejas ya no se abren).
    'key' => env('BACKUP_KEY'),

    'connection' => [
        'host' => env('BACKUP_DB_HOST', env('DB_HOST', '127.0.0.1')),
        'port' => env('BACKUP_DB_PORT', env('DB_PORT', '5432')),
        'user' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
        'database' => env('DB_DATABASE'),
        'schema' => env('DB_SEARCH_PATH', 'tfa'),
    ],

    // pg_dump en formato propio (-Fc) solo del esquema de la aplicación. La seguridad por filas está forzada
    // también para el dueño de las tablas, así que la copia se toma con app.bypass_rls (ver Backups::env()).
    'dump_command' => env('BACKUP_DUMP_COMMAND', 'pg_dump -h {host} -p {port} -U {user} -d {db} -n {schema} -Fc --no-owner --enable-row-security'),
    'restore_command' => env('BACKUP_RESTORE_COMMAND', 'pg_restore -h {host} -p {port} -U {user} -d {db} --no-owner --exit-on-error'),
    'psql_command' => env('BACKUP_PSQL_COMMAND', 'psql -h {host} -p {port} -U {user} -d {db} -v ON_ERROR_STOP=1 -q -t -A'),

    // Base temporal donde se prueba cada semana que la copia se puede restaurar. La crea una vez el
    // administrador de PostgreSQL, con dueño el usuario de la aplicación (ver docs/instalacion-y-despliegue.md).
    'verify_database' => env('BACKUP_VERIFY_DATABASE', 'taskflow_audit_restore'),

    'timeout' => (int) env('BACKUP_TIMEOUT', 1800),

    // Cuántas se guardan: las automáticas de los últimos 14 días, 8 semanales (las del domingo) y las 10 manuales más recientes.
    'keep' => ['daily' => 14, 'weekly' => 8, 'manual' => 10],

    // Límites del chequeo de salud (tfa:health).
    'health' => [
        'max_backup_age_hours' => 26,
        'max_restore_test_days' => 8,
        'min_free_disk_percent' => 10,
        'stuck_job_minutes' => 15,
    ],
];
