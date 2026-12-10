<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Expiration automatique horaire des demandes de recherche dépassant leur date limite de validité
Schedule::command('demandes:expirer')->hourly()->withoutOverlapping();

// Dispatch chaque minute des rappels automatiques de visites physiques
Schedule::command('visits:dispatch-reminders')->everyMinute()->withoutOverlapping();
