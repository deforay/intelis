---
description: The review process, standing invariants and pre-push checks every change to InteLIS is held to.
audience: [developer]
module: [all]
type: reference
reviewed: 2026-11-20
reviewed_against: 5.8.10
---
# Engineering standards

The bar this codebase is held to, and the review that enforces it.

## 1. Adversarial review

Run before pushing, not after somebody asks:

```bash
bin/dev/review                       # the branch against master; on master, the unpushed commits
bin/dev/review <commit-sha>          # one commit
bin/dev/review --uncommitted         # the working tree, before committing
bin/dev/review --uncommitted -- <path>...   # only these paths of the working tree
bin/dev/review --verify <...>        # add a second pass that tries to refute the first's findings
bin/dev/review --pending             # list commits not yet recorded as reviewed
bin/dev/review --since-last          # review the oldest pending commits, REVIEW_BATCH at a time
bin/dev/review --mark [sha]          # record a commit (default HEAD) as reviewed
bin/dev/review --floor <sha>         # count <sha> and every commit before it as reviewed
```

A finished review of commits records each commit in a ledger at
`$(git rev-parse --git-common-dir)/reviewed-commits.txt`. The ledger is per clone and never
committed. It is a set of commits, not a bookmark. A commit counts as reviewed only when its
own SHA or its patch-id is in the ledger, so a commit recorded out of order hides nothing
older. The patch-id depends only on the diff, so a commit stays reviewed when `git land`
squashes or rebases it. A refused,
failed or empty review records nothing. `--uncommitted` records nothing either, because it
reviews files rather than commits.

Pending means every commit after the floor that the ledger does not hold. Merge commits are
never pending. Use `--floor` once to accept the history before a given commit as reviewed.

The script prints the review again at the end on standard output. It also saves the review
in `$(git rev-parse --git-common-dir)/reviews/`, and keeps the newest `REVIEW_KEEP` files.

Settings come from the shell environment first, then from the untracked `.env`:

| Name | Description | Default |
|---|---|---|
| `REVIEW_AGENT` | The command line that runs the reviewer. The prompt is its last argument. | none, required |
| `REVIEW_AGENT_STDIN` | Set to `1` if the reviewer reads the prompt from standard input. | empty |
| `REVIEW_AGENT_FALLBACK`, `REVIEW_AGENT_FALLBACK_STDIN` | A second reviewer, used when the first is out of usage. | empty |
| `REVIEW_LIMIT_PATTERN` | The out-of-usage message, as a case-insensitive extended regex. | `usage limit\|rate limit\|quota` |
| `REVIEW_VERIFY` | Set to `1` to add `--verify` to every run. | `0` |
| `REVIEW_BATCH` | How many pending commits one `--since-last` run reviews. | `10` |
| `REVIEW_KEEP` | How many saved reviews to keep. | `50` |
| `REVIEW_LEDGER` | Where the ledger lives. | inside the git directory |

`tests/Unit/DevTools/ReviewScriptTest.php` runs the script against a stub reviewer. Run it
after any change to `bin/dev/review`.

`--verify` exists because one pass that both finds and reports has nothing pushing back on
it, and that is where the false positives are: a run of this once produced several
sentences resting on a claim about a function it had not opened. The second pass is given
the findings and one job — break them — and reports only what survives, with the file and
line that settles each. It doubles the cost of a run, so it is opt-in; `REVIEW_VERIFY=1`
in `.env` makes it the default.

The reviewing CLI is named by `$REVIEW_AGENT`, read from the shell environment, falling
back to the untracked `.env`. It is deliberately not written down here: the tool can be
swapped without editing anything, and no vendor name enters the repository. `REVIEW_AGENT`
is a command line rather than a bare binary, so a reviewer that wants a subcommand and one
that wants a flag are both a setting; set `REVIEW_AGENT_STDIN=1` for a reviewer that reads
its prompt from standard input. See `.env.example`.

`REVIEW_AGENT_FALLBACK` names a second reviewer for when the first is out of usage. The
script switches only when the first exits non-zero with a message matching
`REVIEW_LIMIT_PATTERN` (default `usage limit|rate limit|quota`), so a finding that mentions
a limit never triggers it, and the fallback then handles the verify pass too. The fallback
has to read the repository without prompting; a reviewer that cannot run `git diff` reviews
nothing. A reviewer that exits cleanly without printing anything on standard output counts
as not having reviewed, since some CLIs exit 0 after refusing a command they needed.

