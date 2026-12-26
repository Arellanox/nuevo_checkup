<?php

class FacturamaPaymentFormResolver
{
    public static function resolveHistoricalDetails(array $historyRows, array $paymentCatalog, $ticketTotal)
    {
        if (empty($historyRows)) {
            throw new RuntimeException('El historial de caja no devolvió pagos para este ticket.');
        }
        if (empty($paymentCatalog)) {
            throw new RuntimeException('El catálogo no devolvió formas de pago para identificar el pago histórico.');
        }

        $historicalPayments = null;
        foreach ($historyRows as $row) {
            if (!isset($row['FORMA_PAGO_MONTO'])) {
                throw new RuntimeException('El historial de caja no contiene el desglose de formas de pago.');
            }

            $payments = is_array($row['FORMA_PAGO_MONTO'])
                ? $row['FORMA_PAGO_MONTO']
                : json_decode((string) $row['FORMA_PAGO_MONTO'], true);
            if (!is_array($payments) || empty($payments)) {
                throw new RuntimeException('El historial de caja contiene un desglose de pagos inválido.');
            }

            if ($historicalPayments !== null && $historicalPayments !== $payments) {
                throw new RuntimeException('El historial de caja devolvió varios desgloses distintos para el ticket.');
            }
            $historicalPayments = $payments;
        }

        $normalized = array();
        $total = 0.0;
        foreach ($historicalPayments as $payment) {
            if (
                !isset($payment['FORMA_PAGO'], $payment['MONTO']) ||
                !is_numeric($payment['MONTO']) ||
                (float) $payment['MONTO'] <= 0
            ) {
                throw new RuntimeException('El desglose histórico contiene una forma de pago o importe inválido.');
            }

            $description = trim((string) $payment['FORMA_PAGO']);
            $paymentId = self::findPaymentId($description, $paymentCatalog);
            $amount = round((float) $payment['MONTO'], 2);

            $normalized[] = array(
                'id_pago' => $paymentId,
                'monto' => number_format($amount, 2, '.', '')
            );
            $total += $amount;
        }

        if (abs(round($total, 2) - round((float) $ticketTotal, 2)) > 0.02) {
            throw new RuntimeException('El total del historial de pagos no coincide con el total del ticket.');
        }

        return $normalized;
    }

    private static function findPaymentId($description, array $paymentCatalog)
    {
        $matches = array();
        foreach ($paymentCatalog as $paymentType) {
            if (
                isset($paymentType['ID_PAGO'], $paymentType['DESCRIPCION']) &&
                is_numeric($paymentType['ID_PAGO']) &&
                strcasecmp(trim((string) $paymentType['DESCRIPCION']), $description) === 0
            ) {
                $matches[] = (int) $paymentType['ID_PAGO'];
            }
        }

        $matches = array_unique($matches);
        if (count($matches) !== 1) {
            throw new RuntimeException('No se pudo identificar de forma única la forma de pago histórica: ' . $description);
        }

        return reset($matches);
    }
}
