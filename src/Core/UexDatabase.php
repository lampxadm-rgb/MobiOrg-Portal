<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * UexDatabase — Singleton PDO wrapper for the dedicated uex_db database.
 *
 * Reads credentials from environment variables (UEX_DB_HOST, UEX_DB_PORT,
 * UEX_DB_NAME, UEX_DB_USER, UEX_DB_PASSWORD). Falls back to the main DB
 * connection parameters for host/port/user if UEX-specific vars are not set.
 *
 * All queries must use prepared statements.
 */
class UexDatabase
{
    private static ?UexDatabase $instance = null;
    private PDO $connection;

    private function __construct()
    {
        $host = $_ENV['UEX_DB_HOST'] ?? $_ENV['DB_HOST'] ?? 'localhost';
        $port = $_ENV['UEX_DB_PORT'] ?? $_ENV['DB_PORT'] ?? '5432';
        $db   = $_ENV['UEX_DB_NAME'] ?? 'uex_db';
        $user = $_ENV['UEX_DB_USER'] ?? $_ENV['DB_USER'] ?? 'portal';
        $pass = $_ENV['UEX_DB_PASSWORD'] ?? $_ENV['DB_PASSWORD'] ?? '';

        $dsn = "pgsql:host={$host};port={$port};dbname={$db}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $this->connection = new PDO($dsn, $user, $pass, $options);
            $this->connection->exec("SET NAMES 'UTF8'");

            $appTz = $_ENV['APP_TIMEZONE'] ?? date_default_timezone_get() ?: 'Europe/Rome';
            $this->connection->exec("SET TIME ZONE '" . $appTz . "'");
        } catch (PDOException $e) {
            throw new PDOException($e->getMessage(), (int)$e->getCode());
        }
    }

    private function __clone()
    {
    }

    public function __wakeup()
    {
        throw new \Exception('Cannot unserialize a singleton.');
    }

    public static function getInstance(): UexDatabase
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }

    public function prepare(string $sql): \PDOStatement
    {
        return $this->connection->prepare($sql);
    }

    public function query(string $sql): \PDOStatement
    {
        return $this->connection->query($sql);
    }
}