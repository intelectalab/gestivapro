<?php

use App\Support\Ops\Operation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// S3: lee lo nuevo de GitHub de cada repositorio conectado (en local: php artisan schedule:work).
Schedule::command('tfa:sync-repos')->everyFiveMinutes()->withoutOverlapping();

// S4: escaneos programados y corte por tiempo (cada 5 min; cada perfil corre una vez en su hora); EPSS y KEV una vez al día.
Schedule::command('tfa:scan-schedule')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tfa:intel-sync')->dailyAt('03:00')->withoutOverlapping();

// S5: copia cifrada diaria, prueba de restauración semanal y chequeo de salud (avisa si algo se cae).
Schedule::command('tfa:backup')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('tfa:backup-verify')->weeklyOn(0, '04:00')->withoutOverlapping();
// S26 (TEC-10): revisión diaria de la bitácora encadenada.
Schedule::command('tfa:audit-verify')->dailyAt('03:15')->withoutOverlapping();
// S26 (SEC-16): dominios de los sitios a escanear, cada día (cada uno se revisa a los 30 días).
Schedule::command('tfa:domain-check')->dailyAt('05:30')->withoutOverlapping();
Schedule::command('tfa:health')->everyFiveMinutes()->withoutOverlapping();

// S5: avisos de plazos y entregas (y reabre riesgos aceptados vencidos) y resumen de avisos por correo.
Schedule::command('tfa:delivery-daily')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('tfa:notices-digest')->dailyAt('08:00')->withoutOverlapping();

// S7a: reintenta el antivirus de los archivos que quedaron en revisión.
Schedule::command('tfa:files-scan')->everyFiveMinutes()->withoutOverlapping();

// S7b: la cola de trabajos (correos de avisos con reintentos) se atiende cada minuto sin un proceso aparte.
Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=50')->everyMinute()->withoutOverlapping();
// S37: la cola «ia» (verificación con IA) va aparte: cada consulta puede tardar minutos y no debe atrasar correos ni avisos.
// S51 (OPI-02): varias tareas de IA a la vez (ia_cola_trabajadores en Plataforma › Operación, de fábrica 2). Cada una tiene su
// nombre, así no se bloquean entre sí; cada minuto se lanza la que no esté trabajando.
for ($worker = 1; $worker <= Operation::workers(); $worker++) {
    Schedule::command("queue:work ia --queue=ia --name=ia-{$worker} --stop-when-empty --tries=1 --timeout=540 --max-time=50")->everyMinute()->withoutOverlapping(10)->runInBackground();
}
// S51 (OPI-02): aviso diario al superadministrador si hay trabajos atrasados más de 1 hora.
Schedule::command('tfa:operacion-revisar')->hourlyAt(20)->withoutOverlapping();
// S37: verificaciones sin avance (2 h) o sin runner (24 h) se cierran; los trabajos fallidos de las colas se borran a los 7 días.
Schedule::command('tfa:verificaciones-barrido')->everyThirtyMinutes()->withoutOverlapping();
// D-GRA-3: recoge las respuestas del modo económico y borra los lotes del proveedor. D-TAR: cada minuto, porque de eso
// depende que salga el siguiente grupo de 10 partes.
Schedule::command('tfa:ia-economica')->everyMinute()->withoutOverlapping(30);
// S49 (IAJ-02): perfiles de evaluación con IA programados (hora de Lima de cada programación).
Schedule::command('tfa:ai-schedules')->everyFiveMinutes()->withoutOverlapping();
// S49 (CAR-02): avisos de la cartera cada hora y resumen semanal los lunes a las 08:00 (Lima).
Schedule::command('tfa:cartera-avisos')->hourlyAt(10)->withoutOverlapping();
Schedule::command('tfa:cartera-semanal')->weeklyOn(1, '08:00')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:40');
// S7b: recordatorios (resumen de tareas e incidencias por vencer) y limpieza de la papelera (30 días).
Schedule::command('tfa:reminders')->dailyAt('07:45')->withoutOverlapping();
Schedule::command('tfa:trash-purge')->dailyAt('03:30')->withoutOverlapping();

// S8: foto diaria de los sprints activos (burndown) y reportes programados por correo.
Schedule::command('tfa:sprint-snapshot')->dailyAt('23:50')->withoutOverlapping();
Schedule::command('tfa:report-schedules')->dailyAt('06:00')->withoutOverlapping();

// S9: vigilancia de la plataforma (runners caídos, errores repetidos, limpieza de incidentes).
Schedule::command('tfa:platform-watch')->everyFiveMinutes()->withoutOverlapping();

// S10: vigilancia diaria del inventario de componentes contra OSV.
Schedule::command('tfa:osv-watch')->dailyAt('04:30')->withoutOverlapping();
// S40 · Fin de soporte de lenguajes y frameworks (endoflife.date).
Schedule::command('tfa:tecnologias')->dailyAt('04:50')->withoutOverlapping();
// S12: dependencias sospechosas y riesgo alto de código hecho con IA.
Schedule::command('tfa:ai-watch')->dailyAt('04:45')->withoutOverlapping();
// S14: prueba gratuita, cobros atrasados, solo lectura y borrado; comprobantes SUNAT pendientes.
Schedule::command('tfa:billing-daily')->dailyAt('06:30')->withoutOverlapping();
Schedule::command('tfa:billing-invoices')->everyFiveMinutes()->withoutOverlapping();
