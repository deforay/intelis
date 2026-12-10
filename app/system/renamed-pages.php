<?php

// Pages whose file was renamed: old path => new path, from the app folder.
//
// Written by bin/dev/rename-pages.php. Never remove an entry: a bookmark, an
// open browser tab or a form opened before the upgrade can still ask for the
// old path. RenamedPageMiddleware sends those requests to the new path, and
// UsersService::isAllowed() accepts a privilege held under the old name, so a
// user signed in before the upgrade keeps access without signing in again.

return [
    '/roles/addRole.php' => '/roles/add-role.php',
    '/roles/addRolesHelper.php' => '/roles/add-role-helper.php',
    '/roles/editRole.php' => '/roles/edit-role.php',
    '/roles/editRolesHelper.php' => '/roles/edit-role-helper.php',
    '/roles/getRoleDetails.php' => '/roles/get-role-details.php',
    '/users/addUser.php' => '/users/add-user.php',
    '/users/addUserHelper.php' => '/users/add-user-helper.php',
    '/users/editUser.php' => '/users/edit-user.php',
    '/users/editUserHelper.php' => '/users/edit-user-helper.php',
    '/users/getFacilitiesHelper.php' => '/users/get-facilities-helper.php',
    '/users/getUserDetails.php' => '/users/get-user-details.php',
];
