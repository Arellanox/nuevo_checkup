<?php

require_once "../clases/master_class.php";
require_once "../clases/token_auth.php";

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

        $patient = $patients[0];
        $rfc = normalizarRfcReceptor($patient['RFC'] ?? '');
        $response = array(
            'ID_PACIENTE' => (int) $patient['ID_PACIENTE'],
            'RFC' => $rfc
        );
        if ($rfc !== '' && $rfc !== 'XAXX010101000' && $rfc !== 'XEXX010101000') {
            $response = array_merge($response, obtenerPerfilFiscal($master, $rfc));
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
