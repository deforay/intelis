# bin/ scripts

This page is the standard for every script under `bin/`. `tests/Unit/DevTools/BinScriptsTest.php` enforces the parts a test can check. Read it before you add a script or change one.

To see what is here, run:

```bash
php bin/help.php              # the scripts operators run
php bin/help.php all          # every script
php bin/help.php <word>       # scripts whose name or summary contains <word>
php bin/<script>.php --help   # one script's full description
```

## Layout

| Folder | What goes there |
|---|---|
| `bin/` | Scripts that run on lab servers: from the scheduler, from `intelis`, or by an operator. |
| `bin/setup/` | Steps of installing or configuring an instance. |
| `bin/build/` | Quality checks and release tools. CI and `composer qc` run them. They never run on a lab server. |
| `bin/dev/` | Tools for a developer's machine. They never run on a lab server. |
| `bin/smart-connect/`, `bin/external/` | Machine-run dispatchers for one subsystem. |
| `bin/lib/` | Shared helpers. `help.php` holds the `--help` helper and the script index. |
| `bin/hooks/` | Git hooks. `bin/install-hooks.sh` installs them. |

One-time data repairs do not go in `bin/`. They go in `run-once/`.

## A new PHP script

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Removes expired download grants from the database.
 *
 * Runs every hour from sys/cron/ScheduledTasks.php. Safe to run again: a
 * second run finds nothing to remove.
 *
 * Usage:
 *   php bin/prune-download-grants.php             remove expired grants
 *   php bin/prune-download-grants.php --dry-run   count them, remove nothing
 */

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(CLI\ERROR);
}

// ... the script
```

A script in a subfolder of `bin/` requires `__DIR__ . '/../lib/help.php'` and `__DIR__ . '/../../bootstrap.php'`.

Then add the script to `bin_help_category_map()` in `bin/lib/help.php`.

## Rules

1. **Start with the description.** The first line of the leading `/** */` block is the summary that `bin/help.php` shows. Start it with a verb. Keep it under 80 characters. Do not start it with the script's name.
2. **Answer `--help` before bootstrap.** Call `bin_help_if_requested(__FILE__)` before `require_once ... bootstrap.php`. Then `--help` works on a machine whose database or `.env` is broken, which is when an operator needs it most. A script that never reads `--help` runs when someone asks it for help.
3. **Put the script in the index.** Add it to `bin_help_category_map()` under one of the categories below. Remove its entry when you delete the script.
4. **Refuse to run outside the command line.** Exit with `CLI\ERROR` when `PHP_SAPI` is not `cli`.
5. **Preview before writing.** A script that changes data takes `--dry-run`, which reports what it would change and changes nothing. A script that deletes data refuses to run without an argument that names what to delete. `bin/clear-logs.php` is the model.
6. **Say whether it is safe to run twice.** Most scripts are. If yours is not, say why in the description and guard against the second run.
7. **Cap every file you write.** A log or report that only grows fills a lab server's disk. Keep a fixed number of files, or overwrite one.
8. **Print plain output.** Say what happened in words and counts: "Removed 12 expired grants." Do not print stack traces or raw arrays to an operator.
9. **Ask operators carefully, never ask the scheduler.** A script an operator runs checks each answer and asks again when it is wrong, and hides passwords as they are typed. A script the scheduler runs never asks anything.

## Categories

| Category | Use it for |
|---|---|
| Scheduled (cron) | Scripts that `sys/cron/ScheduledTasks.php` runs. |
| Sync & remote | Talking to the central server (STS). |
| Setup & install | Installing or configuring an instance. |
| Database & migrations | Schema changes, schema repair, run-once bookkeeping. |
| Maintenance | Cleanup and repair an operator runs when needed. |
| Admin one-shots | Single tasks for an operator: create a user, reset a password. |
| Ops | Is this instance working: health, preflight, diagnostics. |
| Subsystems | Dispatchers that another program starts. Hidden from the default list. |
| Build & release | Quality checks and release tools. Hidden from the default list. |
| Dev tools | Developer-machine helpers. Hidden from the default list. |
| Help | `bin/help.php` itself. |

## Shell scripts

Start a shell script with a comment block, and print that block for `--help` before anything else runs:

```bash
#!/usr/bin/env bash
#
# Removes expired download grants from the database.
#
# Usage: bin/prune-download-grants [--dry-run]
set -euo pipefail

case "${1:-}" in
    -h|--help) awk 'NR == 1 { next } !/^#/ { exit } { sub(/^# ?/, ""); print }' "$0"; exit 0 ;;
esac
```

## Scripts that do not meet rule 2 yet

Most scripts written before this page do not answer `--help` before bootstrap. `BinScriptsTest::LEGACY` lists them. When you change one of them for any reason, add the two `bin_help_if_requested` lines in the same commit and remove the script from `LEGACY`. The test fails if a script on the list already meets the rule, so the list only gets shorter. Never add a script to it.

## What the test checks

`tests/Unit/DevTools/BinScriptsTest.php` fails when:

- a script under `bin/` is missing from `bin_help_category_map()`, or the map names a script that is gone
- the map uses a category that `bin_help_categories()` does not declare
- a script has no description
- a script outside `LEGACY` does not call `bin_help_if_requested()` before bootstrap
- a script on `LEGACY` already meets rule 2, or no longer exists
- `--help` on a script that meets rule 2 exits non-zero or prints something other than its description
