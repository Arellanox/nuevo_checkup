<?php

require_once "../clases/master_class.php";
require_once "../clases/token_auth.php";
require_once "../clases/FacturamaClient.php";
require_once "../clases/FacturamaInvoiceBuilder.php";
require_once "../clases/FacturamaPaymentFormResolver.php";

$tokenVerification = new TokenVerificacion();
if (!$tokenVerification->verificar()) {
    $tokenVerification->logout();
    exit;
}

$master = new Master();
$api = isset($_POST['api']) ? $_POST['api'] : null;
$response = array();

try {
    switch ($api) {
        case 1:
            $turnoId = isset($_POST['turno_id']) ? (int) $_POST['turno_id'] : 0;
            if ($turnoId <= 0) {
                throw new InvalidArgumentException('El turno es obligatorio.');
            }
            $receiverOverride = array_key_exists('receptor_rfc', $_POST)
                ? resolverReceptorCfdi($master, $_POST)
                : null;
            $response = emitirCfdiTicket($master, $turnoId, $receiverOverride);
            break;

        case 2:
            $turnoId = isset($_POST['turno_id']) ? (int) $_POST['turno_id'] : 0;
            if ($turnoId <= 0) {
                throw new InvalidArgumentException('El turno es obligatorio.');
            }
            validarAccesoTurno($master, $turnoId);
            $tickets = $master->getByProcedure('sp_tickets_b', array($turnoId, null));
            if (!is_array($tickets) || empty($tickets[0]['ID_TICKET'])) {
                throw new RuntimeException('No se encontró el ticket facturable solicitado.');
            }
            $statement = $master->connectDb()->prepare(
                "SELECT ID_CFDI, ORIGEN_ID, TIPO_CFDI, UUID, FOLIO, ESTADO, TOTAL, OBSERVACIONES_PAGO, ERROR_TEXTO, FECHA_REGISTRO
                 FROM facturacion_cfdi
                 WHERE ORIGEN_TIPO = 'ticket' AND ORIGEN_ID = ?
                 ORDER BY ID_CFDI DESC"
            );
            $statement->execute(array((int) $tickets[0]['ID_TICKET']));
            $response = $statement->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 3:
            $documentId = isset($_POST['documento_id']) ? (int) $_POST['documento_id'] : 0;
            $format = isset($_POST['formato']) ? strtolower(trim($_POST['formato'])) : '';
            $document = obtenerDocumento($master, $documentId);
            if ($document['ESTADO'] !== 'timbrado' && $document['ESTADO'] !== 'cancelacion_solicitada') {
                throw new RuntimeException('Solo se pueden descargar CFDI que fueron timbrados.');
            }

            $client = new FacturamaClient();
            $file = $client->downloadCfdi($document['FACTURAMA_ID'], $format);
            if ($format === 'pdf') {
                require_once "../clases/FacturamaPdfBranding.php";
                $file = FacturamaPdfBranding::addBimoLogo($file);
            }
            $contentType = $format === 'pdf' ? 'application/pdf' : ($format === 'xml' ? 'application/xml' : 'text/html');
            $filename = nombreArchivoCfdi($document['FOLIO'], $format);
            header('Content-Type: ' . $contentType);
            header('Content-Disposition: attachment; filename="' . $filename['ascii'] . '"; filename*=UTF-8\'\'' . rawurlencode($filename['utf8']));
            header('Content-Length: ' . strlen($file));
            echo $file;
            exit;

        case 4:
            $documentId = isset($_POST['documento_id']) ? (int) $_POST['documento_id'] : 0;
            $motive = isset($_POST['motivo']) ? trim($_POST['motivo']) : '';
            $replacementUuid = isset($_POST['uuid_sustituto']) ? trim($_POST['uuid_sustituto']) : null;
            $document = obtenerDocumento($master, $documentId);
            if ((int) $document['CREADO_POR'] !== (int) $_SESSION['id']) {
                throw new RuntimeException('Solo la persona que emitió este CFDI puede solicitar su cancelación.');
            }
            if (empty($document['TURNO_ID'])) {
                throw new RuntimeException('No se pudo asociar el CFDI con el turno para actualizar su estado.');
            }

            if ($document['ESTADO'] === 'cancelacion_solicitada') {
                registrarAuditoriaCfdi(
                    $master,
                    $documentId,
                    'consulta_cancelacion',
                    'procesando',
                    'Consulta del estado actual de cancelación en Facturama.',
                    null
                );
                $client = new FacturamaClient();
                $providerResponse = $client->getCfdi($document['FACTURAMA_ID']);
                $providerStatus = isset($providerResponse['Status'])
                    ? strtolower((string) $providerResponse['Status'])
                    : '';
                $newStatus = in_array($providerStatus, array('canceled', 'cancelled', 'cancelado'), true)
                    ? 'cancelado'
                    : 'cancelacion_solicitada';

                $statement = $master->connectDb()->prepare(
                    'UPDATE facturacion_cfdi
                     SET ESTADO = ?, RESPUESTA_JSON = ?, ORIGEN_ACTIVO = ?
                     WHERE ID_CFDI = ?'
                );
                $statement->execute(array(
                    $newStatus,
                    json_encode($providerResponse),
                    $newStatus === 'cancelado' ? null : 1,
                    $documentId
                ));
                registrarAuditoriaCfdi(
                    $master,
                    $documentId,
                    $newStatus === 'cancelado' ? 'cancelacion_confirmada' : 'cancelacion_pendiente',
                    $newStatus,
                    'Estado de cancelación consultado en Facturama.',
                    $providerResponse
                );

                $response = array('estado' => $newStatus, 'respuesta' => $providerResponse);
                if ($newStatus === 'cancelado') {
                    try {
                        actualizarIndicadorFactura($master, (int) $document['TURNO_ID'], 0);
                    } catch (Exception $exception) {
                        $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:actualizar_factura_cancelada');
                        $response['aviso'] = 'El CFDI se canceló, pero no se pudo actualizar el indicador FACTURA del turno.';
                    }
                }
                break;
            }

            if ($document['ESTADO'] !== 'timbrado') {
                throw new RuntimeException('Solo se pueden cancelar CFDI timbrados y activos.');
            }

            registrarAuditoriaCfdi(
                $master,
                $documentId,
                'cancelacion_solicitada',
                'procesando',
                'Solicitud de cancelación enviada a Facturama.',
                null
            );
            $client = new FacturamaClient();
            try {
                $providerResponse = $client->cancelCfdi($document['FACTURAMA_ID'], $motive, $replacementUuid);
            } catch (Exception $exception) {
                try {
                    registrarAuditoriaCfdi(
                        $master,
                        $documentId,
                        'cancelacion_fallida',
                        'error',
                        $exception->getMessage(),
                        null
                    );
                } catch (Exception $auditException) {
                    $master->mis->setLog($auditException->getMessage(), 'facturacion_cfdi_api:auditar_cancelacion_fallida');
                }
                throw $exception;
            }
            $providerStatus = isset($providerResponse['Status']) ? strtolower((string) $providerResponse['Status']) : 'cancelacion_solicitada';
            $newStatus = in_array($providerStatus, array('canceled', 'cancelled', 'cancelado'), true)
                ? 'cancelado'
                : 'cancelacion_solicitada';

            $statement = $master->connectDb()->prepare(
                'UPDATE facturacion_cfdi
                 SET ESTADO = ?, RESPUESTA_JSON = ?, ORIGEN_ACTIVO = ?
                 WHERE ID_CFDI = ?'
            );
            $statement->execute(array(
                $newStatus,
                json_encode($providerResponse),
                $newStatus === 'cancelado' ? null : 1,
                $documentId
            ));
            $response = array('estado' => $newStatus, 'respuesta' => $providerResponse);
            try {
                registrarAuditoriaCfdi(
                    $master,
                    $documentId,
                    $newStatus === 'cancelado' ? 'cancelacion_confirmada' : 'cancelacion_pendiente',
                    $newStatus,
                    null,
                    $providerResponse
                );
            } catch (Exception $exception) {
                $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:auditar_cancelacion');
                $response['aviso'] = 'El resultado de cancelación se guardó, pero no se completó el evento de auditoría.';
            }
            if ($newStatus === 'cancelado') {
                try {
                    actualizarIndicadorFactura($master, (int) $document['TURNO_ID'], 0);
                } catch (Exception $exception) {
                    $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:actualizar_factura_cancelada');
                    $response['aviso'] = isset($response['aviso'])
                        ? $response['aviso'] . ' El indicador FACTURA del turno tampoco se pudo actualizar.'
                        : 'El CFDI se canceló, pero no se pudo actualizar el indicador FACTURA del turno.';
                }
            }
            break;

        case 5:
            $turnoId = isset($_POST['turno_id']) ? (int) $_POST['turno_id'] : 0;
            if ($turnoId <= 0) {
                throw new InvalidArgumentException('El turno es obligatorio.');
            }
            validarAccesoTurno($master, $turnoId);
            $tickets = $master->getByProcedure('sp_tickets_b', array($turnoId, null));
            if (!is_array($tickets) || empty($tickets[0]['ID_TICKET'])) {
                throw new RuntimeException('No se encontró el ticket para determinar su forma de pago.');
            }
            $ticket = $tickets[0];
            $paymentSummary = obtenerResumenFormasPagoTicket(
                $master,
                (int) $ticket['ID_TICKET'],
                (float) $ticket['TOTAL'],
                $turnoId
            );
            $response = array_merge(
                $paymentSummary,
                array('formas_pago_disponibles' => FacturamaPaymentFormResolver::getSupportedCfdiPaymentForms())
            );
            break;

        default:
            throw new InvalidArgumentException('API no definida.');
    }
} catch (Exception $exception) {
    $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api');
    $response = $exception->getMessage();
}

