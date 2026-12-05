<?php

use App\Imports\Importers\DoctorImporter;
use App\Imports\Importers\ExpenseHistoryImporter;
use App\Imports\Importers\IncomeHistoryImporter;
use App\Imports\Importers\LabImporter;
use App\Imports\Importers\MedicineImporter;
use App\Imports\Importers\OpeningBalanceImporter;
use App\Imports\Importers\PatientImporter;
use App\Imports\Importers\PayeeImporter;
use App\Imports\Importers\ProcedureImporter;
use App\Imports\Importers\StaffImporter;
use App\Imports\Importers\StockItemImporter;

/*
 * Data import (M14): the importers on offer and the limits that keep an upload safe.
 */
return [
    // Importer classes (App\Imports\Importer), in the order they appear on the import page.
    'importers' => [
        PatientImporter::class,
        DoctorImporter::class,
        StaffImporter::class,
        ProcedureImporter::class,
        MedicineImporter::class,
        LabImporter::class,
        PayeeImporter::class,
        StockItemImporter::class,
        OpeningBalanceImporter::class,
        IncomeHistoryImporter::class,
        ExpenseHistoryImporter::class,
    ],

    // Largest upload, in kilobytes.
    'max_file_kb' => 12288,

    // Most data rows read from one file.
    'max_rows' => 50000,

    // Rows saved per transaction when an import runs.
    'chunk' => 200,

    // Days before uploaded files and error files are removed (counts and mappings stay).
    'keep_files_days' => 30,

    // Private disk the uploads and error files go to.
    'disk' => 'local',
];
