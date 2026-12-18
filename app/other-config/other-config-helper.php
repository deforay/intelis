<?php

use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);


$tableName = "other_config";

try {
    foreach ($_POST as $fieldName => $fieldValue) {
        if (trim($fieldName) !== '') {
            $data = ['value' => $fieldValue];
            $db->whereEq('name', $fieldName);
            $db->update($tableName, $data);
        }
    }
    $_SESSION['alertMsg'] = "Configuration updated successfully";
    header("Location:test-result-email-config.php");
} catch (Throwable $e) {
    throw $e;
}
