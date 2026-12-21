<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Registries\ContainerRegistry;
use App\Services\AuditTriggerService;
use App\Services\DatabaseService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use DI\ContainerBuilder;
use mysqli;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;

use function DI\factory;

/**
 * Enough of the application to run one of the procedural pages under app/.
 *
 * Those files are not functions and cannot be called. They read services out of
 * ContainerRegistry, the request out of AppRegistry, and superglobals directly, then
 * finish with a redirect. LegacyRequestHandler already knows how to run one -- it
 * requires the file inside a closure with output buffered -- so what is missing for a
 * test is only the things a served request would have set up around it.
 *
 * The schema comes out of sql/init.sql rather than being written out here, so a test
 * runs against the columns an install actually has and starts failing if they move.
 */
final class LegacyAppHarness
{
    private static ?DatabaseService $db = null;

    private static string $database = '';

    /** @var array<string, mixed> */
    private static array $config = [];

    private static bool $reused = false;

    /** Whether the last boot() emptied the database an earlier test left, rather than building it. */
    public static function lastBootReused(): bool
    {
        return self::$reused;
    }

    /** Whether a test database is configured, so boot() can run. */
    public static function configured(): bool
    {
        $host = getenv('INTELIS_TEST_DB_HOST');
        $user = getenv('INTELIS_TEST_DB_USER');
        return $host !== false && $host !== '' && $user !== false && $user !== '';
    }

    /**
     * @param list<string> $tables tables to create, by name, from sql/init.sql
     * @param array<string, mixed> $config extra applicationConfig entries, for example
     *                                     the modules a page switches on
     */
    public static function boot(string $database, array $tables, array $config = []): DatabaseService
    {
        $host = getenv('INTELIS_TEST_DB_HOST');
        $user = getenv('INTELIS_TEST_DB_USER');

        if ($host === false || $host === '' || $user === false || $user === '') {
            throw new RuntimeException('No test database configured.');
        }

        $port = (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306);
        $password = (string) (getenv('INTELIS_TEST_DB_PASS') ?: '');

        $schemas = array_map(self::schemaFor(...), $tables);
        $wanted = hash('xxh128', implode("\n", $schemas));

        $bootstrap = new mysqli($host, $user, $password, null, $port);
        self::$reused = self::emptyIfUnchanged($bootstrap, $database, $wanted);
        if (!self::$reused) {
            $bootstrap->query("DROP DATABASE IF EXISTS `$database`");
            $bootstrap->query("CREATE DATABASE `$database`");
            $bootstrap->select_db($database);

            foreach ($schemas as $i => $schema) {
                $bootstrap->query($schema);
                if ($bootstrap->error !== '') {
                    throw new RuntimeException("Could not create {$tables[$i]}: " . $bootstrap->error);
                }
            }
            self::rememberStructure($bootstrap, $database, $wanted);
        }
        $bootstrap->close();

        self::$database = $database;
        self::$config = $config;

        return self::connect($database, $config);
    }

    /**
     * Connects to a database that boot() created in another process, without
     * recreating it. tests/Support/run-page.php uses it.
     *
     * @param array<string, mixed> $config
     */
    public static function attach(string $database, array $config = []): DatabaseService
    {
        return self::connect($database, $config);
    }

