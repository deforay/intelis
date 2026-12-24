# Browser smoke checks

Run these checks by hand to confirm that nothing major broke. They are not part of CI.

The checks sign in, open the request grid of each module, save a snapshot from the audit trail
page, and sign out. A grid page fails when:

- the page redirects, for example to the password change page;
- the page answers with an HTTP error, or shows a PHP error;
- the grid shows its failure row, or is still loading after the timeout;
- a script on the page throws an error;
- any request from the page gets an answer of 500 or above;
- the app log gains a line at WARNING or above while the page loads.

A page that answers 403 is reported as `SKIP`: the module is switched off, or the user has no
access. The run fails when no grid is checked at all.

The audit trail check opens the audit trail of the first sample in the Viral Load grid, and clicks
its first Snapshot button twice:

- with `csv-cell.js`, the button must save a CSV file;
- without `csv-cell.js`, the button must show the "CSV export is not available" message.

It also fails on a script error, an answer of 500 or above, or a new line in the app log. It is
reported as `SKIP` only when the Viral Load grid has no rows, or a page answers 403.

## Run the checks

The checks need Node.js 22.12 or later, and Google Chrome.

1. Install the browser driver once, at the versions in `package-lock.json`:

   ```sh
   cd tests/Smoke
   npm ci
   ```

2. Run the checks with a user that can open every module:

   ```sh
   SMOKE_LOGIN=<login id> SMOKE_PASSWORD=<password> node smoke.cjs
   ```

The script starts PHP's built-in server on port 8765 and stops it at the end, also on Ctrl-C.
If the port is already in use, the script stops before it signs in. The server uses
`configs/config.production.php`, so it reads the same database as your local instance.

The user must have English as their language: the audit trail check compares the English message.

Sign in by hand once first if the user must change their password: the checks fail on that page.

The last line says `ALL PASSED`, or how many checks failed. The exit code is 0 when all checks pass.

## Settings

| Name | Description | Default |
|---|---|---|
| `SMOKE_LOGIN` | Login ID of the user to sign in as. | Required |
| `SMOKE_PASSWORD` | Password of that user. | Required |
| `SMOKE_BASE_URL` | URL of a running instance, such as `https://vlsm.test`. When set, the script does not start a server and does not read the app log. | Unset |
| `SMOKE_PORT` | Port for the built-in server. | `8765` |
| `APPLICATION_ENV` | Passed to the built-in server, which reads `configs/config.<APPLICATION_ENV>.php`. | `production` |
| `SMOKE_CHROME` | Path to the Chrome binary. | The macOS Google Chrome app |
| `SMOKE_SCREENSHOTS` | Folder for a screenshot of each grid page and the audit trail page. | Unset (no screenshots) |
| `SMOKE_TIMEOUT_MS` | Longest wait for one grid to load, in milliseconds. | `120000` |

## Limits

- PHP warnings and notices are not caught. `SystemService::debug()` removes them from
  `error_reporting()`, so they never reach the log.
- The app log in `var/logs/` is shared with your local instance. A request to that instance
  during a run can show up as a failure.
- The built-in server's log is written to `tests/Smoke/server.log`.

## Add a check

Add a page to the `GRIDS` list in `smoke.cjs` to check another request grid. For a new kind of
check, add a block in the main function. Use `settledGrid()` to wait for a grid, and never wait a
fixed time: a grid request on a large database can take 50 seconds.

## Check the pop-ups, tabs and menus

`controls.cjs` clicks and types in the pop-ups, tabs, dropdowns, filter panels, button groups, alerts
and tooltips of `public/assets/js/ui-controls.js`, and in the text box of `text-box.js`. It uses a page
of its own, so it needs no server, no login and no database.

```sh
node controls.cjs
```

Run it after each change to `ui-controls.js`. To run it in Firefox, set `SMOKE_FIREFOX` to
the path of Firefox. To compare with another script that has the same markup and calls, give its
path: `node controls.cjs path/to/other.js`.

## Crawl every page

`crawl.cjs` opens every page the side menu leads to, and the pages linked from the first row of
each list. It reports each fault, grouped by message:

- an answer of 400 or above, or no answer, to the page or to any request it makes;
- a script error, or a pop-up message;
- a PHP message on the page;
- a list that shows its failure row, or is still loading after the timeout;
- a menu button that does not open and close the side menu, on a wide screen or a phone;
- a new line at WARNING or above in the app log.

```sh
SMOKE_LOGIN=<login id> SMOKE_PASSWORD=<password> node crawl.cjs
```

Use a practice database with made-up samples. An edit page runs its scripts when it opens, and the
pictures show what is on the page. The crawl follows links only. It skips a link that names an
action, such as delete, approve or export.

The crawl opens only what the signed-in user sees. To reach every page, run it for each type of
install (`sc_user_type` in `system_config`: `vluser`, `remoteuser` and `standalone`). To reach the
manifest pages, sign in as a collection site user of an STS.

### Compare pictures before and after a change

1. Take the pictures before the change:

   ```sh
   CRAWL_SHOTS=/tmp/before node crawl.cjs
   ```

2. Make the change.
3. Take the pictures again and compare them:

   ```sh
   CRAWL_SHOTS=/tmp/after CRAWL_COMPARE=/tmp/before node crawl.cjs
   ```

The list shows how much of each picture differs, the largest first. Each page has three pictures:
`wide`, `mini` (the side menu closed) and `phone`. The log and activity pages always differ,
because each visit adds rows to them.

| Name | Description | Default |
|---|---|---|
| `CRAWL_SHOTS` | Folder to save the pictures in. The run deletes the pictures already there. | Unset: no pictures |
| `CRAWL_COMPARE` | Folder of an earlier run to compare with. Needs `CRAWL_SHOTS`. | Unset |
| `CRAWL_WORKERS` | Pages open at the same time. Set `PHP_CLI_SERVER_WORKERS` to at least twice this. | `3` |
| `CRAWL_MAX` | Most pages to open. | `400` |

The settings above that start with `SMOKE_` apply too, except `SMOKE_SCREENSHOTS`.