echo $master->returnApi($response);

function emitirCfdiTicket($master, $turnoId, $receiverOverride = null)
{
    $tickets = $master->getByProcedure('sp_tickets_b', array($turnoId, null));
    if (!is_array($tickets) || empty($tickets)) {
        throw new RuntimeException('No se encontró un ticket para este turno.');
    }

    $ticket = $tickets[0];
    validarAccesoTurno($master, $turnoId);

    if (!isset($ticket['ID_TICKET']) || (int) $ticket['ID_TICKET'] <= 0) {
        throw new RuntimeException('El ticket no tiene un identificador válido.');
    }
    $existing = buscarCfdiActivo($master, 'ticket', (int) $ticket['ID_TICKET'], 'I');
    if ($existing && $existing['ESTADO'] === 'timbrado') {
        $result = array('documento' => $existing, 'reutilizado' => true);
        if ((string) ($ticket['FACTURA'] ?? '0') !== '1') {
            try {
                actualizarIndicadorFactura($master, $turnoId, 1);
            } catch (Exception $exception) {
                $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:actualizar_factura_timbrada');
                $result['aviso'] = 'El CFDI ya estaba timbrado, pero no se pudo actualizar el indicador FACTURA del turno.';
            }
        }
        return $result;
    }
    if ($existing && $existing['ESTADO'] === 'cancelacion_solicitada') {
        throw new RuntimeException('La cancelación está en proceso; no se volverá a timbrar este ticket.');
    }
    $paymentSummary = obtenerResumenFormasPagoTicket(
        $master,
        (int) $ticket['ID_TICKET'],
        (float) $ticket['TOTAL'],
        $turnoId
    );
    $paymentForm = $paymentSummary['forma_pago'];
    if ($receiverOverride !== null) {
        if ($paymentSummary['es_mixto']) {
            $formsWithMaximumAmount = $paymentSummary['formas_pago_mayor_monto'];
            if (
                count($formsWithMaximumAmount) > 1 &&
                !in_array($receiverOverride['payment_form'], $formsWithMaximumAmount, true)
            ) {
                throw new InvalidArgumentException('Para pagos mixtos, selecciona una de las formas empatadas con mayor importe.');
            }
            if (count($formsWithMaximumAmount) > 1) {
                $paymentForm = $receiverOverride['payment_form'];
            }
        } else {
            $paymentForm = $receiverOverride['payment_form'];
        }
    }

    if ($receiverOverride !== null) {
        $ticket = array_merge($ticket, $receiverOverride['ticket']);
        if (isset($receiverOverride['profile'])) {
            guardarPerfilReceptorParaTurno($master, $turnoId, $receiverOverride['profile']);
        }
    }

    if ($existing) {
        $payload = json_decode($existing['SOLICITUD_JSON'], true);
        $folio = $existing['FOLIO'];
        $date = $existing['FECHA_CFDI'];
        if (is_array($payload)) {
            $builder = new FacturamaInvoiceBuilder();
            $originalPaymentForm = isset($payload['PaymentForm']) ? $payload['PaymentForm'] : null;
            if ($receiverOverride !== null) {
                $payload['Receiver'] = $builder->buildReceiver(
                    $ticket,
                    $receiverOverride['regime_code'],
                    FacturamaClient::getExpeditionPlace()
                );
            }
            $payload['PaymentForm'] = $paymentForm;
            $payload = $builder->withGlobalInformation($payload, $date);
            if (
                $receiverOverride !== null ||
                $originalPaymentForm !== $paymentForm ||
                isset($payload['Receiver']['Rfc'], $payload['Receiver']['Name']) &&
                $payload['Receiver']['Rfc'] === 'XAXX010101000' &&
                $payload['Receiver']['Name'] === 'PUBLICO EN GENERAL' &&
                !empty($payload['GlobalInformation'])
            ) {
                $serializedPayload = json_encode($payload);
                if ($serializedPayload === false) {
                    throw new RuntimeException('No se pudo actualizar la solicitud global para reintentar el timbrado.');
                }

                $statement = $master->connectDb()->prepare(
                    'UPDATE facturacion_cfdi SET SOLICITUD_JSON = ? WHERE ID_CFDI = ?'
                );
                $statement->execute(array($serializedPayload, (int) $existing['ID_CFDI']));
            }
        }
    } else {
        $charges = obtenerCargosFacturables($master, $turnoId);
        $builder = new FacturamaInvoiceBuilder();
        $folio = generarFolioInterno($master->connectDb());
        $date = date('Y-m-d\TH:i:s');
        $expeditionPlace = FacturamaClient::getExpeditionPlace();
        if (!$expeditionPlace) {
            throw new RuntimeException('Configura FACTURAMA_EXPEDITION_PLACE con el código postal de expedición.');
        }

        $receiverRfc = strtoupper(trim((string) ($ticket['RFC'] ?? '')));
        $isGenericReceiver = $receiverRfc === ''
            || $receiverRfc === 'XAXX010101000'
            || $receiverRfc === 'XEXX010101000';
        if ($receiverOverride !== null) {
            $regimeCode = $receiverOverride['regime_code'];
            $cfdiUseCode = $ticket['USO_CFDI'] ?? 'S01';
        } elseif ($isGenericReceiver) {
            $regimeCode = '616';
            $cfdiUseCode = 'S01';
        } else {
            if (empty($ticket['REGIMEN_FISCAL']) || empty($ticket['USO_CFDI'])) {
                throw new RuntimeException('El ticket no contiene régimen fiscal y uso de CFDI completos.');
            }

            $regimes = $master->getByProcedure('sp_regimen_b', array($ticket['REGIMEN_FISCAL']));
            if (!is_array($regimes) || empty($regimes) || empty($regimes[0]['CLAVE'])) {
                throw new RuntimeException('No se pudo determinar la clave SAT del régimen fiscal del receptor.');
            }
            $cfdiUses = $master->getByProcedure('sp_cfdi_b', array($ticket['USO_CFDI']));
            if (!is_array($cfdiUses) || empty($cfdiUses) || empty($cfdiUses[0]['CLAVE'])) {
                throw new RuntimeException('No se pudo determinar la clave SAT del uso de CFDI.');
            }

            $regimeCode = $regimes[0]['CLAVE'];
            $cfdiUseCode = $cfdiUses[0]['CLAVE'];
        }

        $payload = $builder->buildIncome(
            array_merge($ticket, array('USO_CFDI' => $cfdiUseCode)),
            $charges,
            $regimeCode,
            'PUE',
            $paymentForm,
            $folio,
            $date,
            $expeditionPlace
        );
    }

    if (!is_array($payload)) {
        throw new RuntimeException('No se pudo recuperar el payload original para reintentar el timbrado.');
    }

    $pdo = $master->connectDb();
    if (!$existing) {
        $statement = $pdo->prepare(
            "INSERT INTO facturacion_cfdi
                (ORIGEN_TIPO, ORIGEN_ID, TIPO_CFDI, ORIGEN_ACTIVO, FOLIO, FECHA_CFDI, ESTADO, TOTAL, OBSERVACIONES_PAGO, SOLICITUD_JSON, CREADO_POR)
             VALUES ('ticket', ?, 'I', 1, ?, ?, 'pendiente', ?, ?, ?, ?)"
        );
        $statement->execute(array(
            (int) $ticket['ID_TICKET'],
            $folio,
            str_replace('T', ' ', $date),
            (float) $ticket['TOTAL'],
            $paymentSummary['es_mixto'] ? $paymentSummary['observaciones'] : null,
            json_encode($payload),
            (int) $_SESSION['id']
        ));
        $documentId = (int) $pdo->lastInsertId();
    } else {
        $documentId = (int) $existing['ID_CFDI'];
    }

    $statement = $pdo->prepare(
        "UPDATE facturacion_cfdi
         SET ESTADO = 'procesando', ERROR_TEXTO = NULL, OBSERVACIONES_PAGO = ?
         WHERE ID_CFDI = ?"
    );
    $statement->execute(array(
        $paymentSummary['es_mixto'] ? $paymentSummary['observaciones'] : null,
        $documentId
    ));
    try {
        registrarAuditoriaCfdi(
            $master,
            $documentId,
            'emision_solicitada',
            'procesando',
            $paymentSummary['es_mixto']
                ? 'Solicitud de timbrado enviada a Facturama. Desglose de pagos: ' . $paymentSummary['observaciones']
                : 'Solicitud de timbrado enviada a Facturama.',
            null
        );
        $client = new FacturamaClient();
        $providerResponse = $client->createCfdi($payload);
        $providerId = isset($providerResponse['Id']) ? $providerResponse['Id'] : null;
        $uuid = isset($providerResponse['Complement']['TaxStamp']['Uuid'])
            ? $providerResponse['Complement']['TaxStamp']['Uuid']
            : null;

        if (!$providerId || !$uuid) {
            throw new RuntimeException('La respuesta de Facturama no contiene el identificador y UUID del CFDI timbrado.');
        }

        $statement = $pdo->prepare(
            "UPDATE facturacion_cfdi
             SET FACTURAMA_ID = ?, UUID = ?, ESTADO = 'timbrado', RESPUESTA_JSON = ?, ERROR_TEXTO = NULL
             WHERE ID_CFDI = ?"
        );
        $statement->execute(array($providerId, $uuid, json_encode($providerResponse), $documentId));
    } catch (Exception $exception) {
        $statement = $pdo->prepare("UPDATE facturacion_cfdi SET ESTADO = 'error', ERROR_TEXTO = ? WHERE ID_CFDI = ?");
        $statement->execute(array(substr($exception->getMessage(), 0, 2000), $documentId));
        try {
            registrarAuditoriaCfdi(
                $master,
                $documentId,
                'emision_fallida',
                'error',
                $exception->getMessage(),
                null
            );
        } catch (Exception $auditException) {
            $master->mis->setLog($auditException->getMessage(), 'facturacion_cfdi_api:auditar_emision_fallida');
        }
        throw $exception;
    }

    $result = array(
        'documento' => array(
            'ID_CFDI' => $documentId,
            'FACTURAMA_ID' => $providerId,
            'UUID' => $uuid,
            'FOLIO' => $folio,
            'ESTADO' => 'timbrado',
            'TOTAL' => (float) $ticket['TOTAL']
        ),
        'reutilizado' => (bool) $existing
    );
    try {
        registrarAuditoriaCfdi(
            $master,
            $documentId,
            'timbrado',
            'timbrado',
            null,
            $providerResponse
        );
    } catch (Exception $exception) {
        $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:auditar_timbrado');
        $result['aviso'] = 'El CFDI se timbró, pero no se pudo completar su registro de auditoría.';
    }

    try {
        actualizarIndicadorFactura($master, $turnoId, 1);
    } catch (Exception $exception) {
        $master->mis->setLog($exception->getMessage(), 'facturacion_cfdi_api:actualizar_factura_timbrada');
        $result['aviso'] = isset($result['aviso'])
            ? $result['aviso'] . ' El indicador FACTURA del turno tampoco se pudo actualizar.'
            : 'El CFDI se timbró, pero no se pudo actualizar el indicador FACTURA del turno.';
    }

    return $result;
}