    /** @param array<string, mixed> $config */
    private static function connect(string $database, array $config): DatabaseService
    {
        $host = (string) getenv('INTELIS_TEST_DB_HOST');
        $user = (string) getenv('INTELIS_TEST_DB_USER');
        $port = (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306);
        $password = (string) (getenv('INTELIS_TEST_DB_PASS') ?: '');

        self::$db = new DatabaseService([
            'host' => $host,
            'username' => $user,
            'password' => $password,
            'db' => $database,
            'port' => $port,
            // Each test class opens its own database. A persistent connection
            // would stay open for every one of them until the process ends, and
            // a full run would use up the server's connections.
            'persistent' => false,
        ]);

        // Autowiring builds the real services, so a page under test drives the real
        // CommonService rather than a stand-in that agrees with it by construction.
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        $builder->addDefinitions([
            DatabaseService::class => factory(static fn(): DatabaseService => self::$db),
            // As app/system/di.php binds it.
            \App\Helpers\Pdf\PdfRenderer::class => \DI\get(\App\Helpers\Pdf\MpdfRenderer::class),
            \App\Helpers\Pdf\PdfJoiner::class => \DI\get(\App\Helpers\Pdf\MpdfJoiner::class),
            'applicationConfig' => $config + ['database' => ['db' => $database]],
        ]);
        ContainerRegistry::setContainer($builder->build());

        // The file cache lives in one directory for every test process, and what
        // it holds was computed against another test's database and modules: the
        // active test types from a class with Custom Tests enabled sent a VL-only
        // class looking for form_generic. A fresh database starts with no cache.
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        return self::$db;
    }

    /**
     * The real audit triggers on the given tables, as a deploy installs them.
     *
     * @param array<string, string> $tables table => primary key
     */
    public static function withAuditTriggers(array $tables): void
    {
        $service = new AuditTriggerService(self::db());
        foreach ($tables as $table => $primaryKey) {
            foreach ($service->buildTriggersFor($table, $primaryKey) as $statement) {
                $mysqli = self::db()->mysqli();
                if ($mysqli->query($statement) === false) {
                    throw new RuntimeException("Could not install audit triggers on $table: " . $mysqli->error);
                }
            }
        }
    }

    /**
     * The rows a fresh install starts with, from the INSERT in sql/init.sql, so a
     * page reads every setting it expects. A test then overrides only the
     * settings it is about.
     */
    public static function seedDefaults(string $table): void
    {
        $prefix = 'INSERT INTO `' . $table . '` VALUES ';
        foreach (file(dirname(__DIR__, 2) . '/sql/init.sql') ?: [] as $line) {
            if (str_starts_with($line, $prefix)) {
                $mysqli = self::db()->mysqli();
                if ($mysqli->query(rtrim($line)) === false) {
                    throw new RuntimeException("Could not seed $table: " . $mysqli->error);
                }
                return;
            }
        }
        throw new RuntimeException("sql/init.sql has no rows for $table.");
    }

    public static function db(): DatabaseService
    {
        if (!self::$db instanceof DatabaseService) {
            throw new RuntimeException('Harness has not been booted.');
        }
        return self::$db;
    }

    /**
     * The session a served request would have had. Set before driving a page; the
     * pages read $_SESSION directly and several write to it.
     *
     * @param array<string, mixed> $session
     */
    public static function withSession(array $session = []): void
    {
        $_SESSION = $session + [
            'userId' => 1,
            'userName' => 'Test User',
            'roleCode' => 'system-admin',
            'accessType' => 'testing-lab',
        ];
    }

