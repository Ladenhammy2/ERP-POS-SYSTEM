<?php

// One-shot renderer: docs/repair-security-hardening-report.html -> .pdf
require __DIR__ . '/../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$html = file_get_contents(__DIR__ . '/repair-security-hardening-report.html');

$options = new Options();
$options->set('defaultFont', 'DejaVu Sans');
$options->set('isRemoteEnabled', false);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$out = __DIR__ . '/Repair-Security-Hardening-Report.pdf';
file_put_contents($out, $dompdf->output());

echo 'Written: ' . $out . ' (' . number_format(filesize($out)) . " bytes)\n";