function resolverReceptorCfdi($master, array $request)
{
    $paymentForm = strtoupper(trim((string) ($request['receptor_forma_pago'] ?? '')));
    $supportedPaymentForms = FacturamaPaymentFormResolver::getSupportedCfdiPaymentForms();
    if (!isset($supportedPaymentForms[$paymentForm])) {
        throw new InvalidArgumentException('Selecciona una forma de pago SAT válida.');
    }

    $rfc = strtoupper(trim((string) ($request['receptor_rfc'] ?? '')));
    if ($rfc === '') {
        $rfc = 'XAXX010101000';
    }
    if ($rfc === 'XAXX010101000') {
        return array(
            'ticket' => array(
                'RFC' => $rfc,
                'RAZON_SOCIAL' => 'PUBLICO EN GENERAL',
                'DOMICILIO_FISCAL' => FacturamaClient::getExpeditionPlace(),
                'USO_CFDI' => 'S01'
            ),
            'regime_code' => '616',
            'payment_form' => $paymentForm
        );
    }
    if ($rfc === 'XEXX010101000') {
        $businessName = trim((string) ($request['receptor_razon_social'] ?? ''));
        if ($businessName === '') {
            throw new InvalidArgumentException('Captura el nombre del receptor extranjero.');
        }
        return array(
            'ticket' => array(
                'RFC' => $rfc,
                'RAZON_SOCIAL' => $businessName,
                'USO_CFDI' => 'S01'
            ),
            'regime_code' => '616',
            'payment_form' => $paymentForm
        );
    }

    $rfc = validarRfcCfdi($rfc);
    $businessName = trim((string) ($request['receptor_razon_social'] ?? ''));
    $postalCode = trim((string) ($request['receptor_domicilio_fiscal'] ?? ''));
    $regimeId = isset($request['receptor_regimen_fiscal_id'])
        ? (int) $request['receptor_regimen_fiscal_id']
        : 0;
    $cfdiUseId = isset($request['receptor_uso_cfdi_id'])
        ? (int) $request['receptor_uso_cfdi_id']
        : 0;
    if ($businessName === '') {
        throw new InvalidArgumentException('Captura la razón social del receptor.');
    }
    if (!preg_match('/^\d{5}$/', $postalCode)) {
        throw new InvalidArgumentException('Captura un código postal fiscal de cinco dígitos.');
    }
    if ($regimeId <= 0 || $cfdiUseId <= 0) {
        throw new InvalidArgumentException('Selecciona el régimen fiscal y el uso de CFDI.');
    }

    $regimes = $master->getByProcedure('sp_regimen_b', array($regimeId));
    if (!is_array($regimes) || empty($regimes[0]['CLAVE'])) {
        throw new InvalidArgumentException('No se pudo determinar la clave SAT del régimen fiscal del receptor.');
    }
    $cfdiUses = $master->getByProcedure('sp_cfdi_b', array($cfdiUseId));
    if (!is_array($cfdiUses) || empty($cfdiUses[0]['CLAVE'])) {
        throw new InvalidArgumentException('No se pudo determinar la clave SAT del uso de CFDI.');
    }

    return array(
        'ticket' => array(
            'RFC' => $rfc,
            'RAZON_SOCIAL' => $businessName,
            'DOMICILIO_FISCAL' => $postalCode,
            'USO_CFDI' => $cfdiUses[0]['CLAVE']
        ),
        'regime_code' => $regimes[0]['CLAVE'],
        'payment_form' => $paymentForm,
        'profile' => array(
            'RFC' => $rfc,
            'RAZON_SOCIAL' => $businessName,
            'DOMICILIO_FISCAL' => $postalCode,
            'REGIMEN_FISCAL_ID' => $regimeId,
            'USO_CFDI_ID' => $cfdiUseId
        )
    );
}