The review is a local step, not a CI job — the reviewing CLI is authenticated on your
machine. CI enforces the deterministic checks; this one is a discipline.

**The review brief** — single source of truth, extracted verbatim by the script, so it cannot drift:
> "You are reviewing a change to InteLIS, a PHP laboratory information system covering viral load, EID, COVID-19, TB, CD4, hepatitis and custom tests, deployed as a fleet of laboratory instances that sync to a central instance. Do not summarize the code. Find: (1) any query reaching test, patient or user data without the lab scope (`CommonService::labScopeWhere`, `labAdminScopeWhere`, `$_SESSION['labId']`), and any administrative write a restricted operator could reach on a cloud instance (`CommonService::isCloudLisNonAdmin`); (2) SQL built by concatenating request data instead of binding it; (3) anything that can silently lose entered data — a request save that writes result columns, two fields sharing one `name` in a form (PHP keeps the last, so the earlier value is discarded), an index misalignment across parallel POST arrays, a status update that nulls a column it did not intend to touch, or a delete of per-test rows (`tb_tests`, `covid19_tests`, `generic_test_results`) the user did not remove; (4) schema changes made anywhere but `sys/migrations/`, migrations that are not re-runnable on both fresh and upgraded installs, and a new migration without the matching version bump; (5) any place patient data or a lab identifier is taken from the request rather than from the credential or an explicit allowlist before reaching an API response or a remote payload; (6) user-visible strings that bypass the translation helpers, and output escaped with the wrong helper for its context — HTML body, HTML attribute, JS string, or grid tooltip; (7) a defect fixed in one country form while its siblings carry the same copy-pasted code; (8) tests that assert the happy path but would still pass if the invariant were deleted; (9) a change to what an API endpoint accepts or answers (a request field, a response field, an HTTP status, or who may call it) without the matching change to `docs/api/openapi.yaml` in the same diff. Carry the evidence: every claim about code names the file and line and quotes the line it rests on. If you cannot find the line that proves a claim, report the finding as UNVERIFIED and say what you looked for -- that is a third outcome alongside a finding and a clear, and it is always preferable to asserting on thin evidence. When a hand-maintained list is missing an entry, trace the whole path and report every entry it is missing, not the first. If the commit message or a comment already addresses a concern, say why that reasoning is insufficient rather than restating the concern. Report a defect outside the diff separately, not ranked among the diff's findings. Rank findings by consequence, not by feel: P1 is a lab losing data or being unable to upgrade, everything else starts at P2. If you find nothing in a category, say 'clear' -- don't pad, and never reach for a finding to avoid an empty category."

**Where the second opinion matters most:** anything touching lab scoping or the cloud-instance
admin gate, the result-entry and import paths, every migration, and the remote sync and API
surfaces. Routine CRUD does not need double review — don't ritualize it into overhead.

**Discipline rule:** the same bar applies to every change regardless of how it was written.
Nothing lands on "it runs". The tests and the review pass *are* the bar.

## 2. What counts as a finding

A defect with a failure scenario: concrete inputs or state, and the wrong output or lost data
that results. "This could be cleaner" is not a finding. A trade-off already recorded in the
docs is a rebuttal, not a fix.

Address or explicitly rebut every finding before merging. A rebuttal is a sentence saying why
the code is right, not silence.

## 3. Standing invariants

These are the rules the brief is derived from. They are here so a change can be checked
against them without running a review.

- **Lab scope.** Every read of test, patient or user data on a multi-lab instance goes
  through `labScopeWhere` / `labAdminScopeWhere`. A missing scope is a data-leak bug, not a
  style issue. One exception is deliberate: the patient search on the request forms, with the
  patient's request count and the lists of patient places, covers every clinic and lab, because
  patients move. `PatientsService::searchLimit()` keeps encrypted patient details within the
  user's own clinics and lab.
- **Schema changes live in `sys/migrations/`.** `sql/init.sql` is a seed for fresh installs
  and is not edited to change the schema; migrations replay on fresh installs too, so they
  must be re-runnable and must not assume an upgraded database. `init.sql` is never edited
  by hand. `php bin/dev/regenerate-init-sql.php` rebuilds it from the migrations, in a
  throwaway database, and its diff should show only what the migrations changed. A new migration means a
  version bump in `composer.json` and `app/system/version.php`, and `composer update --lock` so the
  lockfile hash stays current.
