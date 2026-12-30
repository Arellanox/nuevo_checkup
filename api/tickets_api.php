<?php
include "../clases/master_class.php";
require_once "../clases/token_auth.php";

$tokenVerification = new TokenVerificacion();
$tokenValido = $tokenVerification->verificar();
if (!$tokenValido) {
    // $tokenVerification->logout();
    // exit;
}

$master = new Master();

$api = $_POST['api'] ?? null;

# tabla tickets
$id_ticket = $_POST['id_ticket'] ?? null;
$turno_id = $_POST['turno_id'] ?? null;
$descuento_porcentaje = $_POST['descuento_porcentaje'] ?? null;
$descuento = $_POST['descuento'] ?? null;
$total_cargos = $_POST['total_cargos'] ?? null;
$subtotal = $_POST['subtotal'] ?? null;
$iva = $_POST['iva'] ?? null;
$total = $_POST['total'] ?? null;
$pago = $_POST['pago'] ?? null;
$referencia = $_POST['referencia'] ?? null;
$requiere_factura = $_POST['requiere_factura'] ?? null;
$razon_social = $_POST['razon_social'] ?? null;
$domicilio = $_POST['domicilio'] ?? null;
$regimen_fiscal = $_POST['regimen_fiscal'] ?? null;
$rfc = strtoupper(trim((string) ($_POST['rfc'] ?? '')));
$uso = $_POST['uso'] ?? null;
$metodo_pago = $_POST['metodo_pago'] ?? null;
$formas_pagos_ticket = $_POST['formas_pagos_ticket'] ?? null;
$conceptos = $_POST['conceptos'] ?? null;
$only_factura = !empty($_POST['only_factura']);






$params = array(
    $id_ticket,
    $turno_id,
    $descuento_porcentaje,
    $descuento,
    $total_cargos,
    $subtotal,
    $iva,
    $total,
    $pago,
    $referencia,
    $requiere_factura,
    $razon_social,
    $domicilio,
    $regimen_fiscal,
    $rfc,
    $uso,
    $metodo_pago,
    $_SESSION['id'],
    $formas_pagos_ticket,
    json_encode($conceptos)

);
# datos de factura




