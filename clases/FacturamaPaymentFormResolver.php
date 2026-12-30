<?php

class FacturamaPaymentFormResolver
{
    public static function getSupportedCfdiPaymentForms()
    {
        return array(
            '01' => 'Efectivo',
            '02' => 'Cheque nominativo',
            '03' => 'Transferencia electrónica de fondos',
            '04' => 'Tarjeta de crédito',
            '28' => 'Tarjeta de débito'
        );
    }

    public static function getInternalPaymentFormMapping()
    {
        return array(
            '1' => '01',
            '2' => '03',
            '3' => '04',
            '4' => '28',
            '5' => '02'
        );
    }

    public static function summarizeTicketPayments(array $payments, $ticketTotal)
    {
        $internalMapping = self::getInternalPaymentFormMapping();
        $satForms = self::getSupportedCfdiPaymentForms();
        $amountsByPaymentId = array();
        $total = 0.0;

        foreach ($payments as $payment) {
            if (
                !is_array($payment) ||
                !isset($payment['id_pago'], $payment['monto']) ||
                !is_numeric($payment['monto'])
            ) {
                throw new RuntimeException('El desglose de formas de pago tiene un formato inválido.');
            }

            $paymentId = (string) $payment['id_pago'];
            $amount = round((float) $payment['monto'], 2);
            if (!isset($internalMapping[$paymentId])) {
                throw new RuntimeException('Una forma de pago no tiene mapeo SAT aprobado o corresponde a cortesía.');
            }
            if ($amount <= 0) {
                throw new RuntimeException('El desglose de formas de pago contiene un importe inválido.');
            }

            if (!isset($amountsByPaymentId[$paymentId])) {
                $amountsByPaymentId[$paymentId] = 0.0;
            }
            $amountsByPaymentId[$paymentId] += $amount;
            $total += $amount;
        }

        if (empty($amountsByPaymentId)) {
            throw new RuntimeException('El desglose de formas de pago del ticket está incompleto.');
        }
        if (abs(round($total, 2) - round((float) $ticketTotal, 2)) > 0.02) {
            throw new RuntimeException('La suma de las formas de pago no coincide con el total del ticket.');
        }

        $maximumAmount = max($amountsByPaymentId);
        $formsWithMaximumAmount = array();
        $observations = array();
        foreach ($amountsByPaymentId as $paymentId => $amount) {
            $satCode = $internalMapping[$paymentId];
            if (round($amount, 2) === round($maximumAmount, 2)) {
                $formsWithMaximumAmount[] = $satCode;
            }
            $observations[] = $satForms[$satCode] . ': $' . number_format($amount, 2, '.', ',');
        }

        return array(
            'forma_pago' => reset($formsWithMaximumAmount),
            'observaciones' => implode(', ', $observations),
            'es_mixto' => count($amountsByPaymentId) > 1,
            'formas_pago_mayor_monto' => $formsWithMaximumAmount
        );
    }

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
