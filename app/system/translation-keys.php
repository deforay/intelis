<?php

/**
 * Text that the code translates through a variable, named here so that Poedit
 * finds it. Poedit builds the catalog only from literal _translate(),
 * _jsTranslate() and _htmlTranslate() calls. Without this file, a refresh marks
 * these texts obsolete and their translations stop being used.
 *
 * Nothing includes this file, and it returns before any call runs.
 * tests/Unit/Utilities/TranslationKeysTest.php fails when one of these maps
 * gains a text that is not named here.
 */

return;

// App\Services\ActivityLogFeedService: entity names, test-type prefixes and fixed words, through self::translate()
_translate('User');
_translate('Facility');
_translate('General settings');
_translate('Custom Test');
_translate('Geographical division');
_translate('Funding source');
_translate('Implementation partner');
_translate('Recommended corrective action');
_translate('Lab storage');
_translate('VL');
_translate('EID');
_translate('CD4');
_translate('TB');
_translate('COVID-19');
_translate('Hepatitis');
_translate('Custom Tests');
_translate('no changes');
_translate('System');

// App\Services\FacilitiesService::ACTIVITY_LABELS, shown in the activity log
_translate('Facility name');
_translate('Facility code');
_translate('Other ID');
_translate('Facility type');
_translate('Status');
_translate('Province');
_translate('District');
_translate('Hub name');
_translate('Address');
_translate('Country');
_translate('Latitude');
_translate('Longitude');
_translate('Email');
_translate('Report email');
_translate('Contact person');
_translate('Phone number');
_translate('Test types');
_translate('Testing points');
_translate('Report header text');
_translate('Logo');
_translate('Settings');
_translate('Targets');

// App\Services\UsersService::ACTIVITY_LABELS, shown in the activity log
_translate('Name');
_translate('Login ID');
_translate('Email');
_translate('Phone number');
_translate('Role');
_translate('Status');
_translate('Testing lab');
_translate('Facilities');
_translate('Mobile app access');
_translate('Interface user name');
_translate('Signature');
_translate('Must change password');
_translate('Password');
_translate('API token');
_translate('Language');

// App\Services\GenericTestsService::ACTIVITY_LABELS, shown in the activity log
_translate('Test standard name');
_translate('Test generic name');
_translate('Test short code');
_translate('LOINC code');
_translate('Test category');
_translate('Status');
_translate('Form fields');
_translate('Result settings');
_translate('Sample types');
_translate('Testing reasons');
_translate('Symptoms');
_translate('Test failure reasons');
_translate('Rejection reasons');
_translate('Result units');
_translate('Test methods');

// Activity log reasons (ActivityLogFeedService::translateReason())
_translate('Changes how results or sample codes are handled');
_translate('Changes what the user can access');
_translate('Changes where the facility can be selected');
_translate('Changes how results are entered or read');

// App\Utilities\TurnaroundTimeUtility::STAGES labels, through _translate($label)
_translate('Collected - Received at Lab');
_translate('Received - Tested');
_translate('Collected - Tested');
_translate('Tested - Printed');
_translate('Collected - Printed');
_translate('Printed on LIS - Printed on STS');
_translate('Days from the sample collection date to the date the sample was received at the testing lab. This covers transport from the health facility.');
_translate('Days from the date the sample was received at the testing lab to the date it was tested. This is the time the sample spent in the lab before testing.');
_translate('Days from the sample collection date to the sample test date.');
_translate('Days from the sample test date to the date the result was printed.');
_translate('Days from the sample collection date to the date the result was printed. This is the full end-to-end turnaround time.');
_translate('Days between the result being printed at the testing lab and the result being printed at the health facility. This measures how long a finished result takes to reach the facility.');

// App\Utilities\LoggerUtility: the database-down page, through $t()
_translate('Database Unavailable');
_translate('What to do');
_translate('This server\'s PHP cannot reach the database');
_translate('Ask the person who looks after the InteLIS server to run this command on it:');
_translate('It installs and switches on the missing part of PHP.');
_translate('Reload this page when the command reports that InteLIS is working again.');
_translate('The InteLIS database is not responding');
_translate('Wait a minute, then reload this page.');
_translate('It finds out why the database stopped and offers to repair it.');
_translate('Restarting the InteLIS server also restarts the database, and often fixes this.');
_translate('Reload page');
_translate('Troubleshooting guide');
_translate('If the problem continues, contact the support team and give them the time shown here:');
_translate('Technical details');
