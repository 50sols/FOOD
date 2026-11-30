<?php

declare(strict_types=1);

// Deploy inside the trusted Arkan network behind HTTPS/IIS or a TLS reverse proxy.
// Only GET health/schema/whitelisted paged rows are supported. No SQL writes.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $json): never
{
    http_response_code($status);
    echo json_encode($json, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function allowed(): array
{
    return [
        'wh_Customers' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Mobile', 'Phone1', 'email',
            'Address', 'Address2', 'StreetName', 'CityID', 'RegionID', 'DistrictID', 'Latitude',
            'Longitude', 'PriceID', 'CreditLimit', 'SalesRepId', 'Status', 'Inactive'],
        'wh_Items' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Notes', 'Status', 'Inactive',
            'ItemGroupId', 'ItemSubGroupId', 'Pkg1Qty', 'Pkg2Qty', 'Pkg3Qty',
            'Pkg4Qty', 'Pkg5Qty', 'Pkg1Name', 'Pkg2Name', 'Pkg3Name',
            'Pkg4Name', 'Pkg5Name', 'Pkg1Price1', 'Pkg1Price2', 'Pkg1Price3',
            'Pkg1Price4', 'Pkg1Price5', 'Pkg2Price1', 'Pkg2Price2',
            'Pkg2Price3', 'Pkg2Price4', 'Pkg2Price5', 'Pkg3Price1', 'Pkg3Price2',
            'Pkg3Price3', 'Pkg3Price4', 'Pkg3Price5', 'Pkg4Price1', 'Pkg4Price2',
            'Pkg4Price3', 'Pkg4Price4', 'Pkg4Price5', 'Pkg5Price1', 'Pkg5Price2',
            'Pkg5Price3', 'Pkg5Price4', 'Pkg5Price5'],
        'wh_SalesReps' => ['ID', 'Name_Ar', 'Name_En', 'Name', 'Code', 'Mobile',
            'Phone1', 'Status', 'Inactive'],
        'wh_PriceTypes' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_ItemBarCodes' => ['ID', 'ItemId', 'Package', 'ItemBarCode'],
        'wh_Stores' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_TransHeader' => ['HeaderId', 'CustomerId', 'StoreId', 'SalesRepId'],
        'wh_TransDetails' => ['ID', 'HeaderId', 'ItemId'],
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$secure = ! empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
// A test flag must never allow remote callers to transmit Bearer credentials
// over plaintext. Permit HTTP only for a strictly loopback-to-loopback test.
$localHttpTest = getenv('ARKAN_CONNECTOR_LOCAL_TEST_ONLY') === '1'
    && in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)
    && in_array((string) ($_SERVER['SERVER_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
if (! $secure && ! $localHttpTest) {
    respond(403, ['ok' => false, 'error' => 'tls_required']);
}

$token = (string) getenv('ARKAN_CONNECTOR_TOKEN');
$received = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($token === '' || ! hash_equals('Bearer '.$token, $received)) {
    respond(401, ['ok' => false, 'error' => 'unauthorized']);
}

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$path = '/'.ltrim((string) $path, '/');
if (! in_array($path, ['/v1/health', '/v1/schema', '/v1/rows'], true)) {
    respond(404, ['ok' => false, 'error' => 'not_found']);
}

$host = (string) getenv('ARKAN_DB_HOST');
$db = (string) (getenv('ARKAN_DB_DATABASE') ?: 'Foodex');
$port = (int) (getenv('ARKAN_DB_PORT') ?: 1433);
$username = (string) getenv('ARKAN_DB_USERNAME');
$password = (string) getenv('ARKAN_DB_PASSWORD');
if (! extension_loaded('pdo_sqlsrv')
    || ! preg_match('/^[A-Za-z0-9._-]{1,160}$/D', $host)
    || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $db)
    || $port < 1 || $port > 65535 || $username === '' || $password === '') {
    respond(503, ['ok' => false, 'error' => 'source_unavailable']);
}

try {
    $pdo = new PDO(
        "sqlsrv:Server={$host},{$port};Database={$db};Encrypt=yes;TrustServerCertificate=no;LoginTimeout=5",
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8],
    );

    if ($path === '/v1/health') {
        $actual = $pdo->query('SELECT DB_NAME()')->fetchColumn();
        respond(200, [
            'ok' => $actual === 'Foodex',
            'database' => (string) $actual,
            'source_system' => 'foodex_sqlserver',
        ]);
    }

    // Metadata query constrained to the same allowlist as the FOODEX source adapter.
    $known = allowed();
    if ($path === '/v1/schema') {
        $rows = $pdo->query(
            "SELECT t.name AS table_name, c.name AS column_name, ty.name AS column_type
            FROM sys.tables t
            JOIN sys.columns c ON c.object_id = t.object_id
            JOIN sys.types ty ON ty.user_type_id = c.user_type_id
            ORDER BY t.name, c.column_id",
        )->fetchAll(PDO::FETCH_ASSOC);
        $tables = [];
        foreach ($rows as $row) {
            $table = (string) $row['table_name'];
            $column = (string) $row['column_name'];
            if (! isset($known[$table]) || ! in_array($column, $known[$table], true)) {
                continue;
            }

            $tables[$table] ??= ['name' => $table, 'columns' => []];
            if (count($tables[$table]['columns']) < 80) {
                $tables[$table]['columns'][] = [
                    'name' => $column,
                    'type' => (string) $row['column_type'],
                ];
            }
        }

        respond(200, ['ok' => true, 'tables' => array_values($tables)]);
    }

    $table = (string) ($_GET['table'] ?? '');
    if (! in_array($table, ['wh_Customers', 'wh_Items', 'wh_SalesReps'], true)) {
        respond(422, ['ok' => false, 'error' => 'table_not_allowed']);
    }

    $after = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT);
    $limit = filter_var($_GET['limit'] ?? 100, FILTER_VALIDATE_INT);
    if ($after === false || $after < 0 || $limit === false || $limit < 1 || $limit > 100) {
        respond(422, ['ok' => false, 'error' => 'invalid_page']);
    }

    $raw = $pdo->prepare(
        "SELECT c.name FROM sys.columns c JOIN sys.tables t ON c.object_id = t.object_id
        WHERE t.name = ? ORDER BY c.column_id",
    );
    $raw->execute([$table]);
    $available = $raw->fetchAll(PDO::FETCH_COLUMN);
    $selected = array_values(array_intersect($known[$table], $available));
    if (! in_array('ID', $selected, true)) {
        respond(503, ['ok' => false, 'error' => 'source_identity_unavailable']);
    }

    $names = implode(', ', array_map(static fn (string $name): string => '['.$name.']', $selected));
    $top = $limit + 1;
    $query = $pdo->prepare(
        "SELECT TOP {$top} {$names} FROM [{$table}] WHERE [ID] > ? ORDER BY [ID]",
    );
    $query->execute([$after]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $next = count($rows) > $limit ? (int) $rows[$limit - 1]['ID'] : null;
    respond(200, [
        'ok' => true,
        'rows' => array_slice($rows, 0, $limit),
        'next_cursor' => $next,
    ]);
} catch (Throwable $exception) {
    // Never return SQL statements, credentials, internal host names or stack traces.
    respond(503, ['ok' => false, 'error' => 'source_unavailable']);
}
