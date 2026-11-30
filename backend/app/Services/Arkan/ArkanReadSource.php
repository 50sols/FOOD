<?php

namespace App\Services\Arkan;

interface ArkanReadSource
{
    /**
     * @param  array<string,mixed>  $connection
     * @return array<string,mixed>
     */
    public function probe(array $connection): array;

    /**
     * @param  array<string,mixed>  $connection
     * @return list<array{name:string,columns:list<array{name:string,type:string}>}>
     */
    public function schema(array $connection): array;

    /**
     * Read a bounded, monotonically ordered page. No source writes.
     *
     * @param  array<string,mixed>  $connection
     * @return array{rows:list<array<string,mixed>>,next_cursor:int|null}
     */
    public function page(array $connection, string $table, int $afterId = 0, int $limit = 100): array;
}
