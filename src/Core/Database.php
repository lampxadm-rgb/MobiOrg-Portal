<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Database — Singleton PDO wrapper for PostgreSQL.
 *
 * Reads credentials from environment variables (DB_HOST, DB_PORT, DB_NAME,
 * DB_USER, DB_PASSWORD). All queries must use prepared statements.
 */
class Database
{
    private static ?Database $instance = null;
    private PDO $connection;

    private function __construct()
    {
        $host = $_ENV['DB_HOST'] ?? 'localhost';
        $port = $_ENV['DB_PORT'] ?? '5432';
        $db   = $_ENV['DB_NAME'] ?? 'portal_db';
        $user = $_ENV['DB_USER'] ?? 'portal';
        $pass = $_ENV['DB_PASSWORD'] ?? '';

        $dsn = "pgsql:host={$host};port={$port};dbname={$db}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $this->connection = new PDO($dsn, $user, $pass, $options);
            $this->connection->exec("SET NAMES 'UTF8'");

            // Set the PostgreSQL session timezone to match PHP's timezone.
            // This ensures NOW(), CURRENT_TIMESTAMP, and expires_at comparisons
            // use the same timezone as PHP's date()/time() functions.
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

    public static function getInstance(): Database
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

    public function lastInsertId(?string $name = null): string
    {
        return $this->connection->lastInsertId($name);
    }
}