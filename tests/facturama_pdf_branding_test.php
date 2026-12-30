<?php

require_once __DIR__ . '/../clases/FacturamaPdfBranding.php';

function assertPdfBranding($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$sourcePdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$sourcePdf->setPrintHeader(false);
$sourcePdf->setPrintFooter(false);
$sourcePdf->AddPage();
$sourcePdf->Write(10, 'Contenido de prueba de factura');
$sourcePdf->AddPage();
$sourcePdf->Write(10, 'Segunda página de prueba');
$sourcePdfContent = $sourcePdf->Output('', 'S');

$brandedPdfContent = FacturamaPdfBranding::addBimoLogo($sourcePdfContent);
assertPdfBranding(substr($brandedPdfContent, 0, 5) === '%PDF-', 'Returns a valid PDF document');
assertPdfBranding(
    strpos($brandedPdfContent, '/Subtype /Image') !== false,
    'Embeds the Bimo logo as an image in the PDF'
);

$brandedPdf = new \setasign\Fpdi\Tcpdf\Fpdi();
$pageCount = $brandedPdf->setSourceFile(
    \setasign\Fpdi\PdfParser\StreamReader::createByString($brandedPdfContent)
);
assertPdfBranding($pageCount === 2, 'Preserves all pages when branding the PDF');

echo "Facturama PDF branding tests passed.\n";
