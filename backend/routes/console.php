<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// S3: lee lo nuevo de GitHub de cada repositorio conectado (en local: php artisan schedule:work).
Schedule::command('tfa:sync-repos')->everyFiveMinutes()->withoutOverlapping();
