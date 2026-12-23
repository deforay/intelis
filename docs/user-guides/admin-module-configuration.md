---
description: Add, retire and locate the dropdown list entries used on request forms for each module, and set up a Custom Test type.
audience: [lab-admin, system-admin]
module: [all]
type: how-to
reviewed: 2026-11-20
reviewed_against: 5.8.10
---

# Maintain the request form lists

Add, correct and retire the options offered in the dropdown lists of the
request forms. Each module keeps its own lists. A few lists are shared by every
module.

An option a user cannot find on the request form is almost always inactive, or
was added under a different module.

## Before starting

- An account with administrator rights

## Where each list is

**ADMIN → Test Settings** has its own menu on the left. It shows each test the
installation runs, with that test's lists. The menu stays on every list page.
To leave it, select **Back to main menu** at the top.

| Test | Lists |
| --- | --- |
| HIV Viral Load | Sample Types, Test Reasons, Results, Rejection Reasons, Test Failure Reasons, Recommended Corrective Actions, ART Regimen |
| EID | Sample Types, Test Reasons, Results, Rejection Reasons, Recommended Corrective Actions |
| COVID-19 | Sample Types, Test Reasons, Results, Rejection Reasons, Recommended Corrective Actions, Comorbidities, Symptoms, QC Test Kits |
| Hepatitis | Sample Types, Test Reasons, Results, Rejection Reasons, Comorbidities, Risk Factors |
| TB | Sample Types, Test Reasons, Results, Rejection Reasons, Recommended Corrective Actions |
| CD4 | Sample Types, Test Reasons, Rejection Reasons |
| Custom Tests | Test Type Configuration, Sample Types, Test Reasons, Rejection Reasons, Test Failure Reasons, Symptoms, Test Result Units, Test Methods, Test Categories |

The lists that serve every module sit under **ADMIN → Reference Lists**:
Geographical Divisions, Implementation Partners and Funding Sources. On a
LIS, Lab Storage sits under **ADMIN → Settings**. A standalone installation
shows no Lab Storage menu item.

A sample type added under HIV Viral Load does not reach the EID form. Add
it under each test that needs it.

## Add an entry

**Choose the installation type, then follow its steps from top to bottom.**

=== "STS or standalone"

    1. Go to **ADMIN → Test Settings**, select the test on the left, then
       select **Open** next to the list. For example, select **HIV Viral Load**,
       then **Sample Types**. For a shared list, go to **ADMIN → Reference
       Lists** and select the list.
    2. Select the add button at the top right of the list. It is named after
       the list, such as **Add VL Sample Type**.

        ??? info "Add button on each list"

            | List | Button |
            | --- | --- |
            | HIV Viral Load | **Add VL Sample Type**, **Add VL Sample Rejection Reason**, **Add VL Test Reason**, **Add VL Result**, **Add VL ART Regimen**, **Add VL Test Failure Reason** (on Test Failure Reasons), **Add Recommended Corrective Actions** |
            | EID | **Add EID Sample Type**, **Add EID Sample Rejection Reason**, **Add EID Test Reason**, **Add EID Result** |
            | COVID-19 | **Add Covid-19 Sample Type**, **Add COVID-19 Sample Rejection Reason**, **Add COVID-19 Test Reason**, **Add COVID-19 Result**, **Add COVID-19 Symptom**, **Add COVID-19 Comorbidity**, **Add COVID-19 QC Test Kit** |
            | Hepatitis | **Add Hepatitis Sample Type**, **Add Hepatitis Sample Rejection Reason**, **Add Hepatitis Test Reason**, **Add Hepatitis Result**, **Add Hepatitis Comorbidity**, **Add Hepatitis Risk Factor** |
            | TB | **Add TB Sample Type**, **Add TB Sample Rejection Reason**, **Add TB Test Reason**, **Add TB Result** |
            | CD4 | **Add CD4 Sample Type**, **Add CD4 Sample Rejection Reason**, **Add CD4 Test Reason** |
            | Custom Tests | **Add Sample Type**, **Add Testing Reason**, **Add Test Failure Reason**, **Add Symptom**, **Add Sample Rejection Reason**, **Add Test Result Units**, **Add Test Method**, **Add Test Category**, **Add Test Type** |
            | Reference Lists | **Add Geographical Division**, **Add Implementation Partner**, **Add Funding Source** |

    3. Enter the name of the entry, and its code where the form asks for one.
    4. Set the status to **Active**.
    5. Select **Submit**.
    6. Open the request form. The entry appears in its dropdown.

    ??? info "Adding a district"

        On **Geographical Divisions**, leave **Parent Geographical Division**
        blank when adding a province. Set it to the province when adding a
        district. A district with no parent appears under no province on the
        request form.

    ??? info "On a standalone installation"

        On a standalone installation, Geographical Divisions and the lists on
        Custom Tests (except Test Type Configuration) show no add button.
        They are maintained on the STS only.

