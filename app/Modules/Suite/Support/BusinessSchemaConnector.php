<?php

namespace App\Modules\Suite\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Brings the `business` connection up, creating its schema when it is missing.
 *
 * The suite's data lives in a database the platform does not own (`atutu_business`),
 * and Laravel cannot create a schema from inside a connection: the first attempt
 * to select it fails before any migration can run. Provisioning it here — once,
 * when the connection is first built — means `php artisan migrate`, a fresh
 * checkout and the test lanes all behave without an operator remembering to
 * create the schema by hand.
 */
final class BusinessSchemaConnector
{
    /**
     * Builds the business connection, provisioning its schema first.
     */
    public static function register(ConnectionFactory $factory): \Closure
    {
        return function (array $config, string $name) use ($factory): Connection {
            self::provision($config);

            return $factory->make($config, $name);
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function provision(array $config): void
    {
        $database = $config['database'] ?? null;

        // A DSN URL carries its own schema; a shared or in-memory database needs
        // nothing created. Anything the provisioner does not understand is left
        // to fail on connect with the driver's own message.
        if (! is_string($database) || $database === '' || $database === ':memory:' || isset($config['url'])) {
            return;
        }

        match ($config['driver'] ?? '') {
            'mysql', 'mariadb' => self::provisionMySql($config, $database),
            'sqlite' => self::provisionSqlite($database),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function provisionMySql(array $config, string $database): void
    {
        if (! preg_match('/^[A-Za-z0-9_\-]+$/', $database)) {
            throw new RuntimeException("The business database name [{$database}] is not a usable identifier.");
        }

        try {
            $server = new PDO(
                empty($config['unix_socket'])
                    ? sprintf('mysql:host=%s;port=%s', $config['host'] ?? '127.0.0.1', $config['port'] ?? 3306)
                    : sprintf('mysql:unix_socket=%s', $config['unix_socket']),
                (string) ($config['username'] ?? ''),
                (string) ($config['password'] ?? ''),
            );
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Could not reach the MySQL server to prepare the business database: '.$e->getMessage(),
                previous: $e,
            );
        }

        $charset = $config['charset'] ?? 'utf8mb4';
        $collation = $config['collation'] ?? 'utf8mb4_unicode_ci';

        $server->exec(
            sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET %s COLLATE %s', $database, $charset, $collation),
        );
    }

    private static function provisionSqlite(string $path): void
    {
        if (is_file($path)) {
            return;
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Could not create the directory for the business database [{$path}].");
        }

        if (@touch($path) === false) {
            throw new RuntimeException("Could not create the business database file [{$path}].");
        }
    }
}