- **A shipped migration never changes.** A lab runs each migration once, so a statement
  added to a migration it has already run never reaches it. Put new statements in the
  migration for a version newer than the `stable` branch. `composer check-versions` fails
  when a migration on `stable` changed, or when the version and the newest migration disagree.
- **Request saves touch only the result fields their form shows.** Add/edit request
  helpers write request fields. Some country request forms also show a result section to
  users who may enter results; a save takes those results only from such a user, and never
  writes a result column or test row the form did not post (an absent field is left as it
  is, not blanked). The per-test tables (`tb_tests`, `covid19_tests`,
  `generic_test_results`) are audited like the forms, but a bad write there still means a
  manual repair from the audit trail.
- **One name per field.** Two controls sharing a `name` in one form means PHP keeps the last
  and silently discards the first. Same for a duplicate `id`, which quietly breaks the
  `#id` handler and `label[for]`.
- **Country forms are copies.** A defect found in one country's form is usually present in
  its siblings. Fix the family, not the instance.
- **An API change updates the spec in the same commit.** `docs/api/openapi.yaml` is the
  contract the mobile app and other API clients build against. A change to what an endpoint
  accepts or answers updates it in the same commit: a request field, a response field, an
  HTTP status, or who may call it. `OpenApiSpecCoverageTest` fails when a route or one of
  its methods has no spec entry, or when an endpoint behind the API token check lists no
  401. `ApiFetchResultsSpecTest` fails when a fetch-results endpoint sends a field its
  example row does not show, or the example shows one the endpoint does not send. Fields
  of other endpoints, and statuses, rest on the author and the review.
- **A password handed to MySQL is the weakest of the three ways to give it one.** MySQL reads
  option files before anything passed to it, and the precedence is command line > option file
  > environment. `setup_mysql_config()` writes `/root/.my.cnf` with a password on every
  machine, and these scripts run as root, so a password supplied in `MYSQL_PWD` is silently
  ignored in favour of that file's. Any script shelling out to `mysql`, `mysqldump`,
  `mysqladmin` or `mysqlcheck` with a password of its own passes `--no-defaults` as the
  **first** argument, or MySQL ignores the flag without saying so — and only when a password
  was actually supplied, since an empty one means the option file is the intended source. It
  always presents the same way: a credential that is definitely correct being refused, with
  nothing on screen to explain it. Three occurrences so far — db-tools 3.3.0, `db-backup.sh`,
  and `repair_html_escaped_db_password()`, where it left the repair unable to fire on the
  machines it was written for. Known and deliberately not fixed: the `SET PERSIST sql_mode`
  calls in `setup.sh` and `upgrade.sh`, where the same setting is also written to
  `mysqld.cnf` and the failure is printed rather than swallowed.
- **The runner disables foreign-key checks for the whole file.** `bin/migrate.php` issues
  `SET FOREIGN_KEY_CHECKS = 0` before the first statement and restores it after the last,
  so a `CREATE TABLE` naming a parent that is not there succeeds rather than failing with
  1824. Two things follow. A repair migration can carry the same `FOREIGN KEY` clauses
  `sql/init.sql` declares, and should, so a repaired install and a fresh one end up with
  the same table. And the constraint it creates is not validated against anything, so on
  an install that never had the parent it is a reference to a table that does not exist —
  check by hand what happens if that parent is later created. Testing such a statement
  through the `mysql` client instead of the runner reproduces the 1824 that the runner
  does not raise, which is a good way to reach the wrong conclusion.
- **Never copy a `COLLATE` clause out of `sql/init.sql` into a migration.** The seed is a
  MySQL 8 dump, so its definitions carry `COLLATE utf8mb4_0900_ai_ci` — a collation that
  exists only on MySQL 8, and fails with 1273 anywhere else. The floor is 8.0.13, which
  the functional indexes of 5.9.28 need, and every instance in the field meets it, but
  "may work and is not guaranteed" is not the same as "cannot be there", and a `CREATE TABLE` that fails takes the whole upgrade down with it.
  Leave the clause off and each server applies its own default for `utf8mb4`: a fresh
  MySQL 8 install still lands on exactly the collation the seed declares, and
  `composer db:collation` is what brings an installation into line.