=== "LIS"

    A LIS shows these lists without add buttons. The lists come from the STS.

    1. Ask the STS administrator to add the entry on the STS.
    2. Once it is added, select **Force Remote Sync** at the bottom right of any
       LIS page.
    3. Open the request form. The entry appears in its dropdown.

    ??? info "Lab Storage is maintained by the lab"

        Lab Storage is maintained by the lab: on the LIS, or on the STS by a
        testing-lab user with the built-in Admin role.
        **ADMIN → Settings → Lab Storage**
        belongs to the lab. Select **Add Lab Freezer/Storage** there to add a
        freezer.

## Retire an entry

Set entries inactive instead of deleting them. An inactive entry leaves the
form, and stays readable on the records that already use it.

1. Open the list, as in step 1 of [Add an entry](#add-an-entry).
2. In the entry's row, set the status to **Inactive**.
3. Select **OK** to confirm.
4. Open the request form. The entry is no longer offered.

??? info "If the row has no status list"

    Select **Edit** on the row, set the status to **Inactive**, and select
    **Submit**. On a LIS, the status cannot be changed. Retire the entry on the
    STS. On a standalone installation, retire entries under Custom Tests
    on the STS.

??? warning "Renaming or removing a province or district"

    The facilities under it lose their link, and the location filters on every
    report stop matching. Agree the change with the national team first.

    To fold a duplicate province or district into another, use **Merge
    Geographical Divisions** on the Geographical Divisions list. It is on the
    STS only.

## Set up a Custom Test

A Custom Test is a test type that is not one of the built-in modules. It is
defined under **ADMIN → Test Settings**, **Custom Tests**, under
**Test Type Configuration**.

1. Add at least one entry under **Test Methods**. Every result group needs
   one. Add units under **Test Result Units** if results carry a unit.
2. Add the sample types, test reasons and rejection reasons it needs, under
   the matching lists of Custom Tests.
3. Go to **ADMIN → Test Settings**, select **Custom Tests**, then
   select **Test Type Configuration**.
4. Select **Add Test Type** and define the test, or select **Import Test
   Type** to load one exported from another installation.

### Allow samples collected outside any clinic

Outreach samples come from a school, a village or a campaign. They have a
province and a district, but no clinic. Each Custom Test allows them or not.

1. On the STS, or on a standalone installation, go to **ADMIN → Test
   Settings**, select **Custom Tests**, then **Test Type Configuration**.
2. Select **Edit** on the test.
3. Set **Allow Outreach samples (no clinic)** to **Yes**.
4. Select **Submit**.

InteLIS adds one facility named **Outreach** for the whole country. Do not add
an Outreach facility for each district. Each sample keeps its own district.
Each lab receives the option and the facility at its next sync.

??? info "For STS users limited to some facilities"

    Add **Outreach** to the facilities of each user who registers these
    samples. The user then sees the Outreach samples of every district.

To register a sample, see
[Register an Outreach sample](register-a-request.md#register-an-outreach-sample).

### Record results from an analyzer

InteLIS records an analyzer's results on a Custom Test when the test says what
the analyzer sends. The analyzer must already be
[connected to InteLIS](../guides/setting-up-interfacing-tool.md).

1. Under **Test Type Configuration**, edit the test.
2. In the result group, enter the name the analyzer gives the test in
   **Analyzer Test Names**. Separate several names with commas.
3. Select one test method in that group. No other group can have the same
   method. A panel, such as HPV 16 and
   HPV 18/45, needs one result group for each result.
4. Next to each answer, enter what the analyzer sends for it in
   **Analyzer Values**. For example, enter `POS, DETECTED` next to Positive.
   A value that is the same as the answer needs no entry.
5. For a number, select every unit the analyzer sends under
   **Test Result Unit**. InteLIS does not convert units.
6. Select **Submit**.

InteLIS looks for a result with a listed name only among samples of that Custom
Test. Do not list the name of a test that another module, such as Viral Load,
records.

Each result appears as a test on the sample's result page. The lab still
reviews it and enters the final interpretation.

??? info "Results that InteLIS leaves for the lab to enter"

    InteLIS does not record a result when:

    - the test does not list the analyzer's name, value or unit
    - the result is not a plain number, such as `<20`, in a numeric group
    - the sample is rejected or locked, or already has a final interpretation
    - two samples of the test have the same code

    The system log shows the name, unit or value to add. Add it to the
    test, and the next result is recorded. Results that arrived earlier are
    not read again by themselves. Enter them by hand.

## Confirm it worked

| Change | Check |
| --- | --- |
| New entry | It appears in its dropdown on the request form |
| Retired entry | It leaves the form and stays readable on an existing record |
| New district | It appears under its province on the request form |
| New Custom Test | It appears in the Custom Tests request form |
