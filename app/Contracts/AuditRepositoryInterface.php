<?php
namespace Ruya\App\Contracts;

interface AuditRepositoryInterface
{
    public function insert(array $data): bool;
    public function query(array $filters, int $limit, int $offset): array;
    public function count(array $filters): int;
}
