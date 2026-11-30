<?php

namespace App\Services\Arkan;

final class ArkanSourceFactory
{
    public function __construct(
        private readonly ArkanDirectSqlSource $sql,
        private readonly ArkanConnectorSource $connector,
    ) {}

    public function for(array $connection): ArkanReadSource
    {
        return ($connection['mode'] ?? 'direct_sql') === 'connector_api'
            ? $this->connector
            : $this->sql;
    }
}
