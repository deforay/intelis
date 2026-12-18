<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * ensure_php_branch_security_floor from shared-functions.sh, run through bash
 * with every system command stubbed. Each stub writes what it was asked to a
 * log, so the test sees the order of the steps.
 */
final class PhpSecurityFloorSourceTest extends TestCase
{
    private string $dir;

    private const APT_STEPS = [
        'use_sury_repo php',
        'apt-get [update] [--allow-releaseinfo-change]',
        'apt-get [-o] [Dpkg::Options::=--force-confdef] [-o] [Dpkg::Options::=--force-confold]'
            . ' [install] [--only-upgrade] [-y]'
            . ' [php8.4] [php8.4-cli] [php8.4-mysql] [libapache2-mod-php8.4]',
    ];

    protected function setUp(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'php-floor');
        self::assertIsString($base);
        unlink($base);
        mkdir($base);
        $this->dir = (string) realpath($base);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * A server on the frozen Launchpad PPA never gets the fixed PHP from it,
     * so the PHP source moves to packages.sury.org before apt runs.
     */
    public function testAServerBelowTheFloorMovesToSuryBeforeApt(): void
    {
        [$rc, $log] = $this->floor(unfixed: true, suryRc: 0);

        $this->assertSame(0, $rc, 'The fix arrives from packages.sury.org.');
        $this->assertSame(
            self::APT_STEPS,
            $this->steps($log)
        );
    }

    public function testAKeyThatCannotBeAddedStillTriesTheCurrentSource(): void
    {
        [$rc, $log, $out] = $this->floor(unfixed: true, suryRc: 2);

        $this->assertSame(1, $rc, 'The frozen source has no fix, so the update stops.');
        $this->assertSame(
            self::APT_STEPS,
            $this->steps($log)
        );
        $this->assertStringContainsString('Could not add packages.sury.org for PHP', $out);
    }

    public function testAServerAtTheFloorKeepsItsSource(): void
    {
        [$rc, $log] = $this->floor(unfixed: false, suryRc: 0);

        $this->assertSame(0, $rc);
        $this->assertSame([], $this->steps($log), 'Nothing is changed when PHP already has the fix.');
    }

    /**
     * @return array{int, string, string}
     */
    private function floor(bool $unfixed, int $suryRc): array
    {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        self::assertSame(
            1,
            preg_match('/^ensure_php_branch_security_floor\(\) \{\n.*?^\}\n/ms', $shared, $match)
        );
        $log = $this->dir . '/log';
        $fixed = $this->dir . '/fixed';
        if (!$unfixed) {
            touch($fixed);
        }
        $script = 'LOG=' . escapeshellarg($log) . '; FIXED=' . escapeshellarg($fixed) . "\n"
            . <<<'BASH'
            # The servers' bash has mapfile. A Mac's bash 3.2 does not, so stand
            # in for the one form used: mapfile -t <name>.
            if ! type mapfile >/dev/null 2>&1; then
                mapfile() { local _l; eval "$2=()"; while IFS= read -r _l; do eval "$2+=(\"\$_l\")"; done; }
            fi
            print() { printf '%s\n' "$*"; }
            log_action() { :; }
            php_security_floor() { echo 8.4.27; }
            # Unfixed until apt installs from packages.sury.org.
            php_branch_unfixed() { [ -e "$FIXED" ] || echo php8.4-cli; }
            # Another branch's packages are installed too, and must not be upgraded.
            PKGS="installed:php8.4 installed:php8.4-cli installed:php8.4-mysql config-files:php8.4-gone"
            PKGS+=" installed:libapache2-mod-php8.4 installed:libapache2-mod-php8.5"
            PKGS+=" installed:php8.5-cli installed:php-common"
            # Answers only for the packages asked for, as dpkg-query does.
            dpkg-query() {
                local arg pkg
                for arg in "$@"; do
                    [[ "$arg" == -* ]] && continue
                    for pkg in $PKGS; do
                        # shellcheck disable=SC2053
                        [[ "${pkg#*:}" == $arg ]] && printf '%s %s\n' "${pkg%%:*}" "${pkg#*:}"
                    done
                done
            }
            apache_runs_stale_mod_php() { return 1; }
            php_fpm_runs_stale() { return 1; }
            systemctl() { return 1; }
            BASH
            . "\nuse_sury_repo() { echo \"use_sury_repo \$*\" >>\"\$LOG\";"
            . " [ $suryRc -ne 0 ] || touch \"\$LOG.sury\"; return $suryRc; }\n"
            . <<<'BASH'
            # Only packages.sury.org has the fixed PHP.
            apt-get() {
                # One bracket per argument, so joined arguments show.
                printf 'apt-get' >>"$LOG"; printf ' [%s]' "$@" >>"$LOG"; echo >>"$LOG"
                case " $* " in *" install "*) [ -e "$LOG.sury" ] && touch "$FIXED" ;; esac
                return 0
            }
            BASH
            . "\n" . $match[0] . 'ensure_php_branch_security_floor 8.4; echo "rc=$?"';
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        $out = implode("\n", $output);
        self::assertSame(1, preg_match('/rc=(\d+)$/', $out, $rc), $out);
        return [(int) $rc[1], is_file($log) ? (string) file_get_contents($log) : '', $out];
    }

    /**
     * @return list<string>
     */
    private function steps(string $log): array
    {
        return array_values(array_filter(explode("\n", $log)));
    }
}
