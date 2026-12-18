<?php

declare(strict_types=1);

/**
 * bin/lib/web-account.php: the web server's account, for bin/provision.php.
 *
 * `sudo intelis provision` names the account it found in INTELIS_WEB_ACCOUNT:
 * apache or nginx on some servers. Without a valid name it is www-data, as
 * scripts/shared-functions.sh::set_permissions uses.
 */
function provision_web_account(): string
{
    $named = (string) getenv('INTELIS_WEB_ACCOUNT');

    return preg_match('/^[a-z_][a-z0-9_-]{0,31}\z/', $named) === 1 ? $named : 'www-data';
}