- **Know which errors the runner swallows before writing a statement that may hit one.**
  1050, 1060, 1061, 1068, 1091 and 1826 are always benign and the migration continues.
  Two more are benign only in context: 1062 on a statement beginning `insert`, so a
  re-runnable seed row is safe but a data migration relying on a duplicate to stop is
  not, and 1146 on anything naming `audit_form_*`, left over from Audit Trail v2. Some
  messages are matched textually as well — "Duplicate column name", "Duplicate key name",
  "already exists". Anything else is counted as an error. The rest of that file
  still runs and what succeeded is committed, but `sc_version` is not advanced and no later
  migration runs. A statement that fails benignly is skipped silently while `sc_version`
  advances, so a data migration that quietly does nothing is the failure to think about,
  not just a hard stop.
- **An integration test that owns a database names it with `TestRun::database()`.** Two suites run
  against one MySQL here — a second terminal, or a watcher beside a manual run — and a
  fixed-name database is dropped and recreated underneath the other run, so the fixture is
  gone by the time the assertions read it. It presents as an intermittent failure that looks
  like a test-order bug and disappears on a re-run. `TestRun::database()` adds the run's id
  and the ParaTest worker number to the name. `tests/Support/MigrationRunnerFunctions`
  shares one database across the migration suites because the runner caches the schema name
  in a static. It takes that name from `TestRun::database()` too.
- **`mysqladmin ping` is not a credential check.** It answers "is the server alive", and
  answers yes when access is denied — which is why it is the right probe for "is MySQL up"
  and useless for "is this password correct". Test a password by running a statement.
- **User-visible strings are translatable** and escaped with the helper matching their output
  context.
- **Exports use OpenSpout.**
- **A caught error still has to reach someone.** `LegacyRequestHandler` discards the page
  buffer on a throw and rethrows without logging. `ErrorHandlerMiddleware` passes it to
  `ErrorResponseGenerator`, which renders the styled page
  for a browser, JSON for an AJAX caller, and logs both with an error ID the user can quote.
  A terminal `try/catch` that only logs bypasses all of that and returns a blank 200: the
  page looks like it worked. Rethrow, or handle it visibly (flash message plus redirect).
  Swallowing is only correct where the failure is genuinely optional, and that belongs in
  service code, not at the bottom of a page.
- **A page rethrows without logging.** The error handler logs the failure once, with the
  error ID, the line it came from, the failed SQL without its values, and the trace. A
  refused request (4xx) is logged as a warning. A page that logs and then rethrows writes
  the failure twice, and its copy has no error ID. To rethrow as another exception, pass
  the caught one as its previous, or the original message and line are lost. Do not
  write a catch that only rethrows: leave out the `try`. To add
  details to the log entry, such as the lab a request came from, use
  `SystemException::withLogContext()`. `composer check-page-rethrows` fails on a page
  that logs and rethrows. Service code that also runs from the command line logs its
  own failures: no error handler sees them there. Log `$e->getFile()`/`$e->getLine()`,
  never `__FILE__`/`__LINE__`: the latter records the catch, not the failure.

## 4. Before you push

- `composer test` green. It runs the suite in ParaTest, one worker per CPU core by
  default, about a minute with MySQL. `vendor/bin/phpunit` still runs it in one process, which is easier to debug.
- `php -l` clean on every changed PHP file.
- `composer check-invariants` and `composer check-di` clean.
- The Integration suite (`composer test -- --testsuite Integration`) needs a real MySQL.
  It skips itself when `INTELIS_TEST_DB_HOST` and `INTELIS_TEST_DB_USER` are unset, so a
  green `composer test` without them has not run it. CI runs it against MySQL.
- Name a test database with `TestRun::database('intelis_<what_it_tests>')`. The name
  then belongs to one run and one worker, so parallel workers and a second run on the
  same machine never drop each other's tables, and the run drops it when it ends. Write
  files under `VAR_PATH`, which is per run and removed the same way.
- Assert on what your own connection did, not on a server-wide counter. Another run
  on the same server moves those counters too.
- `bin/dev/review` run, and every finding addressed or rebutted.
- Shell scripts under `scripts/` run, not just read. `bash -n` proves syntax and nothing
  else. Use a privileged systemd container and stage the machine the way the fleet actually
  is — MySQL installed, `/root/.my.cnf` present, an installation under `/var/www/intelis` —
  then break the thing the script is supposed to handle and watch it handle it. Every MySQL
  credential bug above survived review and reading, and was found in the first minute of
  running the script on a machine configured like a lab's.
