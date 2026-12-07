<?php
/**
 * PDO 数据库访问层：单例连接 + 预处理查询封装。
 * 禁止直接访问。
 */
defined('APP_ROOT') or exit('Forbidden');

class DB
{
    /** @var PDO|null */
    private static $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
            try {
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_STRINGIFY_FETCHES  => false,
                ]);
            } catch (PDOException $e) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
                exit('数据库连接失败。请检查 .private/runtime.php（或 CP_DB_* 环境变量）中的连接参数，并确认已通过 install_db.php 建表。');
            }
        }
        return self::$pdo;
    }

    /** 执行预处理语句，返回 PDOStatement */
    public static function q(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** 取单行（无结果返回 null） */
    public static function one(string $sql, array $params = [])
    {
        $row = self::q($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** 取全部行 */
    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    /** 返回受影响行数 */
    public static function exec(string $sql, array $params = []): int
    {
        return self::q($sql, $params)->rowCount();
    }

    /** 测试连接（用于安装器） */
    public static function reachable(): bool
    {
        try {
            self::pdo()->query('SELECT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** 带前缀的表名 */
function t(string $name): string
{
    return DB_PREFIX . $name;
}
