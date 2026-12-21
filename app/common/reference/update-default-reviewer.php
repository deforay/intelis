<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\TestsService;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


// AJAX requests skip the ACL middleware, so this endpoint checks the privilege
// itself. The instrument add and edit pages call it.
if (!_isAllowed('/instruments/add-instrument.php') && !_isAllowed('/instruments/edit-instrument.php')) {
    throw new SystemException(_translate('You do not have permission to perform this action.'), 403);
}

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$tableName = TestsService::getTestTableName($_POST['testType']);

// A reviewer this session's lab may not name is not set: see dropPostedSignersOutOfScope().
ContainerRegistry::get(\App\Services\UsersService::class)->dropPostedSignersOutOfScope(['defaultReviewer']);
if (trim((string) ($_POST['defaultReviewer'] ?? '')) === '') {
    return;
}

$data = [
    'result_reviewed_by' => $_POST['defaultReviewer']
];

$db->whereRaw("result_reviewed_by IS NULL OR result_reviewed_by = ''");
$db->whereNotNull($_POST['testType'] == 'cd4' ? 'cd4_result' : 'result');
// A lab sets the default only on its own samples and on samples not yet at a lab.
$labScope = $general->labScopeWhere('');
if ($labScope !== '') {
    $db->whereRaw($labScope);
}
$db->update($tableName, $data);