    /**
     * Several pages read $_POST directly rather than the parsed body, so both carry
     * the same data. The request itself needs no registering here: the handler puts
     * it in AppRegistry before requiring the page, which is where the pages look.
     *
     * @param array<string, mixed> $post
     */
    public static function withPost(array $post, string $path = '/'): ServerRequestInterface
    {
        $_POST = $post;
        $_REQUEST = $post;

        return (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withParsedBody($post)
            ->withHeader('User-Agent', 'intelis-tests')
            ->withHeader('X-Forwarded-For', '127.0.0.1');
    }

    /**
     * Runs one page in a PHP process of its own and returns what it answered.
     *
     * A page that refuses a request often ends with exit, which would end the
     * test process too. In a separate process, exit only ends that process.
     * The page sees the database boot() created and the session and POST given.
     * With $unreadableBody, reading the request's parsed body throws, as for a
     * body the server could not parse; $_POST still holds $post.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     * @return array{status: int, body: string}
     */
    public static function runPageInProcess(
        string $path,
        array $post,
        array $session,
        array $query = [],
        bool $unreadableBody = false
    ): array {
        if (self::$database === '') {
            throw new RuntimeException('Harness has not been booted.');
        }
        $input = json_encode([
            'database' => self::$database,
            'config' => self::$config,
            'path' => $path,
            'post' => $post,
            'session' => $session,
            'query' => $query,
            'unreadableBody' => $unreadableBody,
        ], JSON_THROW_ON_ERROR);

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/run-page.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start a process for $path");
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $body = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        if (preg_match('/^status:(\d+)$/m', $errors, $match) !== 1) {
            throw new RuntimeException("$path ended without a status: $errors");
        }

        return ['status' => (int) $match[1], 'body' => $body];
    }

    /**
     * Runs a bin/ script against the booted database, in its own process, through
     * tests/Support/run-cli.php. A script ends with exit, so it cannot run in the
     * test's own process.
     *
     * @param string $script path from the repository root, such as bin/reset-user-password.php
     * @param list<string> $args the script's arguments
     * @param string $stdin what the script reads from standard input, for prompts
     * @param array<string, string> $env more environment, such as INTELIS_CLI_TEST_BIN_PATH
     * @return array{exit: int, output: string}
     */
    public static function runCliInProcess(string $script, array $args = [], string $stdin = '', array $env = []): array
    {
        if (self::$database === '') {
            throw new RuntimeException('Harness has not been booted.');
        }
        $env = $env + getenv() + [
            'INTELIS_CLI_TEST_DB' => self::$database,
            'INTELIS_CLI_TEST_SCRIPT' => dirname(__DIR__, 2) . '/' . $script,
            'INTELIS_CLI_TEST_CONFIG' => json_encode(self::$config, JSON_THROW_ON_ERROR),
        ];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/run-cli.php', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start a process for $script");
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);

        // A script that waits for input it never gets would hang the suite
        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + 60;
        while (!feof($pipes[1])) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                throw new RuntimeException("$script did not finish within 60 seconds: " . substr($output, -2000));
            }
            $read = [$pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) > 0) {
                $output .= (string) fread($pipes[1], 65536);
                // A script looping on a prompt prints without end. Keep the last megabyte.
                if (strlen($output) > 2_000_000) {
                    $output = substr($output, -1_000_000);
                }
            }
        }
        fclose($pipes[1]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /**
     * A vendor/bin folder of stand-ins, for runCliInProcess(): pass the path as
     * INTELIS_CLI_TEST_VENDOR_BIN. A tool given a number exits with it and does
     * nothing else; one given a string runs it as PHP. The folder is the test's
     * own and goes when the process ends.
     *
     * @param array<string, int|string> $tools tool name => exit code or PHP code
     */
    public static function vendorBinStubs(array $tools): string
    {
        $dir = sys_get_temp_dir() . '/intelis-vendor-bin-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        foreach ($tools as $tool => $body) {
            $code = is_int($body) ? "exit($body);" : $body;
            file_put_contents("$dir/$tool", '<?php ' . $code . PHP_EOL);
        }
        register_shutdown_function(static function () use ($dir): void {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        });
        return $dir;
    }

    public static function shutdown(): void
    {
        if (self::$database === '' || !self::$db instanceof DatabaseService) {
            return;
        }
        // Left for the next boot() to empty, which is much faster than building
        // it again. TestRun drops it when the run ends.
        self::$db->disconnect();
        self::$db = null;
        self::$database = '';
        self::$config = [];

        // The next test in this process starts signed out, with nothing cached
        // from this one. A session left behind, such as an STS instance type,
        // otherwise changes how a later test that sets no session behaves.
        $_SESSION = [];
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    /**
     * Empties the database an earlier test built, when its structure is exactly
     * what boot() would build now. Returns false when it must be built again.
     *
     * Building a database takes a CREATE TABLE per table, which MySQL makes slow:
     * about 0.4 seconds for forty tables, against 0.01 to empty them. But a test
     * may change the structure (add a column, a trigger, a table, an index), and
     * the next test must not see that. So the structure is fingerprinted right
     * after building, and an exact match is the only case that reuses it.
     */
    private static function emptyIfUnchanged(mysqli $mysqli, string $database, string $wanted): bool
    {
        $saved = @file_get_contents(self::structureFile($database));
        $saved = $saved === false ? null : json_decode($saved, true);
        if (!is_array($saved) || ($saved['wanted'] ?? null) !== $wanted) {
            return false;
        }
        try {
            if (!$mysqli->select_db($database)) {
                return false;
            }
        } catch (\mysqli_sql_exception) {
            return false;
        }
        if (($saved['structure'] ?? null) !== self::structure($mysqli, $database)) {
            return false;
        }

        // A server can default to autocommit=0, and closing the connection
        // would then roll the deletes back.
        $mysqli->autocommit(true);
        $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::autoIncrements($mysqli, $database) as $table => $next) {
            $mysqli->query("DELETE FROM `$table`");
            // A fresh build starts each counter where sql/init.sql says, which
            // is not always 1, and a test can depend on the id it gets.
            $start = $saved['autoIncrement'][$table] ?? null;
            if ($start !== null && $next !== $start) {
                $mysqli->query("ALTER TABLE `$table` AUTO_INCREMENT = " . (int) $start);
            }
        }
        $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
        return true;
    }

    private static function rememberStructure(mysqli $mysqli, string $database, string $wanted): void
    {
        $file = self::structureFile($database);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, json_encode([
            'wanted' => $wanted,
            'structure' => self::structure($mysqli, $database),
            'autoIncrement' => self::autoIncrements($mysqli, $database),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Each table's next AUTO_INCREMENT value, null for a table without one.
     *
     * @return array<string, int|null>
     */
    private static function autoIncrements(mysqli $mysqli, string $database): array
    {
        // Without this, information_schema answers from statistics cached for
        // up to a day, and would miss rows inserted a moment ago.
        $mysqli->query('SET SESSION information_schema_stats_expiry = 0');
        $schema = "'" . $mysqli->real_escape_string($database) . "'";
        // A table that has never had a row reports NULL even when it has a
        // counter, which then starts at 1.
        $rows = $mysqli->query(
            'SELECT t.TABLE_NAME, t.AUTO_INCREMENT, EXISTS ('
                . ' SELECT 1 FROM information_schema.COLUMNS c'
                . ' WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME'
                . " AND c.EXTRA LIKE '%auto_increment%'"
                . ") FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = $schema ORDER BY t.TABLE_NAME"
        )->fetch_all();
        $next = [];
        foreach ($rows as [$table, $autoIncrement, $hasCounter]) {
            $next[$table] = match (true) {
                $autoIncrement !== null => (int) $autoIncrement,
                (int) $hasCounter === 1 => 1,
                default => null,
            };
        }
        return $next;
    }

    private static function structureFile(string $database): string
    {
        return TestRun::varPath() . DIRECTORY_SEPARATOR . 'db-structure' . DIRECTORY_SEPARATOR . $database;
    }

    /** A hash of everything about the database's structure a test could change. */
    private static function structure(mysqli $mysqli, string $database): string
    {
        $mysqli->query('SET SESSION information_schema_stats_expiry = 0');
        $schema = "'" . $mysqli->real_escape_string($database) . "'";
        $queries = [
            // A table created without its own collation takes the database's.
            'SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME'
                . " FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = $schema",
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, CREATE_OPTIONS'
                . " FROM information_schema.TABLES WHERE TABLE_SCHEMA = $schema ORDER BY 1",
            'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE, COLUMN_TYPE,'
                . ' COLLATION_NAME, EXTRA, GENERATION_EXPRESSION'
                . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = $schema ORDER BY 1, 3",
            'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART, EXPRESSION,'
                . ' COLLATION, INDEX_TYPE, IS_VISIBLE'
                . " FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = $schema ORDER BY 1, 2, 3",
            'SELECT CONSTRAINT_NAME, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME,'
                . ' REFERENCED_COLUMN_NAME, ORDINAL_POSITION'
                . " FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = $schema ORDER BY 1, 2, 7",
            'SELECT CONSTRAINT_NAME, TABLE_NAME, UPDATE_RULE, DELETE_RULE, MATCH_OPTION'
                . " FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = $schema ORDER BY 1, 2",
            'SELECT CONSTRAINT_NAME, CHECK_CLAUSE'
                . " FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = $schema ORDER BY 1",
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT'
                . " FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = $schema ORDER BY 1",
            'SELECT TABLE_NAME, VIEW_DEFINITION'
                . " FROM information_schema.VIEWS WHERE TABLE_SCHEMA = $schema ORDER BY 1",
            'SELECT ROUTINE_NAME, ROUTINE_TYPE, ROUTINE_DEFINITION'
                . " FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = $schema ORDER BY 1",
            'SELECT EVENT_NAME, EVENT_DEFINITION'
                . " FROM information_schema.EVENTS WHERE EVENT_SCHEMA = $schema ORDER BY 1",
        ];
        $hash = hash_init('xxh128');
        foreach ($queries as $query) {
            hash_update($hash, json_encode($mysqli->query($query)->fetch_all(), JSON_THROW_ON_ERROR) . "\n");
        }
        return hash_final($hash);
    }

    /** Pull one CREATE TABLE out of sql/init.sql verbatim. */
    /**
     * Adds the columns a migration adds to the given tables. sql/init.sql is a snapshot
     * regenerated now and then, so a column added since is missing from the tables
     * boot() creates; this applies that migration's ADD statements as written.
     *
     * A column the table already has is skipped, so a test keeps working once
     * bin/dev/regenerate-init-sql.php brings that column into init.sql.
     *
     * @param list<string> $tables
     */
    public static function addMigrationColumns(string $version, array $tables): void
    {
        $migration = file_get_contents(dirname(__DIR__, 2) . "/sys/migrations/$version.sql");
        if ($migration === false) {
            throw new RuntimeException("Could not read sys/migrations/$version.sql");
        }

        foreach ($tables as $table) {
            $pattern = '/^ALTER TABLE `' . preg_quote($table, '/') . '` ADD (?:COLUMN )?`.*?;$/m';
            if (preg_match_all($pattern, $migration, $matches) === 0) {
                throw new RuntimeException("sys/migrations/$version.sql adds no column to $table");
            }
            foreach ($matches[0] as $statement) {
                if (
                    preg_match('/ ADD (?:COLUMN )?`([^`]+)`/', $statement, $column) === 1
                    && self::db()->rawQueryOne(
                        'SELECT 1 AS found FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                        [$table, $column[1]]
                    ) !== null
                ) {
                    continue;
                }
                self::db()->rawQuery($statement);
            }
        }

        // Column lists are cached across processes for a few seconds, keyed by table
        // name alone, so one read by an earlier test lacks the columns just added.
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    private static function schemaFor(string $table): string
    {
        $initSql = file_get_contents(dirname(__DIR__, 2) . '/sql/init.sql');
        if ($initSql === false) {
            throw new RuntimeException('Could not read sql/init.sql');
        }

        $pattern = '/^CREATE TABLE `' . preg_quote($table, '/') . '` \(.*?^\) ENGINE=[^;]*;/ms';
        if (preg_match($pattern, $initSql, $matches) !== 1) {
            throw new RuntimeException("sql/init.sql has no CREATE TABLE for $table");
        }

        return $matches[0];
    }
}
