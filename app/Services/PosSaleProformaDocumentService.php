<?php

namespace App\Services;

use App\Models\PosSaleProforma;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Validation\ValidationException;

final class PosSaleProformaDocumentService
{
    private const FORMATS = ['a4', '80mm', '58mm'];

    public function preview(PosSaleProforma $proforma, string $format): string
    {
        $this->assertFormat($format);

        return view('pos.proformas.'.$format, ['proforma' => $proforma, 'interactive' => false])->render();
    }

    public function pdf(PosSaleProforma $proforma, string $format): string
    {
        $this->assertFormat($format);
        $paper = match ($format) {
            'a4' => 'a4',
            '80mm' => [0, 0, 226.77, 841.89],
            '58mm' => [0, 0, 164.41, 841.89],
        };

        return Pdf::loadView('pos.proformas.'.$format, ['proforma' => $proforma, 'interactive' => false])
            ->setPaper($paper, 'portrait')
            ->setOptions([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
                'defaultFont' => 'DejaVu Sans',
                'defaultMediaType' => 'print',
            ])
            ->output();
    }

    private function assertFormat(string $format): void
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw ValidationException::withMessages(['format' => ['Selecciona A4, 80 mm o 58 mm.']]);
        }
    }
}
