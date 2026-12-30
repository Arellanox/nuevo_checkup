<?php

require_once __DIR__ . '/../clases/FacturamaPaymentFormResolver.php';

function assertPaymentResolverSame($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$historyRows = array(
    array(
        'FORMA_PAGO_MONTO' => json_encode(array(
            array('FORMA_PAGO' => 'Efectivo', 'MONTO' => '116.00')
        ))
    )
);
$paymentCatalog = array(
    array('ID_PAGO' => 1, 'DESCRIPCION' => 'EFECTIVO'),
    array('ID_PAGO' => 2, 'DESCRIPCION' => 'Transferencia')
);

$payments = FacturamaPaymentFormResolver::resolveHistoricalDetails($historyRows, $paymentCatalog, 116);
assertPaymentResolverSame(
    array(array('id_pago' => 1, 'monto' => '116.00')),
    $payments,
    'Recovers historical payment details by matching the payment catalog'
);

$mixedPayments = FacturamaPaymentFormResolver::summarizeTicketPayments(
    array(
        array('id_pago' => 1, 'monto' => '100.00'),
        array('id_pago' => 4, 'monto' => '550.00')
    ),
    650
);
assertPaymentResolverSame('28', $mixedPayments['forma_pago'], 'Selects the SAT payment form with the largest paid amount');
assertPaymentResolverSame(
    'Efectivo: $100.00, Tarjeta de débito: $550.00',
    $mixedPayments['observaciones'],
    'Formats the payment amounts for CFDI observations'
);
assertPaymentResolverSame(true, $mixedPayments['es_mixto'], 'Identifies tickets with different payment forms');

$tiedPayments = FacturamaPaymentFormResolver::summarizeTicketPayments(
    array(
        array('id_pago' => 1, 'monto' => '100.00'),
        array('id_pago' => 4, 'monto' => '100.00')
    ),
    200
);
assertPaymentResolverSame(
    array('01', '28'),
    $tiedPayments['formas_pago_mayor_monto'],
    'Returns every form tied for the largest amount'
);

$aggregatedPayments = FacturamaPaymentFormResolver::summarizeTicketPayments(
    array(
        array('id_pago' => 1, 'monto' => '60.00'),
        array('id_pago' => 1, 'monto' => '60.00'),
        array('id_pago' => 4, 'monto' => '100.00')
    ),
    220
);
assertPaymentResolverSame('01', $aggregatedPayments['forma_pago'], 'Aggregates repeated entries before selecting the largest form');
assertPaymentResolverSame(
    'Efectivo: $120.00, Tarjeta de débito: $100.00',
    $aggregatedPayments['observaciones'],
    'Displays the aggregated amount for repeated payment forms'
);

$failedAsExpected = false;
try {
    FacturamaPaymentFormResolver::summarizeTicketPayments(
        array(array('id_pago' => 1, 'monto' => '100.00')),
        99
    );
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'no coincide') !== false;
}
assertPaymentResolverSame(true, $failedAsExpected, 'Rejects payment breakdowns that do not match the ticket total');

$failedAsExpected = false;
try {
    FacturamaPaymentFormResolver::resolveHistoricalDetails(
        array(array('FORMA_PAGO_MONTO' => '[{"FORMA_PAGO":"Unknown","MONTO":"116.00"}]')),
        $paymentCatalog,
        116
    );
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'única') !== false;
}
assertPaymentResolverSame(true, $failedAsExpected, 'Rejects a historical payment form that cannot be identified');

$failedAsExpected = false;
try {
    FacturamaPaymentFormResolver::resolveHistoricalDetails($historyRows, $paymentCatalog, 115);
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'no coincide') !== false;
}
assertPaymentResolverSame(true, $failedAsExpected, 'Rejects historical payment details whose total differs from the ticket');

$failedAsExpected = false;
try {
    FacturamaPaymentFormResolver::resolveHistoricalDetails(array(), $paymentCatalog, 116);
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'historial de caja') !== false;
}
assertPaymentResolverSame(true, $failedAsExpected, 'Reports when the historical payment query has no rows');

$failedAsExpected = false;
try {
    FacturamaPaymentFormResolver::resolveHistoricalDetails($historyRows, array(), 116);
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'catálogo') !== false;
}
assertPaymentResolverSame(true, $failedAsExpected, 'Reports when the payment catalog is empty');

echo "Facturama payment form resolver tests passed.\n";
