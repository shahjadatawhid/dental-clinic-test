<?php

use App\Enums\RoleName;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Models\User;
use Database\Seeders\PatientAlertSeeder;

it('puts medical alerts on demo patients once, a pregnancy only on a woman, and one resolved', function () {
    $this->artisan('app:sync-permissions');
    User::factory()->withRole(RoleName::Doctor)->create();
    Patient::factory()->count(20)->create(['gender' => 'male']);
    $woman = Patient::factory()->create(['gender' => 'female', 'date_of_birth' => today()->subYears(30)]);

    $this->seed(PatientAlertSeeder::class);
    $this->seed(PatientAlertSeeder::class);

    expect(PatientAlert::query()->count())->toBe(14)
        ->and(PatientAlert::query()->whereNull('resolved_at')->count())->toBe(13)
        ->and(PatientAlert::query()->where('type', 'pregnancy')->sole()->patient_id)->toBe($woman->id)
        ->and(PatientAlert::query()->where('type', 'pregnancy')->sole()->resolve_reason)->toBe('Baby born; no longer pregnant')
        ->and(PatientAlert::query()->where('severity', 'high')->count())->toBeGreaterThan(3);
});
