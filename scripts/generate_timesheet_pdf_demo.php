<?php

/**
 * Genera PDFs de demostración (datos ficticios) del registro horario simplificado.
 * Uso: php scripts/generate_timesheet_pdf_demo.php
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Workforce\PunchTimesheetPdf;

$outDir = __DIR__.'/../docs/workforce/export-demo';
if (! is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

$metaBase = [
    'company' => 'Fintrax Demo SL',
    'company_cif' => 'B12345678',
    'store' => 'Establecimiento Centro',
    'employee' => 'Ana Ejemplo García',
    'dni' => '12345678Z',
    'social_security' => '281234567890',
    'period' => '01/11/2026 – 30/11/2026',
    'issued_at' => '16/11/2026 18:00',
];

// 1) Jornada normal confirmada
$normal = new PunchTimesheetPdf($metaBase, [
    [
        'date' => '2026-11-03',
        'date_label' => '03/11/2026',
        'intervals' => [['entrada' => '09:00', 'salida' => '17:00']],
        'break_label' => '30 min',
        'day_total_seconds' => 7.5 * 3600,
        'day_total_label' => '7:30',
        'provisional' => false,
    ],
    [
        'date' => '2026-11-04',
        'date_label' => '04/11/2026',
        'intervals' => [['entrada' => '09:05', 'salida' => '17:02']],
        'break_label' => '30 min',
        'day_total_seconds' => 7 * 3600 + 27 * 60,
        'day_total_label' => '7:27',
        'provisional' => false,
    ],
    [
        'date' => '2026-11-05',
        'date_label' => '05/11/2026',
        'intervals' => [['entrada' => '09:00', 'salida' => '17:00']],
        'break_label' => '30 min',
        'day_total_seconds' => 7.5 * 3600,
        'day_total_label' => '7:30',
        'provisional' => false,
    ],
], false);
$normal->render();
file_put_contents($outDir.'/registro_horario_jornada_normal.pdf', $normal->Output('S'));

// 2) Jornada partida + nocturna
$split = new PunchTimesheetPdf(array_merge($metaBase, [
    'employee' => 'Bruno Ficticio López',
    'dni' => '87654321X',
    'social_security' => '289876543210',
    'period' => '09/11/2026 – 15/11/2026',
]), [
    [
        'date' => '2026-11-10',
        'date_label' => '10/11/2026',
        'intervals' => [
            ['entrada' => '10:00', 'salida' => '14:00'],
            ['entrada' => '15:30', 'salida' => '19:30'],
        ],
        'break_label' => '90 min',
        'day_total_seconds' => 8 * 3600,
        'day_total_label' => '8:00',
        'provisional' => false,
    ],
    [
        'date' => '2026-11-11',
        'date_label' => '11/11/2026',
        'intervals' => [
            ['entrada' => '22:00', 'salida' => '02:00'],
        ],
        'break_label' => '—',
        'day_total_seconds' => 4 * 3600,
        'day_total_label' => '4:00',
        'provisional' => false,
    ],
], false);
$split->render();
file_put_contents($outDir.'/registro_horario_jornada_partida_nocturna.pdf', $split->Output('S'));

// 3) Provisional (faltan CIF / datos personales + jornada pendiente)
$provisional = new PunchTimesheetPdf([
    'company' => 'Fintrax Demo SL',
    'company_cif' => 'No informado',
    'store' => 'Establecimiento Centro',
    'employee' => 'Carla SinDatos Demo',
    'dni' => 'No informado',
    'social_security' => 'No informado',
    'period' => '09/11/2026 – 15/11/2026',
    'issued_at' => '16/11/2026 18:00',
], [
    [
        'date' => '2026-11-10',
        'date_label' => '10/11/2026',
        'intervals' => [['entrada' => '09:00', 'salida' => '17:00']],
        'break_label' => '30 min',
        'day_total_seconds' => 7.5 * 3600,
        'day_total_label' => '7:30',
        'provisional' => false,
    ],
    [
        'date' => '2026-11-12',
        'date_label' => '12/11/2026',
        'intervals' => [['entrada' => '09:10', 'salida' => '—']],
        'break_label' => '—',
        'day_total_seconds' => null,
        'day_total_label' => 'Pendiente',
        'provisional' => true,
    ],
], true);
$provisional->render();
file_put_contents($outDir.'/registro_horario_PROVISIONAL.pdf', $provisional->Output('S'));

echo "PDFs generados en {$outDir}\n";
