<?php

/**
 * Text that the code translates through a variable, named here so that Poedit
 * finds it. Poedit builds the catalog only from literal _translate(),
 * _jsTranslate() and _htmlTranslate() calls. Without this file, a refresh marks
 * these texts obsolete and their translations stop being used.
 *
 * Nothing includes this file. It returns a function that nothing calls.
 * tests/Unit/Utilities/TranslationKeysTest.php fails when one of these maps
 * gains a text that is not named here.
 */

return static function (): void {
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

    // EidExportService: stored request-form choices, exported translated
    _translate('Single');
    _translate('Married');
    _translate('Cohabitating');
    _translate('Widow');
    _translate('ARV Initiated during Pregnancy');
    _translate('ARV Initiated prior to Pregnancy');
    _translate('ARV at Child Birth');
    _translate('Option B plus');
    _translate('AZT/3TC/NVP');
    _translate('TDF/3TC/EFV');
    _translate('Oui');
    _translate('Non');
    _translate('Inconnu');
    _translate('1st test pour bébé exposé (4 à 6 semaines)');
    _translate('1st test pour bébé exposé (plus de 6 semaines)');
    _translate('Test à 9 mois');
    _translate('Test à plus de 9 mois');
    _translate('1st test pour bébé malade');
    _translate('Répéter car problème avec 1er test');
    _translate('Répéter pour confirmer 1er résultat');
    _translate('Répéter test après arrêt allaitement');
    _translate('maternel (6 semaines au moins après arrêt allaitement)');
    _translate('Autres');
    _translate('First Test for exposed baby');
    _translate('First test for sick baby');
    _translate('Repeat due to problem with first test');
    _translate('Repeat to confirm the first result');
    _translate('Repeat test once breastfeeding is stopped');
    _translate('Breastfeeding only');
    _translate('Milk substitute');
    _translate('Combination');
    _translate('Yes, takes CTX everyday');
    _translate('Starting on CTX today');
    _translate('Confirmation of positive first EID PCR test result');
    _translate('Repeat EID PCR test 6 weeks after stopping breastfeeding for children <9 months');
    _translate('Positive HIV rapid test result at 9 months or later');
    _translate('1st Test Positive');
    _translate('DBS Invalid');
    _translate('Infant Still breastfeeding');
    _translate('Infact <2 months post cessation of breastfeeding');
    _translate('Infants less than 6 weeks');
    _translate('Inadequate feeding history');
    _translate('Repeat EID PCR test 6 weeks after stopping breastfeeding for children < 9 months');
    _translate('Follow-up at 9 months for negative first EID PCR results');
};
