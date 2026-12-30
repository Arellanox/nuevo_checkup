<?php

require_once __DIR__ . '/../clases/FacturamaInvoiceBuilder.php';

function assertBuilderSame($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$ticket = array(
    'ID_TICKET' => 28,
    'RFC' => 'URE180429TM6',
    'USO_CFDI' => 'G03',
    'RAZON_SOCIAL' => 'UNIVERSIDAD ROBOTICA ESPAÑOLA',
    'DOMICILIO_FISCAL' => '86991',
    'SUBTOTAL' => 100,
    'IVA' => 16,
    'TOTAL' => 116
);
$charges = array(
    array(
        'SERVICIO_ID' => 3,
        'PAQUETE_ID' => null,
        'CANTIDAD' => 2,
        'SUBTOTAL' => 100,
        'MONTO_IVA' => 16,
        'TOTAL' => 116,
        'DESCRIPCION' => 'Estudio de laboratorio',
        'ES_PRODUCTO' => 0,
        'CODIGO' => '85121800'
    )
);
$builder = new FacturamaInvoiceBuilder();
$invoice = $builder->buildIncome($ticket, $charges, '601', 'PUE', '03', 'folio-1', '2026-12-11T12:00:00', '86991');

assertBuilderSame('I', $invoice['CfdiType'], 'Creates an income CFDI');
assertBuilderSame('PUE', $invoice['PaymentMethod'], 'Uses the requested payment method');
assertBuilderSame('03', $invoice['PaymentForm'], 'Uses the selected SAT payment form');
assertBuilderSame('E48', $invoice['Items'][0]['UnitCode'], 'Uses the approved unit for clinical services');
assertBuilderSame(50.0, $invoice['Items'][0]['UnitPrice'], 'Derives the unit price from subtotal and quantity');
assertBuilderSame('601', $invoice['Receiver']['FiscalRegime'], 'Uses the resolved SAT fiscal regime');

$correctedReceiver = $builder->buildReceiver(array(
    'RFC' => 'ABC010203AB1',
    'USO_CFDI' => 'G03',
    'RAZON_SOCIAL' => 'RECEPTOR CORREGIDO',
    'DOMICILIO_FISCAL' => '12345'
), '603', '86991');
assertBuilderSame('ABC010203AB1', $correctedReceiver['Rfc'], 'Uses the receiver data corrected in the pre-stamp form');
assertBuilderSame('RECEPTOR CORREGIDO', $correctedReceiver['Name'], 'Uses the corrected receiver legal name');
assertBuilderSame('603', $correctedReceiver['FiscalRegime'], 'Uses the corrected receiver regime');

$publicGeneralTicket = array(
    'ID_TICKET' => 29,
    'SUBTOTAL' => 100,
    'IVA' => 16,
    'TOTAL' => 116
);
$publicGeneralInvoice = $builder->buildIncome(
    $publicGeneralTicket,
    $charges,
    '616',
    'PUE',
    '03',
    'folio-publico',
    '2026-12-11T12:00:00',
    '86991'
);
assertBuilderSame('XAXX010101000', $publicGeneralInvoice['Receiver']['Rfc'], 'Uses the SAT generic RFC when recipient data is absent');
assertBuilderSame('PUBLICO EN GENERAL', $publicGeneralInvoice['Receiver']['Name'], 'Uses the public general receiver name');
assertBuilderSame('S01', $publicGeneralInvoice['Receiver']['CfdiUse'], 'Uses the public general CFDI use');
assertBuilderSame('616', $publicGeneralInvoice['Receiver']['FiscalRegime'], 'Uses the public general regime');
assertBuilderSame('86991', $publicGeneralInvoice['Receiver']['TaxZipCode'], 'Uses the issuer postal code for public general');
assertBuilderSame(
    array('Periodicity' => '01', 'Months' => '12', 'Year' => '2026'),
    $publicGeneralInvoice['GlobalInformation'],
    'Adds daily global information based on the CFDI date'
);
$legacyPublicInvoice = $publicGeneralInvoice;
unset($legacyPublicInvoice['GlobalInformation']);
$updatedPublicInvoice = $builder->withGlobalInformation($legacyPublicInvoice, '2026-12-11 12:00:00');
assertBuilderSame(
    $publicGeneralInvoice['GlobalInformation'],
    $updatedPublicInvoice['GlobalInformation'],
    'Adds global information to a previously saved public general payload'
);
$correctedReceiverInvoice = $publicGeneralInvoice;
$correctedReceiverInvoice['Receiver'] = $correctedReceiver;
$correctedReceiverInvoice = $builder->withGlobalInformation($correctedReceiverInvoice, '2026-12-11 12:00:00');
assertBuilderSame(false, isset($correctedReceiverInvoice['GlobalInformation']), 'Removes global data when a failed public invoice is retried for a corrected receiver');

$foreignGeneralTicket = array(
    'ID_TICKET' => 30,
    'RFC' => 'XEXX010101000',
    'NOMBRE_COMPLETO' => 'FOREIGN CUSTOMER',
    'SUBTOTAL' => 100,
    'IVA' => 16,
    'TOTAL' => 116
);
$foreignGeneralInvoice = $builder->buildIncome(
    $foreignGeneralTicket,
    $charges,
    '616',
    'PUE',
    '03',
    'folio-foreign',
    '2026-12-11T12:00:00',
    '86991'
);
assertBuilderSame('XEXX010101000', $foreignGeneralInvoice['Receiver']['Rfc'], 'Uses the foreign generic RFC when selected');
assertBuilderSame('FOREIGN CUSTOMER', $foreignGeneralInvoice['Receiver']['Name'], 'Uses the patient name for the foreign generic receiver');
assertBuilderSame('S01', $foreignGeneralInvoice['Receiver']['CfdiUse'], 'Uses the generic CFDI use for the foreign receiver');
assertBuilderSame('616', $foreignGeneralInvoice['Receiver']['FiscalRegime'], 'Uses the generic regime for the foreign receiver');
assertBuilderSame(false, isset($foreignGeneralInvoice['GlobalInformation']), 'Does not add global information for foreign generic receivers');

$ppdInvoice = $builder->buildIncome($ticket, $charges, '601', 'PPD', '99', 'folio-2', '2026-12-11T12:00:00', '86991');
assertBuilderSame('99', $ppdInvoice['PaymentForm'], 'Uses SAT form 99 for PPD');

$failedAsExpected = false;
try {
    $builder->buildIncome($ticket, $charges, '601', 'PPD', '03', 'folio-3', '2026-12-11T12:00:00', '86991');
} catch (InvalidArgumentException $exception) {
    $failedAsExpected = true;
}
assertBuilderSame(true, $failedAsExpected, 'Rejects non-99 payment forms for PPD');

$packageCharge = $charges[0];
$packageCharge['PAQUETE_ID'] = 7;
$packageInvoice = $builder->buildIncome(
    $ticket,
    array($packageCharge),
    '601',
    'PUE',
    '03',
    'folio-4',
    '2026-12-11T12:00:00',
    '86991'
);
assertBuilderSame('E48', $packageInvoice['Items'][0]['UnitCode'], 'Treats package-backed service charges as service units');

$unmappedCharge = $packageCharge;
$unmappedCharge['CODIGO'] = '';
$failedAsExpected = false;
try {
    $builder->buildIncome($ticket, array($unmappedCharge), '601', 'PUE', '03', 'folio-5', '2026-12-11T12:00:00', '86991');
} catch (InvalidArgumentException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'clave SAT') !== false;
}
assertBuilderSame(true, $failedAsExpected, 'Rejects package-backed charges without an SAT product code');

$productCharge = $charges[0];
$productCharge['ES_PRODUCTO'] = 1;
$productFlaggedServiceInvoice = $builder->buildIncome(
    $ticket,
    array($productCharge),
    '601',
    'PUE',
    '03',
    'folio-6',
    '2026-12-11T12:00:00',
    '86991'
);
assertBuilderSame('E48', $productFlaggedServiceInvoice['Items'][0]['UnitCode'], 'Treats product-flagged clinical charges as service units');

$badTicket = $ticket;
$badTicket['TOTAL'] = 115;
$failedAsExpected = false;
try {
    $builder->buildIncome($badTicket, $charges, '601', 'PUE', '03', 'folio-7', '2026-12-11T12:00:00', '86991');
} catch (InvalidArgumentException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'totales guardados') !== false;
}
assertBuilderSame(true, $failedAsExpected, 'Rejects totals that do not match the ticket');

echo "FacturamaInvoiceBuilder tests passed.\n";
