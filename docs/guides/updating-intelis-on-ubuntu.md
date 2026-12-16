---
description: Update an InteLIS machine on Ubuntu to the current release with the intelis command.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-16
reviewed_against: 5.9.19
---
# Update InteLIS on Ubuntu

Update an InteLIS lab machine to the current release.

The machine must run **Ubuntu 22.04 LTS or later**, have an internet
connection, and have an account with `sudo` rights. A machine still on 22.04
should move to 26.04 LTS, or 24.04 LTS, with
[Migrate from one Ubuntu machine to another](migrating-ubuntu-machines.md).

The current release requires **PHP 8.4 (8.4.27 or newer) or PHP 8.5 (8.5.12 or newer)**. PHP 8.2, 8.3,
and older versions are not supported. Both Apache and command-line PHP must
meet this requirement. An update keeps PHP 8.4 or 8.5 as it is, and moves a
machine on an older PHP to 8.5. To move a machine from 8.4 to 8.5, see
[Move the machine to PHP 8.5](#move-the-machine-to-php-85). Ubuntu's own PHP
8.5 package on 26.04 also passes, even with a lower number, because it carries
the security fix. `intelis check` shows this on its `PHP version` line.

**Choose the situation that fits, then follow its steps from top to bottom.**
To tell which one fits, open a terminal, type `intelis` and press Enter:

- A menu headed **InteLIS** with eight numbered options means the first
  situation. Type `8` and press Enter to leave the menu.
- `command not found`, or a long list of Composer commands, means the second.

=== "`intelis` shows a menu"

    ### Before the update

    1. Tell the lab that InteLIS may not respond for a few minutes.
    2. Open a terminal on the InteLIS machine and take a fresh backup:

        ```bash
        intelis backup
        ```

        Enter the account password if asked. Wait for the line
        `Database and settings saved on this machine`.

        ??? info "If it asks `Set up off-machine backups now?`"

            Press Enter to answer No and continue with the update. Set up
            off-machine backups later with `intelis backup setup`.

        ??? failure "If it prints `The local backup did not finish`"

            Do not update. If MySQL is down, follow
            [MySQL will not start](mysql-will-not-start.md), then repeat step 2.
            Otherwise, send the whole output to support.

    ### Update

    3. Start the update:

        ```bash
        intelis update
        ```

        Enter the account password if asked.

        ??? info "If it asks for the MySQL root password"

            The configuration file holds no MySQL password. Enter the MySQL root
            password of this machine.

            If it asks for the password twice and then for the **STS address**,
            the configuration file was damaged and the update is rebuilding
            it. Enter the MySQL root password twice. Then enter the
            STS address the lab uses, or press Enter if the lab has no STS.

    4. Wait. Keep the terminal window open until the last line reads
       `Total time:`.

        [A normal update, from `intelis update` to `Total time:`. Long waits play shortened. The test machine has no STS, so its check shows two `WARN` lines about the STS.](../assets/casts/intelis-update.cast){ .asciicast }

        ??? info "If it asks `Run the optional maintenance scripts now?`"

            The update asks this when the machine has optional maintenance
            scripts. Press Enter to answer No. After 30 seconds without an answer, the
            update continues with No.

        ??? failure "If the summary shows `Failed to update`"

            The update restores the previous code where it can. Do not repair the
            machine by hand.

            1. Run `intelis check`.
            2. Send its whole output to support, together with the newest
               `/tmp/intelis-upgrade-….log` file.

            Running `intelis update` again is safe.

    ### Check the update

    5. Read the **Post-Upgrade Check** near the end of the output. Its summary
       line (`… passed, … warning(s), … failed, … skipped`) must show
       `0 failed`.

        ??? failure "If a line starts with `WARN` or `FAIL`"

            Each line prints the command that fixes it. Type that command exactly
            as printed, then run `intelis check`. If a `FAIL` line remains, send
            the whole output of `intelis check` to support.

    6. Open InteLIS in the browser and log in.
    7. Check the page footer. It shows the version followed by a short commit
       code in brackets, for example `v5.7.72 (22928fe)`. The code matches the
       start of the second code on the `Updated commit … -> …` line of the
       update output.

        If the update printed `Already at commit`, the machine was already
        current and the footer is unchanged.

=== "`intelis` not found, or shows Composer"

    ### Before the update

    1. Tell the lab that InteLIS may not respond for a few minutes.
    2. Open a terminal on the InteLIS machine and install the current `intelis`
       and `intelis-update` commands:

        ```bash
        sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"
        ```

        Type the command exactly as shown, with `bash -c` and the quotes. Wait
        for `Done. This machine's commands are current.`

        ??? info "If `curl` is not installed"

            Use `wget` instead:

            ```bash
            sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"
            ```

        ??? failure "If it prints `Could not download` or `is not a script`"

            The machine cannot reach GitHub, or a network portal intercepted the
            download. Fix the internet connection, then repeat step 2.

    3. Take a fresh backup:

        ```bash
        intelis backup
        ```

        Enter the account password if asked. Wait for the line
        `Database and settings saved on this machine`.

        ??? info "If it asks `Set up off-machine backups now?`"

            Press Enter to answer No and continue with the update. Set up
            off-machine backups later with `intelis backup setup`.

        ??? failure "If it prints `The local backup did not finish`"

            If MySQL is down, follow [MySQL will not start](mysql-will-not-start.md),
            then repeat step 3.

            On an installation too old to have the backup command, export the
            database with this instead:

            ```bash
            cd ~ && wget -O db-backup.sh https://raw.githubusercontent.com/deforay/intelis/master/scripts/db-backup.sh
            sudo bash db-backup.sh
            ```

            - Enter the MySQL username and password.
            - Choose the `vlsm` database, and `interfacing` if the lab uses the
              Interface Tool.
            - When asked for the location, enter `/var/www/intelis/backups/db`.
              On older installs, enter `/var/www/vlsm/backups/db`.
            - Wait for `Backup complete. The files are in`. If it prints
              `These databases were NOT backed up`, do not update.

    ### Update

    4. Start the update:

        ```bash
        intelis update
        ```

        Enter the account password if asked.

        ??? info "If it asks for the MySQL root password"

            The configuration file holds no MySQL password. Enter the MySQL root
            password of this machine.

            If it asks for the password twice and then for the **STS address**,
            the configuration file was damaged and the update is rebuilding
            it. Enter the MySQL root password twice. Then enter the
            STS address the lab uses, or press Enter if the lab has no STS.

    5. Wait. Keep the terminal window open until the last line reads
       `Total time:`.

        ??? info "If it asks `Run the optional maintenance scripts now?`"

            The update asks this when the machine has optional maintenance
            scripts. Press Enter to answer No. After 30 seconds without an answer, the
            update continues with No.

        ??? failure "If the summary shows `Failed to update`"

            The update restores the previous code where it can. Do not repair the
            machine by hand.

            1. Run `intelis check`.
            2. Send its whole output to support, together with the newest
               `/tmp/intelis-upgrade-….log` file.

            Running `intelis update` again is safe.

    ### Check the update

    6. Read the **Post-Upgrade Check** near the end of the output. Its summary
       line (`… passed, … warning(s), … failed, … skipped`) must show
       `0 failed`.

        ??? failure "If a line starts with `WARN` or `FAIL`"

            Each line prints the command that fixes it. Type that command exactly
            as printed, then run `intelis check`. If a `FAIL` line remains, send
            the whole output of `intelis check` to support.

    7. Open InteLIS in the browser and log in.
    8. Check the page footer. It shows the version followed by a short commit
       code in brackets, for example `v5.7.72 (22928fe)`. The code matches the
       start of the second code on the `Updated commit … -> …` line of the
       update output.

        If the update printed `Already at commit`, the machine was already
        current and the footer is unchanged.

    9. Type `intelis` and press Enter. The menu headed **InteLIS** appears. From
       now on, follow the first situation on this page.

## Move the machine to PHP 8.5

PHP 8.4 gets bug fixes until 31 December 2026, then security fixes only, until
31 December 2028. On a machine that runs PHP 8.4, `intelis update` and
`intelis check` end with a line that says so.

The move changes PHP for the whole machine. Every site on it moves to PHP 8.5,
including other applications on the same machine. The update tests the sites
after the move. If they stop working, the machine goes back to the PHP it ran.

These steps need the `intelis` menu. If `intelis` does not show the menu,
update the machine first with the second situation above.

1. Tell the lab that InteLIS may not respond for a few minutes.
2. Take a fresh backup:

    ```bash
    intelis backup
    ```

3. Start the update with the move:

    ```bash
    intelis update --php 8.5
    ```

    Enter the account password if asked.

4. Wait until the last line reads `Total time:`. Near the start of the output,
   a line reads `The server now runs PHP 8.5.`

    ??? failure "If it prints `The server does not run PHP 8.5`"

        The sites did not run PHP 8.5, so the update switched the machine back
        to the PHP it ran, and finished on that PHP. Open InteLIS in a browser
        to confirm that it works. If the output also has the line
        `Apache is not running`, run `sudo systemctl status apache2` after
        the update. If it does not show `active (running)`, the sites are
        down. Send the whole output to support.

    ??? info "If it prints `The sites on this server name their own PHP-FPM sockets`"

        A site on this machine sets its own PHP, so the update cannot move the
        machine. The update finished on the PHP the machine ran. Ask support.

5. Run `intelis check`. Its `PHP version` line shows 8.5.
6. Open InteLIS and every other application on the machine in a browser. The
   update tests that PHP runs, not that each application works on PHP 8.5.

Which code a lab receives, and how it is published, is described in
[Release tracks](../release-tracks.md).
