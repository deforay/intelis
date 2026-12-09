<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;

/**
 * bin/dev/review, run through bash in a throwaway repository against a stub reviewer.
 *
 * The script decides what counts as reviewed, and a pre-push warning trusts its ledger. Each
 * test here pins one promise it makes: what it sends the reviewer, what it records, and what
 * it refuses to record.
 */
final class ReviewScriptTest extends TestCase
{
    private const BRIEF = 'STANDING-BRIEF-MARKER find defects';

    private string $dir = '';
    private string $repo = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/intelis-review-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->repo = $this->dir . '/repo';
        mkdir($this->repo . '/bin/dev', 0700, true);
        mkdir($this->repo . '/docs', 0700, true);
        mkdir($this->dir . '/calls', 0700, true);
        mkdir($this->dir . '/tmp', 0700, true);

        copy(dirname(__DIR__, 3) . '/bin/dev/review', $this->repo . '/bin/dev/review');
        chmod($this->repo . '/bin/dev/review', 0755);
        file_put_contents(
            $this->repo . '/docs/engineering-standards.md',
            "# Standards\n\n**The review brief** — extracted:\n> \"" . self::BRIEF . "\"\n"
        );
        file_put_contents($this->dir . '/plan', '');
        $this->writeStub();

        $this->git('init', '-q', '-b', 'master');
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'initial');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testHelpNeedsNoConfiguration(): void
    {
        [$code, $out] = $this->review(['--help'], ['REVIEW_AGENT' => '']);

        self::assertSame(0, $code);
        self::assertStringContainsString('--since-last', $out);
        self::assertStringNotContainsString('set -euo', $out);
        self::assertSame(0, $this->callCount());
    }

    public function testAMistypedOptionIsRefusedRatherThanReviewedAsACommit(): void
    {
        [$code, , $err] = $this->review(['--since-lst']);

        self::assertSame(2, $code);
        self::assertStringContainsString('Unknown option: --since-lst', $err);
        self::assertSame(0, $this->callCount());
    }

    public function testAnUnknownCommitIsRefused(): void
    {
        [$code, , $err] = $this->review(['deadbeef']);

        self::assertSame(2, $code);
        self::assertStringContainsString('Not a commit', $err);
        self::assertSame(0, $this->callCount());
    }

    public function testReviewingACommitSendsTheBriefAndRecordsTheCommit(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok P2 something');

        [$code, $out] = $this->review([$sha]);

        self::assertSame(0, $code, $out);
        $prompt = $this->prompt(1);
        self::assertStringContainsString(self::BRIEF, $prompt);
        self::assertStringContainsString("git show $sha", $prompt);
        self::assertSame([$sha], $this->ledgerShas());
        // The verdict is the tail of stdout, so a captured run ends with the review.
        self::assertStringEndsWith('P2 something', trim(explode('Saved:', $out)[0]));
    }

    public function testTheCommandLineIsWordSplitAndThePromptIsTheLastArgument(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok fine');

        $this->review([$sha], ['REVIEW_AGENT' => $this->stub() . ' primary --flag']);

        self::assertSame("primary\n--flag", trim((string) file_get_contents($this->dir . '/calls/1.args')));
    }

    public function testAReviewerThatReadsStdinGetsThePromptThere(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok fine');

        [$code] = $this->review([$sha], ['REVIEW_AGENT' => $this->stub(), 'REVIEW_AGENT_STDIN' => '1']);

        self::assertSame(0, $code);
        self::assertStringContainsString(self::BRIEF, $this->prompt(1));
    }

    public function testTheLedgerIsASetSoAnOutOfOrderMarkHidesNothing(): void
    {
        $older = $this->commit('a');
        $middle = $this->commit('b');
        $newest = $this->commit('c');

        $this->review(['--mark', $newest]);
        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString(substr($older, 0, 7), $out);
        self::assertStringContainsString(substr($middle, 0, 7), $out);
        self::assertStringNotContainsString(substr($newest, 0, 7), $out);
    }

    public function testACommitAmendedAwayAfterItWasRecordedHidesNothing(): void
    {
        $base = trim($this->git('rev-parse', 'HEAD'));
        $this->review(['--floor', $base]);
        $older = $this->commit('a');
        $recorded = $this->commit('b');
        $this->review(['--mark', $recorded]);
        file_put_contents($this->repo . '/b.txt', 'changed after it was recorded');
        $this->git('commit', '-q', '-a', '--amend', '-m', 'b amended');
        $amended = trim($this->git('rev-parse', 'HEAD'));

        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString(trim($this->git('rev-parse', '--short', $older)), $out);
        self::assertStringContainsString(trim($this->git('rev-parse', '--short', $amended)), $out);
    }

    public function testACommitReviewedBeforeLandingStaysReviewedWhenLandingRewritesIt(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        $reviewed = $this->commit('a');
        $this->plan('ok fine');
        $this->review([$reviewed]);

        // A squash merge: same diff, new SHA, the PR number added to the subject.
        $this->git('commit', '-q', '--amend', '-m', 'add a (#5)');
        $landed = trim($this->git('rev-parse', 'HEAD'));
        [, $out] = $this->review(['--pending']);

        self::assertNotSame($reviewed, $landed);
        self::assertStringContainsString('Nothing pending', $out);
    }

    public function testACommitWhoseDiffChangedAfterTheReviewIsPendingAgain(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        $reviewed = $this->commit('a');
        $this->plan('ok fine');
        $this->review([$reviewed]);

        file_put_contents($this->repo . '/a.txt', 'changed after the review');
        $this->git('commit', '-q', '-a', '--amend', '-m', 'add a');
        $changed = trim($this->git('rev-parse', 'HEAD'));
        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString(trim($this->git('rev-parse', '--short', $changed)), $out);
    }

    public function testAWhitespaceChangeInsideAStringIsPendingAgain(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        file_put_contents($this->repo . '/out.php', "<?php echo \"not detected\";\n");
        $this->git('add', 'out.php');
        $this->git('commit', '-q', '-m', 'print a result');
        $this->plan('ok fine');
        $this->review([trim($this->git('rev-parse', 'HEAD'))]);

        file_put_contents($this->repo . '/out.php', "<?php echo \"notdetected\";\n");
        $this->git('commit', '-q', '-a', '--amend', '-m', 'print a result');
        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString('print a result', $out);
    }

    public function testAReaderThatGoesAwayLosesNeitherTheReviewNorTheRecord(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok A-FINISHED-REVIEW');

        $pipes = [];
        $proc = proc_open(
            ['bash', $this->repo . '/bin/dev/review', $sha],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repo,
            $this->env()
        );
        self::assertIsResource($proc);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);

        self::assertSame([$sha], $this->ledgerShas());
        $saved = glob($this->repo . '/.git/reviews/*.md') ?: [];
        self::assertCount(1, $saved);
        self::assertStringContainsString('A-FINISHED-REVIEW', (string) file_get_contents($saved[0]));
    }

    public function testTheFloorAcceptsEverythingBeforeIt(): void
    {
        $this->commit('a');
        $floor = $this->commit('b');
        $after = $this->commit('c');

        $this->review(['--floor', $floor]);
        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString(substr($after, 0, 7), $out);
        self::assertStringNotContainsString(substr($floor, 0, 7), $out);
        self::assertStringContainsString('(1, oldest first)', $out);
    }

    public function testSinceLastRecordsWhatItReadEvenWhenHeadMovesDuringTheReview(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        $read = $this->commit('a');
        // The stub lands a commit mid-review, as a parallel session would.
        $this->plan('commit');

        [$code, $out] = $this->review(['--since-last']);

        self::assertSame(0, $code, $out);
        $landed = trim($this->git('rev-parse', 'HEAD'));
        self::assertNotSame($read, $landed);
        self::assertSame([$read], $this->ledgerShas());
    }

    public function testANewLedgerKeepsTheWindowItStartedWithWhenCommitsLandDuringTheReview(): void
    {
        $shas = [];
        for ($i = 0; $i < 12; $i++) {
            $shas[] = $this->commit("w$i");
        }
        // Window: the last 10 commits. The first review reads one, while two more land.
        $this->plan('commit2');

        [$code, $out] = $this->review(['--since-last'], ['REVIEW_BATCH' => '1']);

        self::assertSame(0, $code, $out);
        self::assertSame([$shas[2]], $this->ledgerShas());
        [, $pending] = $this->review(['--pending']);
        self::assertStringContainsString(substr($shas[3], 0, 7), $pending);
    }

    public function testOnAShortHistoryTheRootStaysPendingUntilReviewed(): void
    {
        $root = trim($this->git('rev-parse', 'HEAD'));
        $child = $this->commit('a');
        $this->plan('ok fine');

        $this->review([$child]);
        [, $out] = $this->review(['--pending']);

        self::assertStringContainsString('  ' . trim($this->git('rev-parse', '--short', $root)) . '  initial', $out);
        self::assertStringNotContainsString(substr($child, 0, 7), $out);
    }

    public function testSinceLastHandlesABacklogLargerThanAPipeBuffer(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        // 14,000 commits: their SHAs overflow a pipe buffer, and their patch-ids (about 1.1 MB)
        // overflow the environment on macOS and Linux alike. fast-import makes them quickly.
        $parent = trim($this->git('rev-parse', 'HEAD'));
        $stream = '';
        for ($i = 1; $i <= 14000; $i++) {
            $message = "c$i";
            // Each commit changes a file: a commit with no diff has no patch-id.
            $stream .= "commit refs/heads/master\ncommitter T <t@example.invalid> 1700000000 +0000\n"
                . 'data ' . strlen($message) . "\n$message\n" . ($i === 1 ? "from $parent\n" : '')
                . 'M 644 inline counter.txt' . "\ndata " . strlen($message) . "\n$message\n\n";
        }
        file_put_contents($this->dir . '/stream', $stream);
        [$code, , $err] = $this->exec(
            ['sh', '-c', 'git fast-import --quiet --force < ' . escapeshellarg($this->dir . '/stream')],
            $this->repo
        );
        self::assertSame(0, $code, $err);
        $this->git('reset', '-q', '--hard', 'master');
        $first = explode("\n", trim($this->git('rev-list', '--reverse', "$parent..HEAD")))[0];
        $this->plan('ok fine');

        [$code, $out, $err] = $this->review(['--since-last'], ['REVIEW_BATCH' => '1']);

        self::assertSame(0, $code, $out . $err);
        self::assertSame([$first], $this->ledgerShas(), $out . $err);
        self::assertStringContainsString('13999 more commit(s) pending', $out);
    }

    public function testSinceLastReadsOneBatchAndSaysHowManyRemain(): void
    {
        $this->review(['--floor', trim($this->git('rev-parse', 'HEAD'))]);
        $shas = [];
        for ($i = 0; $i < 5; $i++) {
            $shas[] = $this->commit("f$i");
        }
        $this->plan('ok fine');

        [$code, $out] = $this->review(['--since-last'], ['REVIEW_BATCH' => '2']);

        self::assertSame(0, $code, $out);
        self::assertSame(array_slice($shas, 0, 2), $this->ledgerShas());
        self::assertStringContainsString('3 more commit(s) pending', $out);
    }

    public function testAFailedReviewRecordsNothing(): void
    {
        $sha = $this->commit('a');
        $this->plan('fail');

        [$code] = $this->review([$sha]);

        self::assertSame(1, $code);
        self::assertSame([], $this->ledgerShas());
    }

    public function testAReviewerThatPrintsNoReviewHasNotReviewed(): void
    {
        $sha = $this->commit('a');
        $this->plan('empty');

        [$code, , $err] = $this->review([$sha]);

        self::assertSame(1, $code);
        self::assertStringContainsString('without printing a review', $err);
        self::assertSame([], $this->ledgerShas());
    }

    public function testAReviewerThatCannotRunCommandsHasNotReviewed(): void
    {
        $sha = $this->commit('a');
        $this->plan('broken UNVERIFIED: I could not read the commit.');

        [$code, , $err] = $this->review([$sha]);

        self::assertSame(1, $code);
        self::assertStringContainsString('could not run commands', $err);
        self::assertSame([], $this->ledgerShas());
    }

    public function testAVerdictThatRepeatsTheErrorLineDoesNotHideIt(): void
    {
        $sha = $this->commit('a');
        $this->plan('broken ERROR tools::router: error=failed to spawn the command runner');

        [$code, , $err] = $this->review([$sha]);

        self::assertSame(1, $code);
        self::assertStringContainsString('could not run commands', $err);
        self::assertSame([], $this->ledgerShas());
    }

    public function testAReviewThatQuotesTheFailureWordsStillCounts(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok The installer reports "failed to spawn" and the caller ignores it.');

        [$code] = $this->review([$sha]);

        self::assertSame(0, $code);
        self::assertSame([$sha], $this->ledgerShas());
    }

    public function testAReviewerThatQuotesTheFailureWordsInItsCommandOutputStillReviewed(): void
    {
        $sha = $this->commit('a');
        $this->plan('transcript No defects found.');

        [$code] = $this->review([$sha]);

        self::assertSame(0, $code);
        self::assertSame([$sha], $this->ledgerShas());
    }

    public function testTheFallbackTakesOverOnlyWhenTheFirstIsOutOfUsage(): void
    {
        $sha = $this->commit('a');
        $this->plan('limit', 'ok from fallback');

        [$code, $out] = $this->review([$sha], ['REVIEW_AGENT_FALLBACK' => $this->stub() . ' fallback']);

        self::assertSame(0, $code, $out);
        self::assertSame('fallback', $this->who(2));
        self::assertStringContainsString('from fallback', $out);
        self::assertSame([$sha], $this->ledgerShas());
    }

    public function testAFailureThatIsNotAUsageLimitDoesNotSwitchReviewers(): void
    {
        $sha = $this->commit('a');
        $this->plan('fail', 'ok from fallback');

        [$code] = $this->review([$sha], ['REVIEW_AGENT_FALLBACK' => $this->stub() . ' fallback']);

        self::assertSame(1, $code);
        self::assertSame(1, $this->callCount());
        self::assertSame([], $this->ledgerShas());
    }

    public function testTheVerifyPassIsGivenTheFindingsToRefute(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok FINDING-ONE', 'ok FINDING-ONE survives');

        [$code, $out] = $this->review(['--verify', $sha]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('REFUTE', $this->prompt(2));
        self::assertStringContainsString('FINDING-ONE', $this->prompt(2));
        self::assertStringContainsString('after the refutation pass', $out);
        self::assertSame([$sha], $this->ledgerShas());
    }

    public function testAFailedVerifyPassKeepsTheFirstReviewAndRecordsNothing(): void
    {
        $sha = $this->commit('a');
        $this->plan('ok FINDING-ONE', 'fail');

        [$code, $out] = $this->review(['--verify', $sha]);

        self::assertSame(1, $code);
        self::assertStringContainsString('findings are unverified', $out);
        self::assertStringContainsString('FINDING-ONE', $out);
        self::assertSame([], $this->ledgerShas());
    }

    public function testOnMasterTheDefaultReviewsTheUnpushedCommits(): void
    {
        $this->pushToOrigin();
        $unpushed = $this->commit('a');
        $this->plan('ok fine');

        [$code, $out] = $this->review([]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString(substr($unpushed, 0, 7), $this->prompt(1));
        self::assertSame([$unpushed], $this->ledgerShas());
    }

    public function testOnMasterLevelWithUpstreamThereIsNothingToReview(): void
    {
        $this->commit('a');
        $this->pushToOrigin();

        [$code, $out] = $this->review([]);

        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing to review', $out);
        self::assertSame(0, $this->callCount());
    }

    public function testACleanWorkingTreeIsNotSentForReview(): void
    {
        [$code, $out] = $this->review(['--uncommitted']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing to review', $out);
        self::assertSame(0, $this->callCount());
    }

    public function testUncommittedPathsLimitTheScopeAndRecordNothing(): void
    {
        file_put_contents($this->repo . '/mine.php', "<?php\n");
        file_put_contents($this->repo . '/theirs.php', "<?php\n");
        $this->plan('ok fine');

        [$code, $out] = $this->review(['--uncommitted', '--', 'mine.php']);

        self::assertSame(0, $code, $out);
        $prompt = $this->prompt(1);
        self::assertStringContainsString('mine.php', $prompt);
        self::assertStringNotContainsString('theirs.php', $prompt);
        self::assertSame([], $this->ledgerShas());
    }

    public function testParallelMarksLoseNothingAndWriteOneFloor(): void
    {
        $shas = [];
        for ($i = 0; $i < 6; $i++) {
            $shas[] = $this->commit("p$i");
        }

        $procs = [];
        foreach ($shas as $sha) {
            $procs[] = $this->start(['--mark', $sha]);
        }
        foreach ($procs as [$proc, $pipes]) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($proc);
        }

        $recorded = $this->ledgerShas();
        sort($recorded);
        $expected = $shas;
        sort($expected);
        self::assertSame($expected, $recorded);
        self::assertSame(1, substr_count($this->ledger(), "#floor\t"));
    }

    public function testAReviewThatCannotBeSavedIsPrintedButNotRecorded(): void
    {
        $sha = $this->commit('a');
        // A file where the archive folder should be: mkdir fails.
        file_put_contents($this->repo . '/.git/reviews', 'not a folder');
        $this->plan('ok UNSAVED-REVIEW');

        [$code, $out] = $this->review([$sha]);

        self::assertSame(1, $code);
        self::assertStringContainsString('UNSAVED-REVIEW', $out);
        self::assertStringContainsString('Could not save', $out);
        self::assertSame([], $this->ledgerShas());
    }

    public function testSavedReviewsAreCapped(): void
    {
        $archive = $this->repo . '/.git/reviews';
        mkdir($archive);
        for ($i = 0; $i < 6; $i++) {
            file_put_contents(sprintf('%s/20200101T00000%dZ-1-old.md', $archive, $i), 'old');
        }
        $sha = $this->commit('a');
        $this->plan('ok KEPT-REVIEW');

        $this->review([$sha], ['REVIEW_KEEP' => '3']);

        $files = glob($archive . '/*.md') ?: [];
        self::assertCount(3, $files);
        $newest = array_values(array_filter($files, static fn (string $f): bool => !str_contains($f, '-old.md')));
        self::assertCount(1, $newest);
        self::assertStringContainsString('KEPT-REVIEW', (string) file_get_contents($newest[0]));
        self::assertFileDoesNotExist($archive . '/20200101T000000Z-1-old.md');
    }

    // -----------------------------------------------------------------------------------------

    /**
     * The stub reviewer. Each call takes the next line of the plan file:
     *   ok <text>  print <text> as the review
     *   empty      print nothing on stdout and exit 0, as a reviewer refused a command does
     *   broken <text>  print <text> as the review and exit 0, after a stderr line saying it
     *              could not run a command, as a reviewer missing its command runner does
     *   transcript <text>  print <text> as the review and exit 0, after command output on
     *              stderr that quotes the failure words, as a reviewer reading this script does
     *   fail       exit 1
     *   limit      exit 1 with a usage-limit message
     *   commit[N]  land N commits (default 1) in the repository, then review
     */
    private function writeStub(): void
    {
        $script = <<<'BASH'
            #!/usr/bin/env bash
            set -eu
            dir="$(cd "$(dirname "$0")" && pwd)"
            n=$(( $(ls "$dir/calls" | grep -c '\.prompt$' || true) + 1 ))
            if [ "${STUB_STDIN:-}" = "1" ] || [ $# -eq 0 ]; then
                prompt="$(cat)"
                : > "$dir/calls/$n.args"
                for a in "$@"; do printf '%s\n' "$a" >> "$dir/calls/$n.args"; done
            else
                prompt="${@: -1}"
                : > "$dir/calls/$n.args"
                while [ $# -gt 1 ]; do printf '%s\n' "$1" >> "$dir/calls/$n.args"; shift; done
            fi
            printf '%s' "$prompt" > "$dir/calls/$n.prompt"
            head -1 "$dir/calls/$n.args" > "$dir/calls/$n.who"
            step="$(sed -n "${n}p" "$dir/plan")"
            case "$step" in
                ok\ *)  echo "reading..." >&2; echo "${step#ok }" ;;
                empty)  echo "a command was refused" >&2 ;;
                broken\ *) echo "ERROR tools::router: error=failed to spawn the command runner" >&2
                        echo "${step#broken }" ;;
                transcript\ *)
                        echo "exec sed -n 1,20p bin/dev/review" >&2
                        echo "REVIEW_BROKEN_PATTERN='failed to spawn|Unable to run command:'" >&2
                        echo "    echo \"ERROR tools::router: error=failed to spawn\" >&2" >&2
                        echo " Unable to run command: quoted in a diff" >&2
                        echo "${step#transcript }" ;;
                fail)   echo "boom" >&2; exit 1 ;;
                limit)  echo "You have hit your usage limit." >&2; exit 1 ;;
                commit*) k="${step#commit}"; k="${k:-1}"
                        while [ "$k" -gt 0 ]; do
                            echo x >> "$dir/repo/landed"; git -C "$dir/repo" add landed
                            git -C "$dir/repo" commit -q -m landed; k=$((k - 1))
                        done
                        echo "reviewed" ;;
                *)      echo "reviewed" ;;
            esac
            BASH;
        file_put_contents($this->stub(), $script);
        chmod($this->stub(), 0755);
    }

    private function stub(): string
    {
        return $this->dir . '/stub';
    }

    private function plan(string ...$steps): void
    {
        file_put_contents($this->dir . '/plan', implode("\n", $steps) . "\n");
    }

    private function prompt(int $n): string
    {
        return (string) file_get_contents($this->dir . "/calls/$n.prompt");
    }

    private function who(int $n): string
    {
        return trim((string) file_get_contents($this->dir . "/calls/$n.who"));
    }

    private function callCount(): int
    {
        return count(glob($this->dir . '/calls/*.prompt') ?: []);
    }

    private function ledger(): string
    {
        $file = $this->repo . '/.git/reviewed-commits.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** @return list<string> */
    private function ledgerShas(): array
    {
        $shas = [];
        foreach (explode("\n", $this->ledger()) as $line) {
            if ($line !== '' && $line[0] !== '#') {
                $shas[] = explode("\t", $line)[0];
            }
        }

        return $shas;
    }

    private function commit(string $name): string
    {
        file_put_contents($this->repo . "/$name.txt", $name);
        $this->git('add', "$name.txt");
        $this->git('commit', '-q', '-m', "add $name");

        return trim($this->git('rev-parse', 'HEAD'));
    }

    private function pushToOrigin(): void
    {
        $origin = $this->dir . '/origin.git';
        if (!is_dir($origin)) {
            $this->exec(['git', 'init', '-q', '--bare', $origin], $this->dir);
            $this->git('remote', 'add', 'origin', $origin);
        }
        $this->git('push', '-q', '-u', 'origin', 'master');
    }

    /** @return array<string, string> */
    private function env(array $overrides = []): array
    {
        return array_merge([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->dir,
            'TMPDIR' => $this->dir . '/tmp',
            'LC_ALL' => 'C',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.invalid',
            'REVIEW_AGENT' => $this->stub() . ' primary',
        ], $overrides);
    }

    private function git(string ...$args): string
    {
        [$code, $out, $err] = $this->exec(['git', ...$args], $this->repo);
        self::assertSame(0, $code, 'git ' . implode(' ', $args) . ": $err");

        return $out;
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function review(array $args, array $env = []): array
    {
        if (($env['REVIEW_AGENT_STDIN'] ?? '') === '1') {
            $env['STUB_STDIN'] = '1';
        }

        return $this->exec(['bash', $this->repo . '/bin/dev/review', ...$args], $this->repo, $env);
    }

    /**
     * @param list<string> $args
     * @return array{resource, array<int, resource>}
     */
    private function start(array $args): array
    {
        $pipes = [];
        $proc = proc_open(
            ['bash', $this->repo . '/bin/dev/review', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repo,
            $this->env()
        );
        self::assertIsResource($proc);

        return [$proc, $pipes];
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function exec(array $command, string $cwd, array $env = []): array
    {
        $pipes = [];
        $proc = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $this->env($env)
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $out, $err];
    }
}