function guardarPerfilReceptorParaTurno($master, $turnoId, array $profile)
{
    $franquiciaId = !empty($_SESSION['franquiciario'])
        ? (isset($_SESSION['id_cliente']) ? (int) $_SESSION['id_cliente'] : null)
        : null;
    $patients = $master->getByProcedure(
        'sp_pacientes_b',
        array(null, null, null, $turnoId, $franquiciaId)
    );
    if (!is_array($patients) || empty($patients[0]['ID_PACIENTE'])) {
        throw new RuntimeException('No se encontró el paciente para asociar el perfil fiscal.');
    }
    $patientId = (int) $patients[0]['ID_PACIENTE'];
    $pdo = $master->connectDb();
    $pdo->beginTransaction();
    try {
        $patientStatement = $pdo->prepare('UPDATE pacientes SET RFC = ? WHERE ID_PACIENTE = ?');
        $patientStatement->execute(array($profile['RFC'], $patientId));
        if ($patientStatement->rowCount() === 0) {
            $check = $pdo->prepare('SELECT ID_PACIENTE FROM pacientes WHERE ID_PACIENTE = ?');
            $check->execute(array($patientId));
            if (!$check->fetchColumn()) {
                throw new RuntimeException('No se encontró el paciente para asociar el perfil fiscal.');
            }
        }

        $statement = $pdo->prepare(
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
            (int) $_SESSION['id']
        ));
        $pdo->commit();
    } catch (Exception $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function validarRfcCfdi($rfc)
{
    $rfc = strtoupper(trim((string) $rfc));
    if (!preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/', $rfc)) {
        throw new InvalidArgumentException('El RFC no tiene un formato válido.');
    }

    return $rfc;
}

function obtenerResumenFormasPagoTicket($master, $ticketId, $ticketTotal, $turnoId)
{
    $statement = $master->connectDb()->prepare(
        'SELECT FORMAS_JSON, TOTAL FROM facturacion_ticket_formas_pago WHERE TICKET_ID = ? LIMIT 1'
    );
    $statement->execute(array($ticketId));
    $paymentDetails = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$paymentDetails) {
        $paymentDetails = recuperarFormasPagoTicketHistorico($master, $ticketId, $turnoId, $ticketTotal);
    }

    if (abs(round((float) $paymentDetails['TOTAL'], 2) - round($ticketTotal, 2)) > 0.02) {
        throw new RuntimeException('El total de las formas de pago guardadas no coincide con el ticket.');
    }

    $payments = json_decode($paymentDetails['FORMAS_JSON'], true);
    if (!is_array($payments) || empty($payments)) {
        throw new RuntimeException('El desglose de formas de pago del ticket está incompleto.');
    }

    return FacturamaPaymentFormResolver::summarizeTicketPayments($payments, $ticketTotal);
}

