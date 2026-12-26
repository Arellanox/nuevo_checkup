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
