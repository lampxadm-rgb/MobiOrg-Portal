<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * CollabDatabase — Singleton PDO wrapper for the dedicated collab_db database.
 *
 * Reads credentials from environment variables (COLLAB_DB_HOST, COLLAB_DB_PORT,
 * COLLAB_DB_NAME, COLLAB_DB_USER, COLLAB_DB_PASSWORD). Falls back to the main
 * DB connection parameters for host/port/user if collab-specific vars are not
 * set, mirroring the UexDatabase pattern.
 *
 * All queries must use prepared statements.
 */
class CollabDatabase
{
    private static ?CollabDatabase $instance = null;
    private PDO $connection;

    private function __construct()
    {
        $host = $_ENV['COLLAB_DB_HOST'] ?? $_ENV['DB_HOST'] ?? 'localhost';
        $port = $_ENV['COLLAB_DB_PORT'] ?? $_ENV['DB_PORT'] ?? '5432';
        $db   = $_ENV['COLLAB_DB_NAME'] ?? 'collab_db';
        $user = $_ENV['COLLAB_DB_USER'] ?? $_ENV['DB_USER'] ?? 'portal';
        $pass = $_ENV['COLLAB_DB_PASSWORD'] ?? $_ENV['DB_PASSWORD'] ?? '';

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

    public static function getInstance(): CollabDatabase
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