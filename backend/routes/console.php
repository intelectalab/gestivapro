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
