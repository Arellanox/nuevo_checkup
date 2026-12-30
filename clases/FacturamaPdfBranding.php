<?php

require_once __DIR__ . '/../lib/libmergpdf/vendor/autoload.php';

use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;

class FacturamaPdfBranding
{
    public static function addBimoLogo($pdfContent)
    {
        if (!is_string($pdfContent) || substr($pdfContent, 0, 5) !== '%PDF-') {
            throw new InvalidArgumentException('Facturama no devolvió un PDF válido para agregar el logotipo.');
        }

        $logoPath = __DIR__ . '/../pdf/public/assets/logo_bimo_factura.png';
        if (!is_file($logoPath) || !is_readable($logoPath)) {
            throw new RuntimeException('No se encontró el logotipo de Bimo para el PDF de la factura.');
        }

        $pdf = new Fpdi('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        $pageCount = $pdf->setSourceFile(StreamReader::createByString($pdfContent));
        if ($pageCount < 1) {
            throw new RuntimeException('El PDF de Facturama no contiene páginas para personalizar.');
        }

        for ($pageNumber = 1; $pageNumber <= $pageCount; $pageNumber++) {
            $templateId = $pdf->importPage($pageNumber);
            $pageSize = $pdf->getTemplateSize($templateId);
            $pdf->AddPage($pageSize['orientation'], array($pageSize['width'], $pageSize['height']));
            $pdf->useTemplate($templateId);
            $pdf->Image($logoPath, 9, 6, 46, 0, 'PNG');
        }

        return $pdf->Output('', 'S');
    }
}
