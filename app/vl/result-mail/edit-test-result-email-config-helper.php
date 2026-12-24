<?php

use App\Utilities\MiscUtility;

// Read before the first update. A damaged list is refused, and then nothing is saved.
if (isset($_POST['rs_field'])) {
    $_POST['rs_field'] = implode(',', MiscUtility::postedTexts($_POST['rs_field']));
}

$tableName = "other_config";
foreach ($_POST as $fieldName => $fieldValue) {
    if (trim($fieldName) !== '') {
        $data = ['value' => $fieldValue];
        $db->whereEq('name', $fieldName);
        $db->update($tableName, $data);
    }
}
$_SESSION['alertMsg'] = _translate("Test Result Email Config values updated successfully.");
MiscUtility::redirect("/vl/result-mail/test-result-email-config.php");
