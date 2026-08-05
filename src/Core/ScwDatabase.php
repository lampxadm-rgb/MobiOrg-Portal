<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * ScwDatabase — Singleton PDO wrapper for the dedicated scw_db database.
 *
 * Stores Star Citizen universe data sourced from the star-citizen.wiki API
 * (api.star-citizen.wiki). Replaces the former UexDatabase/uex_db.
 *
 * Reads credentials from environment variables (SCW_DB_HOST, SCW_DB_PORT,
 * SCW_DB_NAME, SCW_DB_USER, SCW_DB_PASSWORD). Falls back to the main DB
 * connection parameters for host/port/user if SCW-specific vars are not set.
 *
 * All queries must use prepared statements.
 */
class ScwDatabase
{
    private static ?ScwDatabase $instance = null;
    private PDO $connection;

    private function __construct()
    {
        $host = $_ENV['SCW_DB_HOST'] ?? $_ENV['DB_HOST'] ?? 'localhost';
        $port = $_ENV['SCW_DB_PORT'] ?? $_ENV['DB_PORT'] ?? '5432';
        $db   = $_ENV['SCW_DB_NAME'] ?? 'scw_db';
        $user = $_ENV['SCW_DB_USER'] ?? $_ENV['DB_USER'] ?? 'portal';
        $pass = $_ENV['SCW_DB_PASSWORD'] ?? $_ENV['DB_PASSWORD'] ?? '';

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

    public static function getInstance(): ScwDatabase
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