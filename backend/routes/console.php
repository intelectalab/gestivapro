<?php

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
Schedule::command('tfa:health')->everyFiveMinutes()->withoutOverlapping();

// S5: avisos de plazos y entregas (y reabre riesgos aceptados vencidos) y resumen de avisos por correo.
Schedule::command('tfa:delivery-daily')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('tfa:notices-digest')->dailyAt('08:00')->withoutOverlapping();

// S7a: reintenta el antivirus de los archivos que quedaron en revisión.
Schedule::command('tfa:files-scan')->everyFiveMinutes()->withoutOverlapping();
