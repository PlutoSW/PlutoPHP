<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Orm\MySQL\Database;
use Pluto\Orm\MySQL\QueryBuilder;

function ormCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class QueryBuilderTestPdo extends PDO
{
    public function __construct() {}
}

$pdoProperty = new ReflectionProperty(Database::class, 'pdo');
$pdoProperty->setValue(null, new QueryBuilderTestPdo());

$query = QueryBuilder::table('users')
    ->select('id', 'name')
    ->where('active', '=', true)
    ->where(function (QueryBuilder $nested): void {
        $nested->where('age', '>=', 18)->orWhere('role', '=', 'admin');
    })
    ->whereIn('status', ['active', 'pending'])
    ->whereNull('deleted_at')
    ->orderBy('name', 'desc')
    ->limit(20)
    ->offset(5);

ormCheck(
    $query->toSql() === 'SELECT id, name FROM users WHERE active = :p0 AND (age >= :p1 OR role = :p2) AND status IN (:p3, :p4) AND deleted_at IS NULL ORDER BY name DESC LIMIT 20 OFFSET 5',
    'Query builder generated unexpected SELECT SQL'
);
ormCheck(
    $query->getBindings() === [':p0' => true, ':p1' => 18, ':p2' => 'admin', ':p3' => 'active', ':p4' => 'pending'],
    'Query builder bindings were not kept in placeholder order'
);

$arrayQuery = QueryBuilder::table('orders')->where([
    'customer_id' => 7,
    'total' => ['$gte' => 25],
]);
ormCheck(
    $arrayQuery->toSql() === 'SELECT * FROM orders WHERE customer_id = :p0 AND total >= :p1',
    'Array query operators did not compile as expected'
);
ormCheck($arrayQuery->getBindings() === [':p0' => 7, ':p1' => 25], 'Array query bindings were incorrect');

echo "ORM query builder tests passed\n";
