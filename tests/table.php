<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Orm\MySQL\QueryBuilder;
use Pluto\Request;
use Pluto\Table;

class TableTestQuery extends QueryBuilder
{
    public function __construct() { $this->table = 'items'; }
    public function count(): int { return 0; }
    public function get(array $columns = []): array { return []; }
}

class TableTestRequest extends Request
{
    public function __construct(private array $queryValues = [], private array $payloadValues = []) {}
    public function get(string $key, $defaultValue = null): mixed { return $this->queryValues[$key] ?? $defaultValue; }
    public function payload($key = null, $defaultValue = null): mixed { return $this->payloadValues[$key] ?? $defaultValue; }
}

function tableSql(array $queryValues = [], array $payloadValues = [], array $columns = ['name', 'users.email']): string
{
    $query = new TableTestQuery();
    $query->orderBy('created_at', 'desc');
    $table = (new Table($query))->sortable($columns);
    (new ReflectionProperty(Table::class, 'request'))->setValue($table, new TableTestRequest($queryValues, $payloadValues));
    $table->execute();
    return $query->toSql();
}

function tableCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

tableCheck(str_contains(tableSql(['sort' => 'name', 'order' => 'DESC']), 'ORDER BY name DESC'), 'Allowed column was not sorted');
tableCheck(str_contains(tableSql([], ['sort' => 'users.email', 'order' => 'desc']), 'ORDER BY users.email DESC'), 'Payload sort was not applied');
tableCheck(str_contains(tableSql(['sort' => 'password']), 'ORDER BY created_at DESC'), 'Unlisted column was not ignored');
tableCheck(str_contains(tableSql(['sort' => 'name', 'order' => 'DESC, id']), 'ORDER BY created_at DESC'), 'Invalid direction was not ignored');
tableCheck(str_contains(tableSql(['sort' => ['name']]), 'ORDER BY created_at DESC'), 'Invalid sort type was not ignored');
tableCheck(str_contains(tableSql(), 'ORDER BY id ASC'), 'Default order changed');
tableCheck(str_contains(tableSql(['sort' => 'id'], [], []), 'ORDER BY created_at DESC'), 'Empty whitelist allowed requested sort');
try {
    (new Table(new TableTestQuery()))->sortable(['name DESC']);
    throw new RuntimeException('Invalid sortable definition was accepted');
} catch (InvalidArgumentException $expected) {}

echo "Table sorting tests passed\n";
