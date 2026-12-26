<?php

require_once __DIR__ . '/../clases/FacturamaClient.php';

function assertSameValue($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$requests = array();
$transport = function ($method, $url, $headers, $body, $username, $password) use (&$requests) {
    $requests[] = array($method, $url, $headers, $body, $username, $password);

    if (strpos($url, '/cfdi/pdf/issued/') !== false) {
        return array(
            'status' => 200,
            'body' => json_encode(array(
                'ContentEncoding' => 'base64',
                'Content' => base64_encode('pdf-content')
            ))
        );
    }

    return array('status' => 200, 'body' => '{"Id":"doc-1","Status":"active"}');
};

$client = new FacturamaClient('sandbox', 'test-user', 'test-password', $transport);
$created = $client->createCfdi(array('CfdiType' => 'I'));
assertSameValue('doc-1', $created['Id'], 'createCfdi returns the decoded response');
assertSameValue('POST', $requests[0][0], 'createCfdi uses POST');
assertSameValue('https://apisandbox.facturama.mx/3/cfdis', $requests[0][1], 'createCfdi uses the sandbox endpoint');
assertSameValue('{"CfdiType":"I"}', $requests[0][3], 'createCfdi serializes the payload');

$client->cancelCfdi('doc/1', '01', 'replacement-uuid');
assertSameValue('DELETE', $requests[1][0], 'cancelCfdi uses DELETE');
assertSameValue(
    'https://apisandbox.facturama.mx/cfdi/doc%2F1?type=issued&motive=01&uuidReplacement=replacement-uuid',
    $requests[1][1],
    'cancelCfdi encodes the id and replacement UUID'
);

$client->cancelCfdi('doc-2', '02');
assertSameValue(
    'https://apisandbox.facturama.mx/cfdi/doc-2?type=issued&motive=02',
    $requests[2][1],
    'cancelCfdi omits replacement UUID when not required'
);

$downloaded = $client->downloadCfdi('doc-1', 'pdf');
assertSameValue('pdf-content', $downloaded, 'downloadCfdi decodes base64 content');

$failedAsExpected = false;
try {
    $client->cancelCfdi('doc-3', '01');
} catch (InvalidArgumentException $exception) {
    $failedAsExpected = true;
}
assertSameValue(true, $failedAsExpected, 'cancelCfdi requires a replacement UUID for motive 01');

$errorClient = new FacturamaClient('sandbox', 'test-user', 'test-password', function () {
    return array('status' => 422, 'body' => '{"Message":"Invalid CFDI"}');
});
$failedAsExpected = false;
try {
    $errorClient->createCfdi(array('CfdiType' => 'I'));
} catch (RuntimeException $exception) {
    $failedAsExpected = strpos($exception->getMessage(), 'Invalid CFDI') !== false;
}
assertSameValue(true, $failedAsExpected, 'HTTP errors are surfaced with the PAC message');

    putenv('FACTURAMA_ENV=sandbox');
    putenv('FACTURAMA_USER=environment-user');
    putenv('FACTURAMA_PASSWORD=environment-password');
    putenv('FACTURAMA_EXPEDITION_PLACE=86991');
    $environmentClient = new FacturamaClient(null, null, null, function ($method, $url, $headers, $body, $username, $password) {
        return array('status' => 200, 'body' => '{"configured":true}');
    });
    $environmentResponse = $environmentClient->createCfdi(array('CfdiType' => 'I'));
    assertSameValue(true, $environmentResponse['configured'], 'Reads Facturama settings from the documented environment variable names');
    assertSameValue('86991', FacturamaClient::getExpeditionPlace(), 'Reads expedition postal code from its documented environment variable');

echo "FacturamaClient tests passed.\n";