switch ($api) {
    case 1:
        # guardar tickets
        try {
            $paymentDetails = $only_factura
                ? null
                : validarFormasPagoParaPersistir($formas_pagos_ticket, $total);
            $billingProfile = validarPerfilFiscalReceptor(
                $rfc,
                $razon_social,
                $domicilio,
                $regimen_fiscal,
                $uso
            );
            $patientId = $billingProfile !== null
                ? obtenerPacienteIdPorTurno($master, $turno_id)
                : null;
        } catch (Exception $exception) {
            $response = $exception->getMessage();
            break;
        }

        if ($patientId !== null) {
            try {
                $statement = $master->connectDb()->prepare(
                    'SELECT ID_PACIENTE FROM pacientes WHERE ID_PACIENTE = ? LIMIT 1'
                );
                $statement->execute(array($patientId));
                if (!$statement->fetchColumn()) {
                    throw new RuntimeException('No se encontró el paciente para guardar su RFC.');
                }
            } catch (Exception $exception) {
                $response = 'No se pudo validar el paciente para guardar su RFC: ' . $exception->getMessage();
                break;
            }
        }

        if (!$only_factura) {
            try {
                $master->connectDb()->query('SELECT TICKET_ID FROM facturacion_ticket_formas_pago LIMIT 0');
            } catch (Exception $exception) {
                $response = 'Aplica la migración de facturación CFDI antes de registrar tickets facturables.';
                break;
            }
        }
        if ($billingProfile !== null) {
            try {
                $master->connectDb()->query('SELECT RFC FROM facturacion_receptores LIMIT 0');
            } catch (Exception $exception) {
                $response = 'Aplica la migración de perfiles fiscales antes de guardar un receptor.';
                break;
            }
        }

        $response = $master->insertByProcedure("sp_tickets_g", $params);
        if (is_numeric($response)) {
            if (!$only_factura) {
                try {
                    $savedTicket = $master->getByProcedure("sp_tickets_b", [$turno_id, $requiere_factura]);
                    if (!is_array($savedTicket) || empty($savedTicket[0]['ID_TICKET'])) {
                        throw new RuntimeException('El ticket se guardó, pero no se pudo recuperar para guardar sus formas de pago.');
                    }

                    $connection = $master->connectDb();
                    $statement = $connection->prepare(
                        'INSERT INTO facturacion_ticket_formas_pago (TICKET_ID, FORMAS_JSON, TOTAL, ACTUALIZADO_POR)
                         VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                            FORMAS_JSON = VALUES(FORMAS_JSON),
                            TOTAL = VALUES(TOTAL),
                            ACTUALIZADO_POR = VALUES(ACTUALIZADO_POR)'
                    );
                    $statement->execute(array(
                        (int) $savedTicket[0]['ID_TICKET'],
                        json_encode($paymentDetails),
                        round((float) $total, 2),
                        (int) $_SESSION['id']
                    ));
                } catch (Exception $exception) {
                    $master->mis->setLog($exception->getMessage(), 'tickets_api:guardar_formas_pago_cfdi');
                    $response = 'El ticket se guardó, pero no se pudieron guardar sus formas de pago para facturación: '
                        . $exception->getMessage();
                }
            }
            if ($billingProfile !== null && is_numeric($response)) {
                try {
                    $statement = $master->connectDb()->prepare(
                        'UPDATE pacientes SET RFC = ? WHERE ID_PACIENTE = ?'
                    );
                    $statement->execute(array($billingProfile['RFC'], $patientId));
                } catch (Exception $exception) {
                    $master->mis->setLog($exception->getMessage(), 'tickets_api:guardar_rfc_paciente');
                    $response = 'El ticket se guardó, pero no se pudo actualizar el RFC del paciente: '
                        . $exception->getMessage();
                }
            }
            if ($billingProfile !== null && is_numeric($response)) {
                try {
                    guardarPerfilFiscalReceptor($master, $billingProfile, $patientId, (int) $_SESSION['id']);
                } catch (Exception $exception) {
                    $master->mis->setLog($exception->getMessage(), 'tickets_api:guardar_perfil_fiscal');
                    $response = 'El ticket se guardó, pero no se pudo guardar el perfil fiscal: '
                        . $exception->getMessage();
                }
            }
        }
        break;
    case 2:
        //Recuperar datos del ticket
        $response = $master->getByProcedure("sp_tickets_b", [$turno_id, $requiere_factura]);
        if (is_array($response) && !empty($response)) {
            $turnoIds = array();
            foreach ($response as $ticketRow) {
                if (isset($ticketRow['TURNO_ID']) && (int) $ticketRow['TURNO_ID'] > 0) {
                    $turnoIds[] = (int) $ticketRow['TURNO_ID'];
                }
            }
            $turnoIds = array_values(array_unique($turnoIds));
            if ($turnoIds) {
                $placeholders = implode(',', array_fill(0, count($turnoIds), '?'));
                $statement = $master->connectDb()->prepare(
                    "SELECT tickets.TURNO_ID, cfdi.FOLIO
                     FROM facturacion_cfdi cfdi
                     INNER JOIN tickets ON tickets.ID_TICKET = cfdi.ORIGEN_ID
                     WHERE cfdi.ORIGEN_TIPO = 'ticket'
                       AND cfdi.TIPO_CFDI = 'I'
                       AND cfdi.ORIGEN_ACTIVO = 1
                       AND cfdi.ESTADO IN ('timbrado', 'cancelacion_solicitada')
                       AND tickets.TURNO_ID IN ($placeholders)
                     ORDER BY cfdi.ID_CFDI DESC"
                );
                $statement->execute($turnoIds);
                $foliosPorTurno = array();
                foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $invoiceRow) {
                    $folioTurno = (int) $invoiceRow['TURNO_ID'];
                    if (!isset($foliosPorTurno[$folioTurno])) {
                        $foliosPorTurno[$folioTurno] = $invoiceRow['FOLIO'];
                    }
                }
                foreach ($response as &$ticketRow) {
                    $ticketTurno = isset($ticketRow['TURNO_ID']) ? (int) $ticketRow['TURNO_ID'] : 0;
                    $ticketRow['FOLIO_FACTURA'] = isset($foliosPorTurno[$ticketTurno])
                        ? $foliosPorTurno[$ticketTurno]
                        : null;
                }
                unset($ticketRow);
            }
        }
        break;
    default:
        $response = "Api no definida.";
}

echo $master->returnApi($response);

