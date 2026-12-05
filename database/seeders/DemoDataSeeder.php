<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Fictional clinic data so every screen can be tried end to end:
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * Each module adds its own seeder here as it is built, in dependency order, e.g.
 *   M02 StaffSeeder (doctors, rooms, chairs, working hours)
 *   M03 PatientSeeder (2,000+ patients, families sharing phones; DEMO_PATIENTS)
 *   M04 AppointmentSeeder (two weeks back and ahead)
 *
 * Rules: fictional data only (factories + fake_bd()->name() etc.), safe to run twice,
 * never in production.
 */
class DemoDataSeeder extends Seeder
{
    use GuardsAgainstProduction;

    public function run(): void
    {
        $this->refuseInProduction();

        $this->call([
            StaffSeeder::class,          // M02-06
            PatientSeeder::class,        // M03-07
            ProcedureSeeder::class,      // M05-01 (fictional prices until the clinic's list, P0-04)
            MedicineSeeder::class,       // M06-01 (generic names only)
            InventorySeeder::class,      // M12-01 (generic supplies, no stock yet)
            AppointmentSeeder::class,    // M04 (needs StaffSeeder + PatientSeeder)
            PatientAlertSeeder::class,   // M05: medical alerts, some on patients booked for today and soon
            VisitSeeder::class,          // M05-05 (after appointments + procedures)
            DemoActivitySeeder::class,   // M07–M12, M10: two months of bills, payments, dues, lab, stock, costs, settlements
            DemoClosingSeeder::class,    // M09: past days counted and closed with a ৳2,000 float; yesterday and today open
        ]);
    }
}
