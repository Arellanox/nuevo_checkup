<?php

class FacturamaClient
{
    private $baseUrl;
    private $username;
    private $password;
    private $transport;

    public function __construct($environment = null, $username = null, $password = null, $transport = null)
    {
        $configuration = $this->loadLocalConfiguration();
        $environment = $this->resolveConfigurationValue($environment, 'FACTURAMA_ENV', 'environment', $configuration);
        $this->username = $this->resolveConfigurationValue($username, 'FACTURAMA_USER', 'username', $configuration);
        $this->password = $this->resolveConfigurationValue($password, 'FACTURAMA_PASSWORD', 'password', $configuration);

        if ($environment !== 'sandbox' && $environment !== 'production') {
            throw new InvalidArgumentException('FACTURAMA_ENV debe ser sandbox o production.');
        }

        if (!$this->username || !$this->password) {
            throw new InvalidArgumentException('Configura las credenciales de Facturama mediante variables de entorno o la configuración local.');
        }

        if (
            strpos((string) $this->username, 'REPLACE_WITH_') === 0 ||
            strpos((string) $this->password, 'REPLACE_WITH_') === 0
        ) {
            throw new InvalidArgumentException('Reemplaza los valores de ejemplo en la configuración local de Facturama.');
        }

        $this->baseUrl = $environment === 'production'
            ? 'https://api.facturama.mx'
            : 'https://apisandbox.facturama.mx';

        if ($transport !== null && !is_callable($transport)) {
            throw new InvalidArgumentException('El transporte de Facturama no es válido.');
        }

        $this->transport = $transport;
    }

    public static function getExpeditionPlace()
    {
        $configuration = self::loadLocalConfiguration();
        return self::resolveConfigurationValue(null, 'FACTURAMA_EXPEDITION_PLACE', 'expedition_place', $configuration);
    }

    public static function getInternalFolioPrefix()
    {
        $configuration = self::loadLocalConfiguration();
        $prefix = isset($configuration['internal_folio_prefix'])
            ? trim((string) $configuration['internal_folio_prefix'])
            : 'B';
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,9}$/', $prefix)) {
            throw new InvalidArgumentException('El prefijo del folio interno debe tener de 1 a 10 caracteres alfanuméricos.');
        }

        return strtoupper($prefix);
    }

    private static function loadLocalConfiguration()
    {
        $configurationFile = __DIR__ . '/credenciales_access/facturama_config.php';
        if (!is_file($configurationFile)) {
            return array();
        }

        require_once $configurationFile;
        if (!class_exists('FacturamaConfig', false) || !is_callable(array('FacturamaConfig', 'get'))) {
            throw new RuntimeException('La configuración local de Facturama no tiene el formato esperado.');
        }

        $configuration = FacturamaConfig::get();
        if (!is_array($configuration)) {
            throw new RuntimeException('La configuración local de Facturama debe devolver un arreglo.');
        }

        return $configuration;
    }

    private static function resolveConfigurationValue($explicitValue, $environmentName, $configurationKey, array $configuration)
    {
        if ($explicitValue !== null) {
            return $explicitValue;
        }

        $environmentValue = getenv($environmentName);
        if ($environmentValue !== false && $environmentValue !== '') {
            return $environmentValue;
        }

        return isset($configuration[$configurationKey]) ? $configuration[$configurationKey] : null;
    }

    public function createCfdi(array $cfdi)
    {
        return $this->request('POST', '/3/cfdis', $cfdi);
    }

    public function cancelCfdi($id, $motive, $replacementUuid = null)
    {
        if (!in_array($motive, array('01', '02', '03', '04'), true)) {
            throw new InvalidArgumentException('El motivo de cancelación no es válido.');
        }

        if ($motive === '01' && !$replacementUuid) {
            throw new InvalidArgumentException('El motivo 01 requiere el UUID del CFDI sustituto.');
        }

        $query = array(
            'type' => 'issued',
            'motive' => $motive
        );

        if ($motive === '01') {
            $query['uuidReplacement'] = $replacementUuid;
        }

        return $this->request(
            'DELETE',
            '/cfdi/' . rawurlencode((string) $id) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)
        );
    }

    public function getCfdi($id)
    {
        return $this->request(
            'GET',
            '/cfdi/' . rawurlencode((string) $id) . '?type=issued'
        );
    }

    public function downloadCfdi($id, $format)
    {
        if (!in_array($format, array('pdf', 'xml', 'html'), true)) {
            throw new InvalidArgumentException('El formato solicitado no es válido.');
        }

        $response = $this->request(
            'GET',
            '/cfdi/' . $format . '/issued/' . rawurlencode((string) $id)
        );

        if (!is_array($response) || !isset($response['Content'])) {
            throw new RuntimeException('Facturama no devolvió el archivo solicitado.');
        }

        if (isset($response['ContentEncoding']) && strtolower($response['ContentEncoding']) === 'base64') {
            $content = base64_decode($response['Content'], true);
            if ($content === false) {
                throw new RuntimeException('Facturama devolvió un archivo con codificación inválida.');
            }
            return $content;
        }

        return $response['Content'];
    }

    private function request($method, $path, array $body = null)
    {
        $url = $this->baseUrl . $path;
        $headers = array('Accept: application/json');
        $encodedBody = null;

        if ($body !== null) {
            $encodedBody = json_encode($body);
            if ($encodedBody === false) {
                throw new RuntimeException('No se pudo serializar la solicitud de CFDI.');
            }
            $headers[] = 'Content-Type: application/json';
        }

        if ($this->transport !== null) {
            $result = call_user_func(
                $this->transport,
                $method,
                $url,
                $headers,
                $encodedBody,
                $this->username,
                $this->password
            );
        } else {
            $result = $this->sendWithCurl($method, $url, $headers, $encodedBody);
        }

        if (!isset($result['status'], $result['body'])) {
            throw new RuntimeException('La respuesta del transporte de Facturama no es válida.');
        }

        $status = (int) $result['status'];
        $responseBody = $result['body'];
        $decoded = null;

        if ($responseBody !== '') {
            $decoded = json_decode($responseBody, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                if ($status >= 200 && $status < 300) {
                    throw new RuntimeException('Facturama devolvió una respuesta JSON inválida.');
                }
                $decoded = array('Message' => 'Facturama rechazó la operación.');
            }
        }

        if ($status < 200 || $status >= 300) {
            $message = 'La solicitud a Facturama falló (HTTP ' . $status . ').';
            if (is_array($decoded)) {
                foreach (array('Message', 'message', 'Error', 'error') as $key) {
                    if (isset($decoded[$key]) && is_string($decoded[$key]) && $decoded[$key] !== '') {
                        $message .= ' ' . $decoded[$key];
                        break;
                    }
                }
            }
            throw new RuntimeException($message);
        }

        return $decoded;
    }

    private function sendWithCurl($method, $url, array $headers, $body)
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('No se pudo iniciar la conexión con Facturama.');
        }

        $options = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERPWD => $this->username . ':' . $this->password,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        );

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if (!curl_setopt_array($curl, $options)) {
            curl_close($curl);
            throw new RuntimeException('No se pudo configurar la solicitud a Facturama.');
        }

        $responseBody = curl_exec($curl);
        if ($responseBody === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new RuntimeException('No se pudo conectar con Facturama: ' . $error);
        }

        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return array(
            'status' => $status,
            'body' => $responseBody
        );
    }
}
