<?php

namespace App\Services\Arkan;

interface ArkanReadSource
{
    /** @param array<string,mixed> $connection
     *  @return array<string,mixed>
     */
    public function probe(array $connection): array;

    /** @param array<string,mixed> $connection
     *  @return list<array{name:string,columns:list<array{name:string,type:string}>}>
     */
    public function schema(array $connection): array;
}
