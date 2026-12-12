<?php

namespace Pluto\Migrate;

use Closure;
use Pluto\ORM\Mysql\Database;

class Schema
{
    public static function create(string $table, Closure $callback)
    {
        $blueprint = new Blueprint($table, false);
        $callback($blueprint);
        
        $sql = $blueprint->toSql();
        $pdo = Database::pdo();
        $pdo->exec($sql);
    }

    public static function table(string $table, Closure $callback)
    {
        $blueprint = new Blueprint($table, true);
        $callback($blueprint);

        $sqls = $blueprint->toSql();

        $pdo = Database::pdo();
        foreach (explode(';', $sqls) as $sql) {
            if (trim($sql)) {
                $pdo->exec($sql);
            }
        }
    }

    public static function drop(string $table)
    {
        self::dropIfExists($table);
    }

    public static function dropIfExists(string $table)
    {
        $pdo = Database::pdo();
        $sql = "DROP TABLE IF EXISTS `{$table}`;";
        $pdo->exec($sql);
    }

    public static function createTrigger(string $name, string $timing, string $event, string $table, string $body): void
    {
        $pdo = Database::pdo();
        $pdo->exec("DROP TRIGGER IF EXISTS `{$name}`;");
        $sql = "CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}` FOR EACH ROW {$body}";
        $pdo->exec($sql);
    }

    public static function dropTrigger(string $name): void
    {
        $pdo = Database::pdo();
        $pdo->exec("DROP TRIGGER IF EXISTS `{$name}`;");
    }
}
