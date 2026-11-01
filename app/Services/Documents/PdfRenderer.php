<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

final class PdfRenderer
{
    public function render(string $view, array $data): string
    {
        $fontCache = storage_path('framework/cache/pdf-fonts');
        File::ensureDirectoryExists($fontCache);

        $options = new Options;
        $options->setFontDir($fontCache);
        $options->setFontCache($fontCache);
        $options->setTempDir(sys_get_temp_dir());
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols([]);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view($view, $data)->render(), 'UTF-8');
        $pdf->setPaper('a4');
        $pdf->render();

        return $pdf->output();
    }
}
