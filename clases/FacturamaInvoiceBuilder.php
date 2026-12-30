<?php

class FacturamaInvoiceBuilder
{
    public function buildIncome(array $ticket, array $charges, $regimeCode, $paymentMethod, $paymentForm, $folio, $date, $expeditionPlace)
    {
        if ($paymentMethod !== 'PUE' && $paymentMethod !== 'PPD') {
            throw new InvalidArgumentException('El método de pago del CFDI debe ser PUE o PPD.');
        }

        if ($paymentMethod === 'PPD' && $paymentForm !== '99') {
            throw new InvalidArgumentException('Las facturas PPD deben usar forma de pago 99.');
        }

        if (!preg_match('/^\d{5}$/', (string) $expeditionPlace)) {
            throw new InvalidArgumentException('El código postal de expedición debe tener cinco dígitos.');
        }

        if (!$folio || !$date) {
            throw new InvalidArgumentException('El folio y la fecha son obligatorios para emitir el CFDI.');
        }

        $receiver = $this->buildReceiver($ticket, $regimeCode, $expeditionPlace);

        $items = array();
        $subtotal = 0.0;
        $taxTotal = 0.0;
        $grandTotal = 0.0;

        foreach ($charges as $charge) {
            $quantity = (float) ($charge['CANTIDAD'] ?? 0);
            $lineSubtotal = round((float) ($charge['SUBTOTAL'] ?? 0), 2);
            $lineTax = round((float) ($charge['MONTO_IVA'] ?? 0), 2);
            $lineTotal = round((float) ($charge['TOTAL'] ?? 0), 2);
            $productCode = trim((string) ($charge['CODIGO'] ?? ''));
            $description = trim((string) ($charge['DESCRIPCION'] ?? ''));

            if ($quantity <= 0 || $lineSubtotal < 0 || $lineTax < 0 || $productCode === '' || $description === '') {
                throw new InvalidArgumentException('Un concepto no tiene cantidad, importe o clave SAT válida.');
            }

            if (abs($lineTax - round($lineSubtotal * 0.16, 2)) > 0.02) {
                throw new InvalidArgumentException('El IVA de un concepto no coincide con la tasa validada del 16%.');
            }

            if (abs($lineTotal - round($lineSubtotal + $lineTax, 2)) > 0.02) {
                throw new InvalidArgumentException('El total de un concepto no coincide con subtotal más IVA.');
            }

            $items[] = array(
                'ProductCode' => $productCode,
                'IdentificationNumber' => (string) ($charge['SERVICIO_ID'] ?? ''),
                'Description' => $description,
                'Unit' => 'Unidad de servicio',
                'UnitCode' => 'E48',
                'UnitPrice' => round($lineSubtotal / $quantity, 6),
                'Quantity' => $quantity,
                'Subtotal' => $lineSubtotal,
                'TaxObject' => '02',
                'Taxes' => array(
                    array(
                        'Total' => $lineTax,
                        'Name' => 'IVA',
                        'Base' => $lineSubtotal,
                        'Rate' => 0.16,
                        'IsRetention' => false
                    )
                ),
                'Total' => $lineTotal
            );

            $subtotal += $lineSubtotal;
            $taxTotal += $lineTax;
            $grandTotal += $lineTotal;
        }

        if (count($items) === 0) {
            throw new InvalidArgumentException('No hay conceptos facturables en el ticket.');
        }

        $expectedSubtotal = round((float) ($ticket['SUBTOTAL'] ?? -1), 2);
        $expectedTax = round((float) ($ticket['IVA'] ?? -1), 2);
        $expectedTotal = round((float) ($ticket['TOTAL'] ?? -1), 2);

        if (
            abs(round($subtotal, 2) - $expectedSubtotal) > 0.02 ||
            abs(round($taxTotal, 2) - $expectedTax) > 0.02 ||
            abs(round($grandTotal, 2) - $expectedTotal) > 0.02
        ) {
            throw new InvalidArgumentException('Los cargos no coinciden con los totales guardados en el ticket.');
        }

        $invoice = array(
            'NameId' => 1,
            'Currency' => 'MXN',
            'Folio' => (string) $folio,
            'CfdiType' => 'I',
            'PaymentForm' => $paymentForm,
            'PaymentMethod' => $paymentMethod,
            'OrderNumber' => (string) ($ticket['ID_TICKET'] ?? ''),
            'ExpeditionPlace' => (string) $expeditionPlace,
            'Date' => $date,
            'Exportation' => '01',
            'Receiver' => $receiver,
            'Items' => $items
        );

        return $this->withGlobalInformation($invoice, $date);
    }

    public function buildReceiver(array $ticket, $regimeCode, $expeditionPlace)
    {
        $receiverRfc = strtoupper(trim((string) ($ticket['RFC'] ?? '')));
        if ($receiverRfc === '' || $receiverRfc === 'XAXX010101000') {
            $receiver = array(
                'Rfc' => 'XAXX010101000',
                'CfdiUse' => 'S01',
                'Name' => 'PUBLICO EN GENERAL',
                'FiscalRegime' => '616',
                'TaxZipCode' => (string) $expeditionPlace
            );
        } elseif ($receiverRfc === 'XEXX010101000') {
            $receiver = array(
                'Rfc' => 'XEXX010101000',
                'CfdiUse' => 'S01',
                'Name' => trim((string) ($ticket['RAZON_SOCIAL'] ?? ''))
                    ?: trim((string) ($ticket['NOMBRE_COMPLETO'] ?? 'CLIENTE EXTRANJERO')),
                'FiscalRegime' => '616',
                'TaxZipCode' => (string) $expeditionPlace
            );
        } else {
            $receiver = array(
                'Rfc' => $receiverRfc,
                'CfdiUse' => trim((string) ($ticket['USO_CFDI'] ?? '')),
                'Name' => trim((string) ($ticket['RAZON_SOCIAL'] ?? '')),
                'FiscalRegime' => trim((string) $regimeCode),
                'TaxZipCode' => trim((string) ($ticket['DOMICILIO_FISCAL'] ?? ''))
            );
        }

        foreach ($receiver as $field => $value) {
            if ($value === '') {
                throw new InvalidArgumentException('Falta el dato fiscal del receptor: ' . $field . '.');
            }
        }

        if (!preg_match('/^\d{5}$/', $receiver['TaxZipCode'])) {
            throw new InvalidArgumentException('El código postal fiscal del receptor debe tener cinco dígitos.');
        }

        return $receiver;
    }

    public function withGlobalInformation(array $invoice, $date)
    {
        if (
            !isset($invoice['Receiver']['Rfc'], $invoice['Receiver']['Name']) ||
            $invoice['Receiver']['Rfc'] !== 'XAXX010101000' ||
            $invoice['Receiver']['Name'] !== 'PUBLICO EN GENERAL'
        ) {
            unset($invoice['GlobalInformation']);
            return $invoice;
        }

        try {
            $invoiceDate = new DateTime($date);
        } catch (Exception $exception) {
            throw new InvalidArgumentException('La fecha del CFDI no es válida para los datos globales.');
        }

        $invoice['GlobalInformation'] = array(
            'Periodicity' => '01',
            'Months' => $invoiceDate->format('m'),
            'Year' => $invoiceDate->format('Y')
        );

        return $invoice;
    }
}
