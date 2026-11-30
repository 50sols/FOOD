<?php

namespace App\Services\Arkan;

use PDO;
use RuntimeException;

final class ArkanDirectSqlSource implements ArkanReadSource
{
    public function probe(array $connection): array
    {
        $pdo = $this->connect($connection);
        $result = $pdo->query('SELECT DB_NAME() AS database_name');

        if ($result === false) {
            throw new RuntimeException('Arkan database query failed.');
        }

        $row = $result->fetch(PDO::FETCH_ASSOC);

        return [
            'healthy' => is_array($row) && trim((string) ($row['database_name'] ?? '')) !== '',
            'database' => (string) ($row['database_name'] ?? ''),
            'mode' => 'direct_sql',
        ];
    }

    public function schema(array $connection): array
    {
        $pdo = $this->connect($connection);
        // Trusted, fixed metadata query. No admin-supplied SQL or business table reads.
        $sql = "SELECT t.name AS table_name, c.name AS column_name, ty.name AS column_type
            FROM sys.tables t
            JOIN sys.columns c ON c.object_id = t.object_id
            JOIN sys.types ty ON ty.user_type_id = c.user_type_id
            WHERE t.name IN ('wh_Customers', 'wh_Items', 'wh_PriceTypes', 'wh_ItemBarCodes',
                'wh_Stores', 'wh_TransHeader', 'wh_TransDetails', 'wh_SalesReps')
            ORDER BY t.name, c.column_id";
        $statement = $pdo->query($sql);

        if ($statement === false) {
            throw new RuntimeException('Arkan schema discovery failed.');
        }

        $tables = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['table_name'] ?? '');
            if ($name === '') {
                continue;
            }

            if (! isset($tables[$name])) {
                $tables[$name] = ['name' => $name, 'columns' => []];
            }

            if (count($tables[$name]['columns']) < 80) {
                $tables[$name]['columns'][] = [
                    'name' => (string) ($row['column_name'] ?? ''),
                    'type' => (string) ($row['column_type'] ?? ''),
                ];
            }
        }

        return array_values($tables);
    }

    /**
     * @param  array<string,mixed>  $connection
     * @return array{rows:list<array<string,mixed>>,next_cursor:int|null}
     */
    public function page(array $connection, string $table, int $afterId = 0, int $limit = 100): array
    {
        $allowed = ArkanSourceCatalog::allowedColumns($table);
        if ($afterId < 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid Arkan page boundary.');
        }

        $pdo = $this->connect($connection);
        // The schema preview is limited to 80 columns for display. Do not use it
        // to select import columns: wide Arkan tables may have price/package fields
        // after that limit. Query metadata on the same read-only connection instead.
        $metadata = $pdo->prepare(
            'SELECT c.name FROM sys.columns c
             JOIN sys.tables t ON c.object_id = t.object_id
             WHERE t.name = ? ORDER BY c.column_id',
        );
        $metadata->execute([$table]);
        $columns = $metadata->fetchAll(PDO::FETCH_COLUMN);

        $selected = array_values(array_intersect($allowed, $columns));
        if (! in_array('ID', $selected, true)) {
            throw new RuntimeException('Arkan source ID column is unavailable.');
        }

        $identifiers = implode(', ', array_map(
            static fn (string $column): string => '['.$column.']',
            $selected,
        ));
        $size = $limit + 1;
        // Table and column identifiers can only come from the closed allowlist above.
        $statement = $pdo->prepare("SELECT TOP {$size} {$identifiers} FROM [{$table}] WHERE [ID] > ? ORDER BY [ID]");
        $statement->execute([$afterId]);
        $records = $statement->fetchAll(PDO::FETCH_ASSOC);
        $nextCursor = count($records) > $limit
            ? (int) $records[$limit - 1]['ID']
            : null;

        return [
            'rows' => array_slice($records, 0, $limit),
            'next_cursor' => $nextCursor,
        ];
    }

    private function connect(array $connection): PDO
    {
        if (! extension_loaded('pdo_sqlsrv')) {
            throw new RuntimeException('PHP pdo_sqlsrv extension is unavailable; use the Arkan Connector API.');
        }

        $host = trim((string) ($connection['host'] ?? ''));
        $database = trim((string) ($connection['database'] ?? ''));
        $port = (int) ($connection['port'] ?? 1433);

        if (! preg_match('/^[a-zA-Z0-9._\\\\-]{1,160}$/D', $host)
            || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $database)
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid Arkan SQL connection settings.');
        }

        $dsn = "sqlsrv:Server={$host},{$port};Database={$database};Encrypt=yes;TrustServerCertificate=no;LoginTimeout=5";

        return new PDO(
            $dsn,
            (string) ($connection['username'] ?? ''),
            (string) ($connection['password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8],
        );
    }
}
