#!/usr/bin/env php
<?php

// Insert/refresh shared (implicit) privilege mappings used by the access-
// control layer to grant module privileges via parent / sibling URLs.

use App\Services\DatabaseService;
use App\Utilities\PrivilegeParents;
use App\Registries\ContainerRegistry;

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../../bootstrap.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Check if connection was successful
if ($db->isConnected() === false) {
    exit("Database connection failed. Please check your database settings\n");
}

// The shared pages live in sys/privileges/shared-pages.php. This script replaces
// every shared_privileges value, so a share added only by a migration is lost on
// the next update. Add it there.
$sharedPrivileges = require __DIR__ . '/../../sys/privileges/shared-pages.php';


$sql = "UPDATE `privileges` SET `shared_privileges` = NULL";
$db->rawQuery($sql);


$privilegesToUpdate = [];
foreach ($sharedPrivileges as $key => $owners) {
    foreach ((array) $owners as $value) {
        $privilegesToUpdate[$value][] = $key;
    }
}

foreach ($privilegesToUpdate as $privilegeName => $sharedPrivileges) {
    $sharedPrivilegesJson = json_encode($sharedPrivileges);
    $sql = "UPDATE `privileges` SET `shared_privileges` = ? WHERE privilege_name = ?";
    $db->rawQuery($sql, [$sharedPrivilegesJson, $privilegeName]);
}


// PARENTS: the privilege each privilege needs first (Edit needs the list page).
// A role saved with a privilege also gets its parents. Every parent is set by the
// rules in PrivilegeTree::parentsByName(), then by the exceptions in
// sys/privileges/parents.json (edit it with composer dev-ui).
$hasParentColumn = !empty($db->rawQuery("SHOW COLUMNS FROM `privileges` LIKE 'parent_privilege'"));
if ($hasParentColumn) {
    try {
        $parentExceptions = PrivilegeParents::load(PrivilegeParents::defaultFile());
    } catch (InvalidArgumentException $e) {
        // A broken file must not stop an upgrade: the rules alone still give every parent.
        fwrite(STDERR, "Privilege parents: " . $e->getMessage() . " Using the name rules only." . PHP_EOL);
        $parentExceptions = [];
    }
    $rows = $db->rawQuery("SELECT privilege_id, resource_id, privilege_name, display_name FROM `privileges`
                           ORDER BY display_order IS NULL, display_order, privilege_id") ?: [];
    foreach (PrivilegeParents::problems($rows, $parentExceptions) as $problem) {
        fwrite(STDERR, "Privilege parents: $problem" . PHP_EOL);
    }
    $nameOf = array_column($rows, 'privilege_name', 'privilege_id');

    $db->beginTransaction();
    $db->rawQuery("UPDATE `privileges` SET `parent_privilege` = NULL");
    foreach (PrivilegeParents::resolve($rows, $parentExceptions) as $id => $parentId) {
        if ($parentId !== null) {
            $db->rawQuery("UPDATE `privileges` SET `parent_privilege` = ? WHERE privilege_id = ?", [$nameOf[$parentId], $id]);
        }
    }
    $db->commitTransaction();
}
