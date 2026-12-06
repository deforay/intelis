<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-versions.php, run against a throwaway repository.
 *
 * The repository has a "stable" branch at 1.0.1 and a master at 1.0.2. Each
 * test breaks one rule and checks the script refuses it, or makes a harmless
 * change and checks the script accepts it.
 */
final class CheckVersionsTest extends TestCase
{
    private string $repo = '';

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir() . '/intelis-check-versions-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->repo . '/sys/migrations', 0700, true);
        mkdir($this->repo . '/app/system', 0700, true);

        $this->git('init', '-q', '-b', 'master');
        $this->setVersion('1.0.1');
        // Trailing spaces stay: a comparison that drops them reports a change that is not there.
        $this->write('sys/migrations/1.0.0.sql', "CREATE TABLE a (id INT);   \nINSERT INTO a VALUES (1);\n");
        $this->write('sys/migrations/1.0.1.sql', "ALTER TABLE a ADD b INT;\n");
        $this->commit('1.0.1');
        $this->git('branch', 'stable');

        $this->write('sys/migrations/1.0.1.sql', "ALTER TABLE a ADD b INT;\n-- END OF VERSION --\n");
        $this->setVersion('1.0.2');
        $this->write('sys/migrations/1.0.2.sql', "ALTER TABLE a ADD c INT;\n");
        $this->commit('1.0.2');
    }

    protected function tearDown(): void
    {
        if ($this->repo !== '' && is_dir($this->repo)) {
            exec('rm -rf ' . escapeshellarg($this->repo));
        }
    }

    public function testAConsistentRepositoryPasses(): void
    {
        [$code, $out, $err] = $this->check();

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('version 1.0.2', $out);
    }

    public function testARepositoryRightAfterAReleasePasses(): void
    {
        // Right after a release, master and stable hold the same version.
        [$code, , $err] = $this->check('master');

        self::assertSame(0, $code, $err);
    }

    public function testLineEndingsAndEndOfVersionMarkersAreNotChanges(): void
    {
        $this->write(
            'sys/migrations/1.0.0.sql',
            "CREATE TABLE a (id INT);   \r\nINSERT INTO a VALUES (1);\r\n"
            . "-- END OF VERSION --\r\n\r\n-- END OF VERSION --\r\n"
        );

        [$code, , $err] = $this->check();

        self::assertSame(0, $code, $err);
    }

    public function testMigrationsAreOrderedByVersionNotAsText(): void
    {
        // As text, 1.0.10 sorts before 1.0.9.
        $this->setVersion('1.0.10');
        $this->write('sys/migrations/1.0.9.sql', "SELECT 1;\n");
        $this->write('sys/migrations/1.0.10.sql', "SELECT 2;\n");

        [$code, , $err] = $this->check();

        self::assertSame(0, $code, $err);
    }

    public function testTheComposerVersionMustMatch(): void
    {
        $this->write('composer.json', json_encode(['version' => '1.0.3']));

        $this->assertRefused('composer.json says version 1.0.3');
    }

    public function testAMigrationNewerThanTheVersionIsRefused(): void
    {
        $this->write('sys/migrations/1.0.3.sql', "SELECT 1;\n");

        $this->assertRefused('The newest migration is sys/migrations/1.0.3.sql, and VERSION is 1.0.2');
    }

    public function testAVersionWithoutAMigrationIsRefused(): void
    {
        unlink($this->repo . '/sys/migrations/1.0.2.sql');

        $this->assertRefused('The newest migration is sys/migrations/1.0.1.sql, and VERSION is 1.0.2');
    }

    public function testTheVersionCannotGoBelowStable(): void
    {
        $this->setVersion('1.0.0');
        unlink($this->repo . '/sys/migrations/1.0.2.sql');
        unlink($this->repo . '/sys/migrations/1.0.1.sql');

        $this->assertRefused('VERSION is 1.0.0, lower than 1.0.1 on stable');
    }

    public function testTheMigrationOfTheStableVersionCannotChange(): void
    {
        $this->write('sys/migrations/1.0.1.sql', "ALTER TABLE a ADD b INT;\nALTER TABLE a ADD d INT;\n");

        $this->assertRefused('sys/migrations/1.0.1.sql changed after it shipped');
    }

    public function testAnOlderShippedMigrationCannotChange(): void
    {
        $this->write('sys/migrations/1.0.0.sql', "CREATE TABLE a (id INT);\nINSERT INTO a VALUES (1);\n");

        $this->assertRefused('sys/migrations/1.0.0.sql changed after it shipped');
    }

    public function testTheOpenMigrationCanChange(): void
    {
        $this->write('sys/migrations/1.0.2.sql', "ALTER TABLE a ADD c INT;\nALTER TABLE a ADD d INT;\n");

        [$code, , $err] = $this->check();

        self::assertSame(0, $code, $err);
    }

    public function testANewMigrationForAShippedVersionIsRefused(): void
    {
        $this->write('sys/migrations/0.9.9.sql', "SELECT 1;\n");

        $this->assertRefused('sys/migrations/0.9.9.sql is new, and named for a version labs already have');
    }

    public function testAShippedMigrationCannotBeDeleted(): void
    {
        unlink($this->repo . '/sys/migrations/1.0.0.sql');

        $this->assertRefused('sys/migrations/1.0.0.sql is on stable and missing here');
    }

    public function testAnUnreadableRefFails(): void
    {
        [$code, , $err] = $this->check('origin/stable');

        self::assertSame(1, $code);
        self::assertStringContainsString('Cannot read origin/stable', $err);
    }

    private function assertRefused(string $reason): void
    {
        [$code, , $err] = $this->check();

        self::assertSame(1, $code);
        self::assertStringContainsString($reason, $err);
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function check(string $ref = 'stable'): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                dirname(__DIR__, 3) . '/bin/build/check-versions.php',
                '--ref=' . $ref,
                '--root=' . $this->repo,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private function setVersion(string $version): void
    {
        $this->write('composer.json', json_encode(['version' => $version]));
        $this->write(
            'app/system/version.php',
            "<?php\n\ndefined('VERSION')\n    || define('VERSION', '{$version}');\n"
        );
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($this->repo . '/' . $path, $content);
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '-m', $message);
    }

    private function git(string ...$args): void
    {
        $command = 'git -C ' . escapeshellarg($this->repo);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec($command . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
