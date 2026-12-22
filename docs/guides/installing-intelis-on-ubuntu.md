---
description: Install InteLIS on a new Ubuntu LTS machine as a lab machine or a central STS server.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-22
reviewed_against: 5.9.29
---
# Install InteLIS on Ubuntu 24.04 or later (LTS only)

Install InteLIS on a new Ubuntu machine, as a lab machine or as a central server.

The machine must run **Ubuntu 24.04 LTS or a later LTS release** and be
connected to the internet. Use Ubuntu 26.04 LTS for a new machine. The account
used needs `sudo` rights.

InteLIS requires **PHP 8.4 (8.4.27 or newer) or PHP 8.5 (8.5.12 or newer)**. PHP 8.2, 8.3, and older
versions are not supported. The installer selects PHP 8.5. To install PHP 8.4
instead, run the installer with `--php=8.4`. Ubuntu's own PHP
8.5 package on 26.04 also passes, even with a lower number, because it carries
the security fix. `intelis check` shows this on its `PHP version` line.

To move an existing lab onto a new machine with its data, follow
[Migrate from one Ubuntu machine to another](migrating-ubuntu-machines.md)
instead.

**Choose the situation that fits, then follow its steps from top to bottom.**

=== "Lab machine (LIS)"

    ### Before starting: get the setup key from the STS

    If the lab has no STS, go straight to **Install**.

    A lab connects to its STS with a one-time setup key. Get the key and the
    STS address **before** installing.

    - The STS administrator creates the key: log in to the STS, go to
      **ADMIN → Facilities**, select **Edit** on the lab, then select **Create
      Setup Key**. [Connect a lab to the STS](connect-lab-to-sts.md#new-lab-machine)
      shows each screen.
    - Anyone else asks the STS administrator for both.

    ![The new setup key on the lab's page on the STS.](../assets/images/setup/sts-setup-key-shown.png)

    The key works once, for 7 days.

    ### Install

    This recording shows the installation from the first command to the end.
    The long waits are shortened.

    [Installing a lab machine, from downloading `setup.sh` to `Setup is complete.` The STS in the recording is a test server at `https://sts.example.org`.](../assets/casts/setup-lab.cast){ .asciicast }

    1. Open a terminal and download the installer:

        ```bash
        cd ~ && wget -O setup.sh "https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=$(date +%s)"
        ```

    2. Start the installer:

        ```bash
        sudo bash setup.sh
        ```

        ??? failure "If it stops with `This script requires an Ubuntu LTS release` or `requires Ubuntu 22.04 or newer`"

            The machine runs a non-LTS or too-old Ubuntu release. Reinstall the
            machine with Ubuntu 26.04 LTS, or 24.04 LTS, then start again from
            step 1.

    3. Answer the installer's questions:

        | Question | Answer |
        | --- | --- |
        | Installation folder | Press Enter. |
        | What is this machine? | **Lab machine (LIS)**. |
        | STS address | The STS address, for example `https://sts.example.org`. Ask the national programme for it. Leave it empty if the lab has no STS. |
        | New MySQL root password | A new password for this machine, typed twice. Write it down. |
        | Is this correct? | Check the summary, then press Enter (Yes). |

        ??? failure "If it says `Could not reach` followed by the STS address"

            The installer could not reach `<STS address>/api/version.php`.
            Check the address for typing errors and type it again. After three
            failed tries the installer carries on without an STS. Enter the
            address later, in step 8.

        ??? info "If it asks `Use the same answers as last time and skip the questions?`"

            An earlier run on this machine stopped part way. Press Enter (Yes)
            to use the same answers again.

        ??? info "If it does not ask for a MySQL password"

            MySQL is already set up on this machine. The installer reads its
            password from `/root/.my.cnf`.

        ??? info "If it says `An existing database was found`"

            Setup is being run again on a machine that already holds lab data.
            Choose **Keep a copy, then start fresh** to set the old data aside
            without losing it.


    4. Wait for the installer to finish. It checks the new installation, then
       prints `Setup is complete.` and the address to open.

        ??? info "If it asks `Set up backups now?`"

            Choose **Set up backups now** only when the backup server, shared
            folder or USB drive is already prepared. Otherwise choose **Not
            now**, and set up backups later in this guide.

    5. Read the list printed under the `Install Check` heading. Each line
       starts with one of these words:

        | Word | Meaning |
        | --- | --- |
        | `PASS` | The check succeeded. |
        | `WARN` | InteLIS runs, but the setting is wrong for a lab. The line says what to change, and most give the command that changes it. |
        | `FAIL` | InteLIS cannot run properly until this is fixed. The line gives the command that fixes it. |
        | `SKIP` | The check does not apply to this machine. |

        Run each command the list gives, then check again:

        ```bash
        intelis check
        ```

    ### Set up in the browser

    6. Open <http://intelis/> in a browser on this machine. From another
       computer on the network, use this machine's IP address instead. The
       **Database Setup** page opens.
    7. The database details are already filled in. The password box
       shows `********` because the password is already saved. Leave it as it
       is. Select **Next**.

        ![The Database Setup page. The Next button is framed.](../assets/images/setup/lab-database-setup.png)

    8. On **Instance Setup**, fill in:

        | Field | Answer |
        | --- | --- |
        | Instance type | **LIS with Remote Ordering Enabled**. If the lab has no STS, choose **Standalone (no Remote Ordering)**. |
        | STS URL | Already filled in from step 3. If it is empty, type the STS address. |
        | Setup key | The 16-digit setup key from the STS administrator, for example `4821-0937-5562-1048`. Type it, then select **Connect**. The page shows `Connected to the STS as lab:` and the lab's name. |
        | Modules to enable | The tests this lab runs. |
        | Country of installation | The country's request form. |
        | Timezone | The lab's time zone. |
        | System language | The language for the screens. |

        ![The Instance Setup page with the STS address and the setup key typed in. The key and the Connect button are framed.](../assets/images/setup/lab-instance-setup.png)

        After **Connect**, check that the page shows the right lab:

        ![The page shows Connected to the STS as lab: Central Reference Laboratory.](../assets/images/setup/lab-connected.png)

        ??? failure "If it says `This setup key is wrong, used or expired`"

            Check the key for typing mistakes, then type it again. If it still
            fails, ask the STS administrator for a new one.

        ??? note "If the page shows a **Testing lab** list instead of the setup key"

            The STS runs an older version, which has no setup keys. Choose the lab
            this machine serves from the list.

    9. Select **Next**.
    10. On **Admin Setup**, enter the email ID, full name, login ID and
        password of the first administrator. The password needs at least 8
        characters, with at least one letter and one number.

        ![The Admin Setup page. The Finish button is framed.](../assets/images/setup/lab-admin-setup.png)

    11. Select **Finish**. The login page opens.

    ### Set up backups

    12. In a terminal, choose where backups are sent:

        ```bash
        intelis backup setup
        ```

        Run it without `sudo`. It asks for the administrator password when it
        needs it. It offers another Linux machine, a shared Windows folder, or
        a USB drive. [Setting up off-machine backups](setting-up-off-machine-backups.md)
        walks through the questions for each destination.

        Backups are optional. Skip this step if backups were set up during
        installation, or if no backup destination is ready yet.

    ### Check the lab

    13. Log in with the login ID and password from step 10.
    14. Check the lab settings under **Admin → Settings → General Configuration**.
    15. If backups were set up, confirm in a terminal that they work:

        ```bash
        intelis backup status
        ```

    To update this machine later, follow
    [Update InteLIS on Ubuntu](updating-intelis-on-ubuntu.md).

=== "Central server (STS)"

    ### Install

    1. Point the server's web address at this machine in DNS, for example
       `sts.example.org`. Labs use this address to reach the STS. To use the
       machine's IP address instead, skip this step.
    2. Open a terminal and download the installer:

        ```bash
        cd ~ && wget -O setup.sh "https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=$(date +%s)"
        ```

    3. Start the installer:

        ```bash
        sudo bash setup.sh
        ```

        ??? failure "If it stops with `This script requires an Ubuntu LTS release` or `requires Ubuntu 22.04 or newer`"

            The machine runs a non-LTS or too-old Ubuntu release. Reinstall the
            machine with Ubuntu 26.04 LTS, or 24.04 LTS, then start again from
            step 2.

    4. Answer the installer's questions:

        | Question | Answer |
        | --- | --- |
        | Installation folder | Press Enter. |
        | What is this machine? | **Central server (STS)**. |
        | Web address of this server | The address from step 1, without `http://`. Press Enter if the labs use the IP address. |
        | New MySQL root password | A new password for this machine, typed twice. Write it down. |
        | Is this correct? | Check the summary, then press Enter (Yes). |

        ??? info "If it asks `Does … reach this server?`"

            The web address resolves to an address this machine does not
            have. That is normal when a router or firewall forwards that
            address to this server. If it does, answer Yes. If the address
            belongs to another server, answer No. Then type the correct
            address, or press Enter to use the IP address.

        ??? info "If it asks `Use the same answers as last time and skip the questions?`"

            An earlier run on this machine stopped part way. Press Enter (Yes)
            to use the same answers again.

        ??? info "If it does not ask for a MySQL password"

            MySQL is already set up on this machine. The installer reads its
            password from `/root/.my.cnf`.

        ??? info "If it says `An existing database was found`"

            Setup is being run again on a machine that already holds data.
            Choose **Keep a copy, then start fresh** to set the old data aside
            without losing it.


    5. Wait for the installer to finish. It checks the new installation, then
       prints `Setup is complete.` and the address to open.

        ??? info "If it asks `Set up backups now?`"

            Choose **Set up backups now** only when the backup server, shared
            folder or USB drive is already prepared. Otherwise choose **Not
            now**, and set up backups later in this guide.

    6. Read the list printed under the `Install Check` heading. Each line
       starts with one of these words:

        | Word | Meaning |
        | --- | --- |
        | `PASS` | The check succeeded. |
        | `WARN` | InteLIS runs, but the setting is wrong for a server. The line says what to change, and most give the command that changes it. |
        | `FAIL` | InteLIS cannot run properly until this is fixed. The line gives the command that fixes it. |
        | `SKIP` | The check does not apply to this machine. |

        Run each command the list gives, then check again:

        ```bash
        intelis check
        ```

    ### Set up in the browser

    7. Open the web address from step 4 in a browser, for example
       `http://sts.example.org/`. If the labs use the IP address, open
       `http://` followed by the IP address. The **Database Setup** page opens.
    8. The database details are already filled in. The password box
       shows `********` because the password is already saved. Leave it as it
       is. Select **Next**.
    9. On **Instance Setup**, fill in:

        | Field | Answer |
        | --- | --- |
        | Instance type | **Sample Tracking System(STS)**. |
        | Modules to enable | The tests the labs run. |
        | Country of installation | The country's request form. |
        | Timezone | The country's time zone. |
        | System language | The language for the screens. |

    10. Select **Next**.
    11. On **Admin Setup**, enter the email ID, full name, login ID and
        password of the first administrator. The password needs at least 8
        characters, with at least one letter and one number.
    12. Select **Finish**. The login page opens.

    ### Set up backups

    13. In a terminal, choose where backups are sent:

        ```bash
        intelis backup setup
        ```

        Run it without `sudo`. It asks for the administrator password when it
        needs it. It offers another Linux machine, a shared Windows folder, or
        a USB drive. [Setting up off-machine backups](setting-up-off-machine-backups.md)
        walks through the questions for each destination.

        Backups are optional. Skip this step if backups were set up during
        installation, or if no backup destination is ready yet.

    ### Check the server

    14. Log in with the login ID and password from step 11.
    15. Check the settings under **Admin → Settings → General Configuration**.
    16. From a lab computer, open the web address from step 4. The InteLIS
        login page appears.
    17. If backups were set up, confirm in a terminal that they work:

        ```bash
        intelis backup status
        ```

    To update this machine later, follow
    [Update InteLIS on Ubuntu](updating-intelis-on-ubuntu.md).
