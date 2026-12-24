<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\UsersService;
use App\Utilities\RunOnceUtility;

/*
 * Puts a user's ID in form_eid.tested_by where an analyzer's name was saved.
 *
 * An EID result from an analyzer used to save the tester's name there. Reports
 * look the tester up by ID, so they named nobody. The import now saves the ID.
 * This does the same for the results already stored: the name is matched to a
 * user of the sample's lab, or of no lab, and one is created if none matches.
 *
 * Runs on a lab and on an STS, each on its own samples and its own users. A user
 * created here gets the same ID on both: see UsersService::getOrCreateUser().
 * The samples are not marked as modified, so nothing is sent again.
 *
 * An ID that no user has is not a name, and stays. Every ID InteLIS makes is a
 * number, or one word of 22 characters or more. Any other value is a name: it
 * is kept as the name of the user created for it.
 */
RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var UsersService $usersService */
    $usersService = ContainerRegistry::get(UsersService::class);
    $isSts = ContainerRegistry::get(CommonService::class)->isSTSInstance();

    // BINARY: names that differ only in case are read, and replaced, one by one.
    $testers = $db->rawQuery(
        "SELECT DISTINCT e.lab_id, BINARY e.tested_by AS tester
           FROM form_eid AS e
           LEFT JOIN user_details AS u ON u.user_id = e.tested_by
          WHERE u.user_id IS NULL AND e.lab_id > 0 AND TRIM(e.tested_by) <> ''"
    );

    $samples = 0;
    foreach ($testers as $row) {
        $saved = (string) $row['tester'];
        if (preg_match('/^([0-9]+|[0-9A-Za-z_.-]{22,})$/', trim($saved)) === 1) {
            continue;
        }
        // An analyzer may send more after the name, as in "name^more"
        $name = trim(explode('^', $saved)[0]);
        if ($name === '') {
            continue;
        }
        $labId = (int) $row['lab_id'];
        // On an STS, another lab's user or an STS login is not this lab's tester.
        $userId = $usersService->getOrCreateUser($name, labId: $labId, unclaimedOnly: $isSts);
        $db->rawQuery(
            'UPDATE form_eid SET tested_by = ? WHERE lab_id = ? AND BINARY tested_by = ?',
            [$userId, $labId, $saved]
        );
        $samples += (int) $db->count;
    }

    echo "EID testers saved by name… linked on $samples samples." . PHP_EOL;
});