function validarFormasPagoParaPersistir($formasPagos, $ticketTotal)
{
    $payments = json_decode((string) $formasPagos, true);
    if (!is_array($payments) || empty($payments)) {
        throw new InvalidArgumentException('Se requiere el desglose de formas de pago para facturar.');
    }

    $normalized = array();
    $total = 0.0;
    foreach ($payments as $payment) {
        if (!isset($payment['id_pago'], $payment['monto']) || !is_numeric($payment['id_pago']) || !is_numeric($payment['monto'])) {
            throw new InvalidArgumentException('El desglose de formas de pago tiene un formato inválido.');
        }

        $paymentId = (int) $payment['id_pago'];
        $amount = round((float) $payment['monto'], 2);
        if ($paymentId <= 0 || $amount <= 0) {
            throw new InvalidArgumentException('El desglose de formas de pago contiene un importe inválido.');
        }

        $normalized[] = array(
            'id_pago' => $paymentId,
            'monto' => number_format($amount, 2, '.', '')
        );
        $total += $amount;
    }

    if (abs(round($total, 2) - round((float) $ticketTotal, 2)) > 0.02) {
        throw new InvalidArgumentException('La suma de las formas de pago debe coincidir con el total del ticket.');
    }

    return $normalized;
}

function validarPerfilFiscalReceptor($rfc, $razonSocial, $codigoPostal, $regimenFiscal, $usoCfdi)
{
    $rfc = strtoupper(trim((string) $rfc));
    if ($rfc === '' || $rfc === 'XAXX010101000' || $rfc === 'XEXX010101000') {
        return null;
    }

    if (!preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', $rfc)) {
        throw new InvalidArgumentException('El RFC del receptor no tiene un formato válido.');
    }

    $razonSocial = trim((string) $razonSocial);
    $codigoPostal = trim((string) $codigoPostal);
    if ($razonSocial === '' || !preg_match('/^\d{5}$/', $codigoPostal)) {
        throw new InvalidArgumentException('Completa la razón social y el código postal fiscal de cinco dígitos.');
    }
    if (!is_numeric($regimenFiscal) || (int) $regimenFiscal <= 0 || !is_numeric($usoCfdi) || (int) $usoCfdi <= 0) {
        throw new InvalidArgumentException('Selecciona el régimen fiscal y el uso de CFDI del receptor.');
    }

    return array(
        'RFC' => $rfc,
        'RAZON_SOCIAL' => $razonSocial,
        'DOMICILIO_FISCAL' => $codigoPostal,
        'REGIMEN_FISCAL_ID' => (int) $regimenFiscal,
        'USO_CFDI_ID' => (int) $usoCfdi
    );
}

function obtenerPacienteIdPorTurno($master, $turnoId)
{
    if (!is_numeric($turnoId) || (int) $turnoId <= 0) {
        throw new InvalidArgumentException('El turno del paciente no es válido.');
    }

    $franquiciaId = !empty($_SESSION['franquiciario'])
        ? (isset($_SESSION['id_cliente']) ? (int) $_SESSION['id_cliente'] : null)
        : null;
    $patients = $master->getByProcedure(
        'sp_pacientes_b',
        array(null, null, null, (int) $turnoId, $franquiciaId)
    );
    if (!is_array($patients) || empty($patients[0]['ID_PACIENTE'])) {
        throw new RuntimeException('No se encontró el paciente asociado a este turno.');
    }

    return (int) $patients[0]['ID_PACIENTE'];
}

function guardarPerfilFiscalReceptor($master, array $profile, $patientId, $userId)
{
    $statement = $master->connectDb()->prepare(
        'INSERT INTO facturacion_receptores
            (RFC, ID_PACIENTE, RAZON_SOCIAL, DOMICILIO_FISCAL, REGIMEN_FISCAL_ID, USO_CFDI_ID, ACTUALIZADO_POR)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            ID_PACIENTE = VALUES(ID_PACIENTE),
            RAZON_SOCIAL = VALUES(RAZON_SOCIAL),
            DOMICILIO_FISCAL = VALUES(DOMICILIO_FISCAL),
            REGIMEN_FISCAL_ID = VALUES(REGIMEN_FISCAL_ID),
            USO_CFDI_ID = VALUES(USO_CFDI_ID),
            ACTUALIZADO_POR = VALUES(ACTUALIZADO_POR)'
    );
    $statement->execute(array(
        $profile['RFC'],
        $patientId,
        $profile['RAZON_SOCIAL'],
        $profile['DOMICILIO_FISCAL'],
        $profile['REGIMEN_FISCAL_ID'],
        $profile['USO_CFDI_ID'],
        $userId
    ));
}