function recuperarFormasPagoTicketHistorico($master, $ticketId, $turnoId, $ticketTotal)
{
    $historyRows = $master->getByProcedure(
        'sp_forma_pago_monto_detalle_corte_b',
        array($turnoId, null)
    );
    $paymentCatalog = $master->getByProcedure('sp_formas_pago_b', array(null));

    if (!is_array($historyRows)) {
        throw new RuntimeException('Falló la consulta del historial de pagos para este ticket.');
    }
    if (!is_array($paymentCatalog)) {
        throw new RuntimeException('Falló la consulta del catálogo de formas de pago.');
    }

    $payments = FacturamaPaymentFormResolver::resolveHistoricalDetails(
        $historyRows,
        $paymentCatalog,
        $ticketTotal
    );

    $connection = $master->connectDb();
    $statement = $connection->prepare(
        'INSERT IGNORE INTO facturacion_ticket_formas_pago (TICKET_ID, FORMAS_JSON, TOTAL, ACTUALIZADO_POR)
         VALUES (?, ?, ?, ?)'
    );
    $statement->execute(array(
        $ticketId,
        json_encode($payments),
        round((float) $ticketTotal, 2),
        (int) $_SESSION['id']
    ));

    $statement = $connection->prepare(
        'SELECT FORMAS_JSON, TOTAL FROM facturacion_ticket_formas_pago WHERE TICKET_ID = ? LIMIT 1'
    );
    $statement->execute(array($ticketId));
    $paymentDetails = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$paymentDetails) {
        throw new RuntimeException('No se pudo guardar el desglose histórico recuperado para este ticket.');
    }

    return $paymentDetails;
}

