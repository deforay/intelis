---
description: Get a setup key from the STS, enter it on the lab machine, and check that the lab syncs.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-22
reviewed_against: 5.9.29
---
# Connect a lab to the STS

A lab's InteLIS sends results to the STS and receives requests from it. To
connect a lab, do three things in this order:

| Part | Where | What happens |
| --- | --- | --- |
| 1. Get a setup key | On the STS, in a browser | The STS administrator creates a one-time key for the lab. |
| 2. Enter the key | On the lab machine | The lab types the STS address and the key. |
| 3. Check the connection | On both | The lab syncs, and the STS shows its row in green. |

**Get the setup key before starting on the lab machine.** The lab cannot
connect without it.

**Choose the situation that fits, then follow its steps from top to bottom.**

=== "New lab machine"

    Use this when InteLIS is being installed on the lab machine, or the
    browser still shows the **Database Setup** page.

    ### Part 1: Get a setup key from the STS

    The STS administrator does this part. A lab without access to the STS asks
    the administrator for the key, then starts at Part 2.

    1. Open the STS in a browser, for example `https://sts.example.org`, and
       log in as an administrator.
    2. Go to **ADMIN → Facilities**. Find the lab, and select **Edit** in its
       row.

        ![The Facilities page on the STS. The Edit button in the lab's row is framed.](../assets/images/setup/sts-facilities.png)

        ??? failure "If the lab is not in the list"

            Select **Add Facility** and add it, with **Facility Type** set to
            **Testing Lab**. See
            [Add a facility](../user-guides/admin-facilities.md#add-a-facility).
            Then select **Edit** in its row.

    3. Find the **Setup Key** box on the lab's page. Select **Create Setup
       Key**.

        ![The Setup Key box on the lab's edit page. The Create Setup Key button is framed.](../assets/images/setup/sts-setup-key-create.png)

        ??? failure "If there is no **Setup Key** box"

            - The box appears only on the STS, never on a lab machine.
            - The account must have the administrator role.
            - **Facility Type** must be **Testing Lab**.
            - An STS on an older version has no setup keys. Update the STS.

    4. Copy the 16-digit key, and write it down with the STS address. **The
       key is shown only once.**

        ![The new setup key, 4821-0937-5562-1048, with a Copy button beside it.](../assets/images/setup/sts-setup-key-shown.png)

    5. Give the key and the STS address to the person setting up the lab. Do
       not post the key in a group chat.

        ??? info "How long a setup key works"

            A key works once, for 7 days, and only for the lab it was made
            for. Creating a new key stops the one before. To stop a key that
            is not needed any more, select **Cancel Key**.

    ### Part 2: Enter the key on the lab machine

    6. If InteLIS is not installed yet, install it first. Follow
       [Install InteLIS on Ubuntu](installing-intelis-on-ubuntu.md) up to
       **Set up in the browser**, then come back here. When the installer asks
       for the **STS address**, type the address from step 5.
    7. On the lab machine, open <http://intelis/> in a browser. The
       **Database Setup** page opens, already filled in. The password box
       shows `********` because the password is already saved. Leave it as it
       is. Select **Next**.

        ![The Database Setup page. The Next button is framed.](../assets/images/setup/lab-database-setup.png)

    8. On **Instance Setup**, keep **LIS with Remote Ordering Enabled**. Check
       that the box below it shows the STS address. If it is empty, type the
       address.
    9. Type the setup key in the next box, then select **Connect**. The
       hyphens are optional.

        ![The Instance Setup page with the STS address and the setup key typed in. The key and the Connect button are framed.](../assets/images/setup/lab-instance-setup.png)

    10. Wait. The lab downloads its lists from the STS, which can run for
        several minutes. Then the page shows `Connected to the STS as lab:`.
        **Check that the lab's name is right.**

        ![The page shows Connected to the STS as lab: Central Reference Laboratory.](../assets/images/setup/lab-connected.png)

        ??? failure "If it says `This setup key is wrong, used or expired`"

            Check the key for typing mistakes, then type it again. If it still
            fails, create a new key as in Part 1.

        ??? failure "If it says `Could not connect to the STS`"

            Open the STS address in a new browser tab on this machine. If the
            STS login page does not open, check the address, the internet
            connection and the VPN.

        ??? note "If the page shows a list of labs instead of the setup key"

            The STS runs an older version, which has no setup keys. Choose the
            lab this machine serves from the list.

        ??? failure "If the wrong lab's name shows"

            The key was made for another lab. Finish the setup, then follow
            the **Wrong STS or wrong lab** situation.

    11. Choose the tests, the country, the time zone and the language. Select
        **Next**.
    12. Fill in the first administrator of the lab, then select **Finish**. The
        login page opens.

        ![The Admin Setup page. The Finish button is framed.](../assets/images/setup/lab-admin-setup.png)

    ### Part 3: Check the connection

    13. On the lab machine, open a terminal and run a sync now, instead of
        waiting for the scheduled one:

        ```bash
        sudo intelis sync-sts
        ```

        If a step prints an error, see
        [Results not reaching the STS](sts-sync-not-working.md).

    14. On the STS, go to **ADMIN → Monitoring → Lab Sync Status**. The lab's
        row is green, and **Last Synced on** is a few minutes ago.

        ![The Lab Sync Status page on the STS, with the lab's last sync.](../assets/images/setup/sts-lab-sync-status.png)

    The lab is connected. It syncs on its own every 5 minutes from now on.

=== "InteLIS already in use"

    Use this when people already log in to InteLIS on the lab machine, but it
    is not connected to the STS or its connection stopped working.

    ### Part 1: Get a setup key from the STS

    The STS administrator does this part. A lab without access to the STS asks
    the administrator for the key, then starts at Part 2.

    1. Open the STS in a browser, for example `https://sts.example.org`, and
       log in as an administrator.
    2. Go to **ADMIN → Facilities**. Find the lab, and select **Edit** in its
       row.

        ![The Facilities page on the STS. The Edit button in the lab's row is framed.](../assets/images/setup/sts-facilities.png)

        ??? failure "If the lab is not in the list"

            Select **Add Facility** and add it, with **Facility Type** set to
            **Testing Lab**. See
            [Add a facility](../user-guides/admin-facilities.md#add-a-facility).
            Then select **Edit** in its row.

    3. Find the **Setup Key** box on the lab's page. Select **Create Setup
       Key**.

        ![The Setup Key box on the lab's edit page. The Create Setup Key button is framed.](../assets/images/setup/sts-setup-key-create.png)

        ??? failure "If there is no **Setup Key** box"

            - The box appears only on the STS, never on a lab machine.
            - The account must have the administrator role.
            - **Facility Type** must be **Testing Lab**.
            - An STS on an older version has no setup keys. Update the STS.

    4. Copy the 16-digit key, and write it down with the STS address. **The
       key is shown only once.**

        ![The new setup key, 4821-0937-5562-1048, with a Copy button beside it.](../assets/images/setup/sts-setup-key-shown.png)

    5. Give the key and the STS address to the person setting up the lab. Do
       not post the key in a group chat.

        ??? info "How long a setup key works"

            A key works once, for 7 days, and only for the lab it was made
            for. Creating a new key stops the one before. To stop a key that
            is not needed any more, select **Cancel Key**.

    ### Part 2: Enter the key on the lab machine

    6. On the lab machine, open a terminal and run:

        ```bash
        sudo intelis sts-setup
        ```

        This recording shows the whole of Part 2:

        [Connecting a lab with a setup key, from `sudo intelis sts-setup` to `STS setup complete!` and the first STS token. The STS in the recording is a test server at `https://sts.example.org` with one lab.](../assets/casts/sts-setup.cast){ .asciicast }

    7. At `Enter STS URL (or press Enter to skip)`, type the STS address. If
       setup shows a `Current STS URL` instead, check it and press Enter.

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

    8. At `Setup key (or press Enter to stop)`, type the setup key. The
       hyphens are optional. Expect:

        ```text
        [OK] Connected to the STS as lab: <lab name> (ID <number>)
        ```

        **Check that the lab's name is right.**

        ??? failure "If it warns `This setup key is wrong, used or expired`"

            Check the key for typing mistakes, and type it again. Setup allows
            five attempts. If the key still fails, create a new one as in
            Part 1.

        ??? note "If it prints `This STS does not use setup keys yet`"

            The STS runs an older version, so setup prints this instead of
            asking for a key. It asks for the lab after the download in
            step 9. At **Select lab**, type part of the lab's name, and press
            Enter on the right one.

    9. Wait for `STS setup complete!`. Setup first downloads the facilities,
       labs and lists. This can run for several minutes with no output.

    ### Part 3: Check the connection

    10. On the lab machine, open a terminal and run a sync now, instead of
        waiting for the scheduled one:

        ```bash
        sudo intelis sync-sts
        ```

        If a step prints an error, see
        [Results not reaching the STS](sts-sync-not-working.md).

    11. On the STS, go to **ADMIN → Monitoring → Lab Sync Status**. The lab's
        row is green, and **Last Synced on** is a few minutes ago.

        ![The Lab Sync Status page on the STS, with the lab's last sync.](../assets/images/setup/sts-lab-sync-status.png)

    The lab is connected. It syncs on its own every 5 minutes from now on.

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
        - To change it, answer **no**. Type a setup key made for the
          right lab. To make one, follow Part 1 of **InteLIS already in use**.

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
    Follow **InteLIS already in use** from step 1.

??? failure "`intelis` is not recognised"

    The install is older. [Update InteLIS](updating-intelis-on-ubuntu.md),
    then repeat the steps.
