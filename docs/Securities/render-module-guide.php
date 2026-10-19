---
agent: devin-local
session: zealous-grade
created: 2026-10-05T07:23:56Z
---
<?php

// Render the module removal/reinstall guide HTML to PDF via dompdf.
// Usage: php render-module-guide.php

require 'C:/xampp/htdocs/pay/vendor/autoload.php';

$app = require 'C:/xampp/htdocs/pay/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$html = file_get_contents(__DIR__.'/module-management-guide.html');
$out = 'C:/xampp/htdocs/pay/docs/Module-Management-Guide.pdf';

\Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
    ->setPaper('a4', 'portrait')
    ->save($out);

echo "Wrote {$out} (" . round(filesize($out) / 1024) . " KB)\n";