function obtenerCargosFacturables($master, $turnoId)
{
    $pdo = $master->connectDb();
    $statement = $pdo->prepare(
        'SELECT
            ct.SERVICIO_ID,
            ct.PAQUETE_ID,
            ct.CANTIDAD,
            COALESCE(ct.SUBTOTAL, ct.PRECIO_VENTA) AS SUBTOTAL,
            ct.MONTO_IVA,
            ct.TOTAL,
            s.DESCRIPCION,
            cat.CODIGO
         FROM cargos_turno ct
         LEFT JOIN servicios s ON s.ID_SERVICIO = ct.SERVICIO_ID
         LEFT JOIN catalogo cat ON cat.SAT_ID_CODIGO = s.CODIGO_SAT_ID
         WHERE ct.TURNO_ID = ? AND ct.ACTIVO = 1
         '
    );
    $statement->execute(array($turnoId));
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function buscarCfdiActivo($master, $sourceType, $sourceId, $cfdiType)
{
    $statement = $master->connectDb()->prepare(
        'SELECT ID_CFDI, FACTURAMA_ID, UUID, FOLIO, FECHA_CFDI, ESTADO, TOTAL, SOLICITUD_JSON
         FROM facturacion_cfdi
         WHERE ORIGEN_TIPO = ? AND ORIGEN_ID = ? AND TIPO_CFDI = ? AND ORIGEN_ACTIVO = 1
         ORDER BY ID_CFDI DESC LIMIT 1'
    );
    $statement->execute(array($sourceType, $sourceId, $cfdiType));
    $document = $statement->fetch(PDO::FETCH_ASSOC);
    return $document ? $document : null;
}

function obtenerDocumento($master, $documentId)
{
    if ($documentId <= 0) {
        throw new InvalidArgumentException('El documento es obligatorio.');
    }

    $statement = $master->connectDb()->prepare(
        'SELECT cfdi.ID_CFDI, cfdi.FACTURAMA_ID, cfdi.FOLIO, cfdi.ESTADO, cfdi.CREADO_POR, tickets.TURNO_ID
         FROM facturacion_cfdi cfdi
         LEFT JOIN tickets ON cfdi.ORIGEN_TIPO = \'ticket\' AND tickets.ID_TICKET = cfdi.ORIGEN_ID
         WHERE cfdi.ID_CFDI = ? LIMIT 1'
    );
    $statement->execute(array($documentId));
    $document = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$document || !$document['FACTURAMA_ID']) {
        throw new RuntimeException('No se encontró un CFDI emitido con ese identificador.');
    }

    return $document;
}

