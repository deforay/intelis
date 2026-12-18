---
description: Connect a lab's InteLIS to the STS, or repair the connection, with sudo intelis sts-setup.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-18
reviewed_against: 5.9.22
---
# Connect a lab to the STS

A lab's InteLIS sends results to the STS and receives requests from it. Both
need three things in place: the STS address, the lab this machine serves, and
an STS token. A setup key from the STS administrator gives the lab and the
token in one step. One command sets or repairs all three:

```bash
sudo intelis sts-setup
```

Run it on the lab's InteLIS machine, never on the STS itself.

**Choose the situation that fits, then follow its steps from top to bottom.**

=== "First connection"

    Use this when the lab has never been connected to the STS, was installed
    with the STS address left empty, or runs on a new or reinstalled machine.

    1. Get the STS address from the national programme, for example
       `https://sts.example.org`.
    2. Ask the STS administrator for a setup key for the lab. A setup key is
       16 digits, for example `4821-0937-5562-1048`. It works once, for 7
       days.

        ??? info "For the STS administrator: create the setup key"

            1. On the STS, open the lab's edit page.
            2. In the **Setup Key** box, select **Create Setup Key**.
            3. Give the key to the lab.

            The key is shown only once. A new key replaces the one before.
            To stop a key working, select **Cancel Key**.

    3. Open a terminal on the InteLIS machine and run:

        ```bash
        sudo intelis sts-setup
        ```

    4. At `Enter STS URL (or press Enter to skip)`, type the STS address.
       Setup checks that the STS answers before it saves the address.

        ??? failure "If it prints `Cannot connect to STS at this URL`"

            Setup tries `https://` first, then `http://`. Neither reached the
            STS.

            - Check the address for typing mistakes.
            - Open the address in a browser on this machine. If it does not
              load, the machine has no route to the STS. Check the internet
              connection or the VPN.
            - Type the address again. Setup allows five attempts.

        ??? warning "If it warns `This STS URL uses plain HTTP`"

            The token and every synced result travel unencrypted. Use the
            `https://` address as soon as the STS has a certificate, and repeat
            these steps.

    5. At `Setup key (or press Enter to stop)`, type the setup key. The
       hyphens are optional. Expect:

        ```text
        [OK] Connected to the STS as lab: <lab name> (ID <number>)
        ```

        ??? failure "If it warns `This setup key is wrong, used or expired`"

            Check the key for typing mistakes, and type it again. Setup allows
            five attempts. If the key still fails, ask the STS administrator
            for a new one.

        ??? note "If it prints `This STS does not use setup keys yet`"

            The STS runs an older version, so setup prints this instead of
            asking for a key. It asks for the lab after the download in
            step 6. At **Select lab**,
            type part of the lab's name, and press Enter on the right one.

    6. Wait for `Refreshing Database Metadata`. Setup downloads the
       facilities, labs and lists from the STS. The first download can run
       for several minutes with no output.
    7. Check that setup printed this line. A cache clear and the first STS
       token follow it.

        ```text
        [OK] STS setup complete!
        ```

        [Connecting a lab with a setup key, from `sudo intelis sts-setup` to `STS setup complete!` and the first STS token. The STS in the recording is a test server at `https://sts.example.org` with one lab.](../assets/casts/sts-setup.cast){ .asciicast }

    8. Run the first sync. Use the **Check the connection** situation.

=== "Wrong STS or wrong lab"

    Use this when the STS address changed, or the machine is set to the wrong
    lab.

    1. Run:

        ```bash
        sudo intelis sts-setup
        ```

    2. Setup shows `Current STS URL`. At `Is this STS URL correct?`:
        - To keep it, press Enter.
        - To change it, answer **no**, then type the new address.
    3. Setup shows the lab this machine is connected as. At
       `Is this the correct lab?`:
        - To keep it, press Enter. Setup downloads the latest lists from the
          STS.
        - To change it, answer **no**. Ask the STS administrator for a setup
          key for the right lab, and type it as in **First connection**,
          step 5.

        !!! warning "Change the lab only to correct a mistake"

            Results and requests follow the lab set here. Change it only when
            the machine was set to the wrong lab.

    4. Check that setup printed `STS setup complete!`.
    5. Run a sync. Use the **Check the connection** situation.

=== "Check the connection"

    Use this after setup, or to confirm a lab is still connected.

    1. Run a full sync now, instead of waiting for the scheduled one:

        ```bash
        sudo intelis sync-sts
        ```

        It refreshes the token, then exchanges lists, results, requests and
        remote commands with the STS.

    2. Read the output for errors. If a step fails, see
       [Results not reaching the STS](sts-sync-not-working.md).

## When setup stops early

??? failure "`STS setup can only be run for LIS instances.`"

    The machine is not set up as a lab. Its instance type is **Standalone** or
    **STS**. To change it, see the **Instance Type** warning in
    [System Admin area](../user-guides/admin-system-administration.md). A
    Standalone lab has no STS, so it needs no connection.

??? failure "`No STS URL configured; skipping metadata refresh`"

    The STS address was skipped. Repeat the steps with the address ready.

??? failure "`Metadata refresh failed`"

    The STS answered the address check but failed during the download. Run
    the download again on its own to see the error:

    ```bash
    sudo intelis metadata-sync
    ```

    Then run `sudo intelis sts-setup` again.

??? failure "`The STS refused this lab's token`"

    The STS no longer takes the token this machine holds, for example after a
    restore from an old backup. The lab cannot sync until it connects again.
    Ask the STS administrator for a setup key, then follow
    **First connection** from step 3.

??? failure "`intelis` is not recognised"

    The install is older. [Update InteLIS](updating-intelis-on-ubuntu.md),
    then repeat the steps.
