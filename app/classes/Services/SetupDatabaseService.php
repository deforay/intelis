<?php

declare(strict_types=1);

namespace App\Services;

use mysqli;
use Throwable;
use App\Utilities\LoggerUtility;
use App\Utilities\RateLimitUtility;

/**
 * The database details typed on the web setup page or on the system
 * configuration page: which ones to save, and whether InteLIS can work with them.
 *
 * The setup page is open to anyone on the network until the first administrator
 * exists. Neither page receives the saved password, and the saved password never
 * goes to a database server other than the one it was saved for.
 */
final class SetupDatabaseService
{
    public const string OK = 'ok';
    public const string PASSWORD_NEEDED = 'password-needed';
    public const string REFUSED = 'refused';
    public const string NO_DATABASE = 'no-database';
    public const string NO_TABLES = 'no-tables';
    public const string UNREACHABLE = 'unreachable';
    public const string TOO_MANY = 'too-many';

    private const int TRIES_PER_MINUTE = 10;
    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const array FIELDS = [
        'host' => 'dbHostName',
        'username' => 'dbUserName',
        'password' => 'dbPassword',
        'db' => 'dbName',
        'port' => 'dbPort',
    ];

    /**
     * A field left empty keeps its saved value.
     *
     * @param array<string, mixed> $typed the raw form fields, never the sanitized ones
     * @param array<string, mixed> $saved the database section of the configuration
     * @return array{result: string, settings: array<string, mixed>} settings are for saving only when the result is OK
     */
    public function check(array $typed, array $saved): array
    {
        $settings = [];
        foreach (self::FIELDS as $name => $field) {
            $value = $typed[$field] ?? '';
            $value = is_scalar($value) ? (string) $value : '';
            // A password may start or end with a space.
            $value = $name === 'password' ? $value : trim($value);
            $settings[$name] = $value === '' ? ($saved[$name] ?? '') : $value;
        }
        $settings['port'] = (int) $settings['port'] ?: 3306;

        $changed = [];
        foreach ($settings as $name => $value) {
            $savedValue = $name === 'port' ? ((int) ($saved['port'] ?? 0) ?: 3306) : ($saved[$name] ?? '');
            if ((string) $value !== (string) $savedValue) {
                $changed[] = $name;
            }
        }

        // The page itself opened with the saved details. A typed password counts as a
        // try even when it is the saved one, or the answer tells a guess is right.
        $passwordTyped = is_scalar($typed['dbPassword'] ?? null) && (string) $typed['dbPassword'] !== '';
        if ($changed === [] && !$passwordTyped) {
            return ['result' => self::OK, 'settings' => $settings];
        }
        if (!$passwordTyped && array_intersect(['host', 'port', 'username'], $changed) !== []) {
            return ['result' => self::PASSWORD_NEEDED, 'settings' => $settings];
        }
        if (RateLimitUtility::exceeded('setup-database:' . RateLimitUtility::clientIp(), self::TRIES_PER_MINUTE, 60)) {
            return ['result' => self::TOO_MANY, 'settings' => $settings];
        }
        return ['result' => $changed === [] ? self::OK : $this->connect($settings), 'settings' => $settings];
    }

    /** What the person setting up reads. Empty when the details work. */
    public static function message(string $result): string
    {
        return match ($result) {
            self::OK => '',
            self::PASSWORD_NEEDED => _translate("Enter the database password. It is needed when the host, the port or the user name changes."),
            self::REFUSED => _translate("The database user name or password is wrong. Check them and try again."),
            self::NO_DATABASE => _translate("This user cannot open a database with this name. Check the database name."),
            self::NO_TABLES => _translate("This database has no InteLIS tables. Check the database name."),
            self::TOO_MANY => _translate("Too many tries. Wait a minute, then try again."),
            default => _translate("Could not connect to the database. Check the host name and the port."),
        };
    }

    /** @param array<string, mixed> $settings */
    private function connect(array $settings): string
    {
        $connection = mysqli_init();
        if ($connection === false) {
            return self::UNREACHABLE;
        }
        try {
            $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
            $connection->options(MYSQLI_OPT_READ_TIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
            // A server someone else runs must not be able to ask for local files.
            $connection->options(MYSQLI_OPT_LOCAL_INFILE, 0);
            // Not a persistent connection, whatever the host field says.
            $connected = @$connection->real_connect(
                (string) preg_replace('/^(p:)+/i', '', (string) $settings['host']),
                (string) $settings['username'],
                (string) $settings['password'],
                (string) $settings['db'],
                (int) $settings['port']
            );
            if (!$connected) {
                return $this->reason($connection->connect_errno);
            }
            $table = $connection->query("SHOW TABLES LIKE 'user_details'");
            return $table !== false && $table->num_rows > 0 ? self::OK : self::NO_TABLES;
        } catch (Throwable $e) {
            LoggerUtility::logInfo('Could not use the database details typed: error ' . $e->getCode());
            return $this->reason((int) $e->getCode());
        } finally {
            try {
                $connection->close();
            } catch (Throwable) {
                // It never opened.
            }
        }
    }

    private function reason(int $error): string
    {
        return match ($error) {
            1045, 1698 => self::REFUSED,
            1044, 1049 => self::NO_DATABASE,
            default => self::UNREACHABLE,
        };
    }
}