function registrarAuditoriaCfdi($master, $documentId, $action, $status, $detail, $providerResponse)
{
    $statement = $master->connectDb()->prepare(
        'INSERT INTO facturacion_cfdi_auditoria
            (CFDI_ID, ACCION, ESTADO, DETALLE, RESPUESTA_JSON, USUARIO_ID)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $statement->execute(array(
        (int) $documentId,
        $action,
        $status,
        $detail,
        $providerResponse === null ? null : json_encode($providerResponse),
        (int) $_SESSION['id']
    ));
}

function actualizarIndicadorFactura($master, $turnoId, $facturado)
{
    $result = $master->insertByProcedure(
        'sp_facturados_g',
        array((int) $turnoId, (int) $facturado, (int) $_SESSION['id'])
    );
    if (!is_numeric($result)) {
        throw new RuntimeException('No se pudo actualizar el indicador FACTURA del turno.');
    }
}

function generarFolioInterno($pdo)
{
    $statement = $pdo->prepare('INSERT INTO facturacion_cfdi_folios () VALUES ()');
    $statement->execute();
    $sequence = (int) $pdo->lastInsertId();
    if ($sequence <= 0) {
        throw new RuntimeException('No se pudo reservar el siguiente folio interno.');
    }

    return FacturamaClient::getInternalFolioPrefix() . $sequence;
}

function nombreArchivoCfdi($folio, $format)
{
    if (!in_array($format, array('pdf', 'xml', 'html'), true)) {
        throw new InvalidArgumentException('El formato solicitado no es válido.');
    }

    $folio = preg_replace('/[^A-Za-z0-9._-]/', '', (string) $folio);
    if ($folio === '') {
        throw new RuntimeException('El CFDI no tiene un folio interno para nombrar el archivo.');
    }

    $filename = $folio . '.' . $format;

    return array(
        'utf8' => $filename,
        'ascii' => $filename
    );
}

function validarAccesoTurno($master, $turnoId)
{
    if (empty($_SESSION['franquiciario'])) {
        return;
    }

    $statement = $master->connectDb()->prepare('SELECT CLIENTE_ID FROM turnos WHERE ID_TURNO = ? LIMIT 1');
    $statement->execute(array($turnoId));
    $turno = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$turno || (int) $turno['CLIENTE_ID'] !== (int) ($_SESSION['id_cliente'] ?? 0)) {
        throw new RuntimeException('El turno no pertenece a la franquicia de la sesión.');
    }
}
