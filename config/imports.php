<?php

/*
 * Data import (M14): the importers on offer and the limits that keep an upload safe.
 */
return [
    // Importer classes (App\Imports\Importer), in the order they appear on the import page.
    'importers' => [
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
