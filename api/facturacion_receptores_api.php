<?php

require_once "../clases/master_class.php";
require_once "../clases/token_auth.php";
require_once "../clases/FacturamaClient.php";

$tokenVerification = new TokenVerificacion();
if (!$tokenVerification->verificar()) {
    $tokenVerification->logout();
    exit;
}

$master = new Master();
$api = isset($_POST['api']) ? (int) $_POST['api'] : 0;
$response = array();

try {
    if ($api === 1) {
        $rfc = normalizarRfcReceptor($_POST['rfc'] ?? '');
        $response = obtenerPerfilFiscal($master, $rfc);
    } elseif ($api === 2) {
        $turnoId = isset($_POST['turno_id']) ? (int) $_POST['turno_id'] : 0;
        $patient = obtenerPacientePorTurno($master, $turnoId);
        $patientId = (int) $patient['ID_PACIENTE'];
        $rfc = normalizarRfcReceptor($patient['RFC'] ?? '');
        $profile = obtenerPerfilFiscalPaciente($master, $patientId, $rfc);
        if ($profile) {
            $response = array_merge($patient, $profile);
        } else {
            $response = array(
                'ID_PACIENTE' => $patientId,
                'NOMBRE_COMPLETO' => $patient['NOMBRE_COMPLETO'] ?? '',
                'RFC' => 'XAXX010101000',
                'RAZON_SOCIAL' => 'PUBLICO EN GENERAL',
                'DOMICILIO_FISCAL' => FacturamaClient::getExpeditionPlace(),
                'REGIMEN_FISCAL_ID' => '',
                'USO_CFDI_ID' => '',
                'ES_GENERICO' => 1
            );
        }
    } elseif ($api === 3) {
        $turnoId = isset($_POST['turno_id']) ? (int) $_POST['turno_id'] : 0;
        $patient = obtenerPacientePorTurno($master, $turnoId);
        $profile = validarPerfilFiscalReceptor(
            $_POST['rfc'] ?? '',
            $_POST['razon_social'] ?? '',
            $_POST['domicilio_fiscal'] ?? '',
            $_POST['regimen_fiscal_id'] ?? '',
            $_POST['uso_cfdi_id'] ?? ''
        );
        if ($profile === null) {
            $response = array('guardado' => false, 'generico' => true);
        } else {
            $regimes = $master->getByProcedure(
                'sp_regimen_b',
                array($profile['REGIMEN_FISCAL_ID'])
            );
            $cfdiUses = $master->getByProcedure(
                'sp_cfdi_b',
                array($profile['USO_CFDI_ID'])
            );
            if (!is_array($regimes) || empty($regimes[0]['CLAVE'])) {
                throw new InvalidArgumentException('El régimen fiscal seleccionado no existe en el catálogo SAT.');
            }
            if (!is_array($cfdiUses) || empty($cfdiUses[0]['CLAVE'])) {
                throw new InvalidArgumentException('El uso de CFDI seleccionado no existe en el catálogo SAT.');
            }
            guardarPerfilFiscalPaciente(
                $master,
                $profile,
                (int) $patient['ID_PACIENTE'],
                (int) $_SESSION['id']
            );
            $response = array_merge($profile, array(
                'ID_PACIENTE' => (int) $patient['ID_PACIENTE'],
                'guardado' => true
            ));
        }
    } else {
        throw new InvalidArgumentException('API no definida.');
    }
} catch (Exception $exception) {
    $master->mis->setLog($exception->getMessage(), 'facturacion_receptores_api');
    $response = $exception->getMessage();
}

echo $master->returnApi($response);

function normalizarRfcReceptor($rfc)
{
    return strtoupper(trim((string) $rfc));
}

function obtenerPerfilFiscal($master, $rfc)
{
    if ($rfc === '' || $rfc === 'XAXX010101000' || $rfc === 'XEXX010101000') {
        return array();
    }

    $statement = $master->connectDb()->prepare(
        'SELECT RFC, RAZON_SOCIAL, DOMICILIO_FISCAL, REGIMEN_FISCAL_ID, USO_CFDI_ID
         FROM facturacion_receptores
         WHERE RFC = ?
         LIMIT 1'
    );
    $statement->execute(array($rfc));
    $profile = $statement->fetch(PDO::FETCH_ASSOC);

    return $profile ? $profile : array();
}

function obtenerPacientePorTurno($master, $turnoId)
{
    if ($turnoId <= 0) {
        throw new InvalidArgumentException('El turno del paciente no es válido.');
    }

    $franquiciaId = !empty($_SESSION['franquiciario'])
        ? (isset($_SESSION['id_cliente']) ? (int) $_SESSION['id_cliente'] : null)
        : null;
    $patients = $master->getByProcedure(
        'sp_pacientes_b',
        array(null, null, null, $turnoId, $franquiciaId)
    );
    if (!is_array($patients) || empty($patients[0]['ID_PACIENTE'])) {
        throw new RuntimeException('No se encontró el paciente asociado a este turno.');
    }

    return $patients[0];
}

function obtenerPerfilFiscalPaciente($master, $patientId, $rfc)
{
    $statement = $master->connectDb()->prepare(
        'SELECT RFC, RAZON_SOCIAL, DOMICILIO_FISCAL, REGIMEN_FISCAL_ID, USO_CFDI_ID
         FROM facturacion_receptores
         WHERE ID_PACIENTE = ? OR RFC = ?
         ORDER BY (ID_PACIENTE = ?) DESC
         LIMIT 1'
    );
    $statement->execute(array($patientId, $rfc, $patientId));
    $profile = $statement->fetch(PDO::FETCH_ASSOC);

    return $profile ? $profile : array();
}

function validarPerfilFiscalReceptor($rfc, $businessName, $postalCode, $regimeId, $cfdiUseId)
{
    $rfc = normalizarRfcReceptor($rfc);
    if ($rfc === '' || $rfc === 'XAXX010101000' || $rfc === 'XEXX010101000') {
        return null;
    }
    if (!preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/', $rfc)) {
        throw new InvalidArgumentException('El RFC no tiene un formato válido.');
    }

    $businessName = trim((string) $businessName);
    $postalCode = trim((string) $postalCode);
    if ($businessName === '') {
        throw new InvalidArgumentException('Captura la razón social del receptor.');
    }
    if (!preg_match('/^\d{5}$/', $postalCode)) {
        throw new InvalidArgumentException('Captura un código postal fiscal de cinco dígitos.');
    }
    if (!ctype_digit((string) $regimeId) || (int) $regimeId <= 0) {
        throw new InvalidArgumentException('Selecciona el régimen fiscal del receptor.');
    }
    if (!ctype_digit((string) $cfdiUseId) || (int) $cfdiUseId <= 0) {
        throw new InvalidArgumentException('Selecciona el uso de CFDI.');
    }

    return array(
        'RFC' => $rfc,
        'RAZON_SOCIAL' => $businessName,
        'DOMICILIO_FISCAL' => $postalCode,
        'REGIMEN_FISCAL_ID' => (int) $regimeId,
        'USO_CFDI_ID' => (int) $cfdiUseId
    );
}

function guardarPerfilFiscalPaciente($master, array $profile, $patientId, $userId)
{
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
            $userId
        ));
        $pdo->commit();
    } catch (Exception $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
