---
description: Reference for every setting on the General Configuration page, what each controls, and how to confirm a change took effect.
audience: [system-admin, lab-admin]
module: [all]
type: reference
reviewed: 2027-01-02
reviewed_against: 5.9.49
---

# General configuration settings

Reference for **ADMIN → Settings → General Configuration**. Every
setting applies to every user of the installation at once.

The settings listed under
[Changes that need agreement](administer-intelis.md#changes-that-need-agreement)
need the national team's agreement first.

## Change a setting

1. Go to **ADMIN → Settings → General Configuration**. The page opens
   read-only.
2. Select **Edit General Configuration**.
3. Find the setting with **Search settings by keyword**, or select its
   section in the list on the left.
4. Change the setting.
5. Select **Save**.
6. On the STS, InteLIS may show a list of changes that go to all labs. Check
   the list, type `ALL LABS`, and select **Change All Labs**. See
   [Settings sent to all labs](#settings-sent-to-all-labs).
7. Check the effect with the matching row under
   [Confirm a change](#confirm-a-change).

On a cloud LIS that several labs share, a user of one lab can read this page but
cannot save it.

## Settings sent to all labs

The STS sends some settings to every lab at the next sync. On the STS, these
settings show **Sent to all labs** under their name. On a LIS, they show **The
STS can replace this value**, because a later change on the STS overwrites the
value of the lab.

To see only these settings, select **Only settings sent to all labs** on the
STS, or **Only settings that the STS can replace** on a LIS.

The panels below follow the order of the page. The panels under **General**
apply to all tests. Each test has its own panel under **Tests**, which appears
only when the installation runs that test.

## Country and Language

| Setting | Controls |
| --- | --- |
| Country of Installation | The request form layout. Each country has its own form |
| Default Time Zone | The time zone stamped on every record |
| System Locale | The interface language |
| Date Format | How dates display across InteLIS: **DD-MMM-YYYY** (22-Sep-2026) or **DD-MM-YYYY** (22-09-2026) |
| Support Email | The address that receives support requests. Blank hides the **Support** link. Requests go through the same mail server as result emails, from the address on **Edit Test Result Email Configuration** |
| Default Phone Prefix | The country dialling prefix |
| Maximum Length of Phone Number | The longest phone number that forms accept, without the prefix |

## Users and Privacy

| Setting | Controls |
| --- | --- |
| Offer to Encrypt Patient Details | Whether request and patient forms ask to encrypt the name and ID of the patient. The question appears only when the server has a **Patient Encryption Key**. On some country forms it always appears |
| Patient Encryption Key | Read-only. Shows **Key saved** with an ID, or **No key yet**. Servers with the same ID have the same key |
| Allow users to Edit Profile | Whether users may change their own details |
| Track Page Usage | Whether InteLIS records the pages each user opens. **Yes** by default. Feeds the Page Usage page |
| Training Mode | Marks the installation as practice, and shows a banner |
| Training Mode Text | The text of the banner. Shown only when **Training Mode** is on |

??? warning "Country of Installation and Training Mode"

    Changing **Country of Installation** changes the form every user sees. The
    new form may not carry the fields the old one did.

    **Training Mode** belongs on a practice installation only. Never turn it on
    for an installation holding real patient records.

    **Training Mode** only shows the banner, and prints its text on some result
    forms. It does not stop the installation from syncing with the STS,
    emailing results or importing analyzer results. To stop a practice
    installation from syncing with the live STS, set its **Instance Type** to
    **Standalone** under **System Admin**. See
    [Use the System Admin area](admin-system-administration.md).

## Samples and Results

| Setting | Controls |
| --- | --- |
| Allow the Same User to Review and Approve | Whether one person may both review and approve a result |
| Approve Interface Tool Results Automatically | Whether results that arrive through the Interface Tool are approved with no human check. **Yes** by default. It is separate from the API setting of each test |
| Sample Expiry Days | Days after collection before a sample still awaiting a result is marked Expired. Required, at least 90 |
| Sample Lock Days | Days after the last change before an Accepted or Rejected sample is locked against edits. Required, at least 7 |
| Import Results with Unknown Sample IDs | Whether a manual import accepts rows whose Sample ID InteLIS does not hold |

!!! warning "Interface Tool results are approved automatically by default"

    With the default **Yes**, Interface Tool results are accepted without review,
    even when every Auto Approve API Results setting is off. If people must
    review these results, set **Approve Interface Tool Results Automatically** to
    **No**. Then confirm that the next analyzer result waits for approval and
    is not Accepted.

## Printing and Export

| Setting | Controls |
| --- | --- |
| Header | The heading printed on reports |
| Logo Image | The logo printed on reports |
| Patient Name Format | **First Name + Last Name**, **Full Name**, or **Hide Patient Name** |
| Show Emoticon/Smiley | Whether result PDFs show a smiley. Only some country forms use it |
| Batch PDF Layout | **Standard** or **Compact** |
| Barcode Format | `C39`, `C39+`, `C128` or `QRCODE` |
| Sample ID Barcode Label Printing | **Off**, **Zebra Printer** or **Dymo LabelWriter 450**. Zebra and Dymo add a required **Zebra Label Format** or **DYMO Label Format** box holding the label template |
| CSV Delimiter, CSV Enclosure | How exported CSV files are separated and quoted |
| Test Type Templates | A PDF template per test type, with its **Header Margin**, for result reports |

Set **Patient Name Format** to **Hide Patient Name** where result PDFs travel by
a route that must not carry patient names.

## Connections

| Setting | Controls |
| --- | --- |
| STS Connection | Read-only, and shown only on a LIS. **Connected** means that the lab has a token that the STS accepts. Check the time of the last sync beside it. **Not connected** means that the lab cannot sync until it gets a setup key from the STS admin |
| Sync Requests of the Last (Days) | How far back each sync looks for requests that changed |
| Labs Accept Commands from the STS | Whether a lab runs the commands that the STS sends |
| Labs Accept Updates Started from the STS | Whether the STS can start an InteLIS update at a lab |
| Limit API Users to Their Own Facilities | Whether the API refuses samples of facilities that are not mapped to the user. Shown only on the STS |
| Renew API Tokens After (Days) | The age at which an API token is replaced. `0` means never |
| Allow Interface Tool Connections | Whether the Interface Tool API is open, and whether the **Interface Tool Connections** panel appears on testing labs. **No** by default |
| Show Tablets Page | Whether the menu shows **Admin → Monitoring → Tablets**. **Automatic: once a tablet has connected** is the default. **Yes** always shows it. **No** always hides it |
| National Dashboard Connection | Read-only. **Off** means that there is no URL, so InteLIS sends nothing. **Connected** means that InteLIS sends data to the dashboard (Smart Connect). **Not connected yet** means that InteLIS tries again at each sync. To turn the connection off, remove the URL. The key stays saved |
| National Dashboard URL | The address of Smart Connect. InteLIS checks a new URL when you leave the field, and saves it only if Smart Connect answers there |
| National Dashboard Key | The key that connects this server to the National Dashboard (Smart Connect). Shows **Key saved** with the last characters of the key, or **No key yet**. On a lab it is read-only, because the key comes from the STS. See [Add or replace the National Dashboard Key](#add-or-replace-the-national-dashboard-key) |

## Add or replace the National Dashboard Key

Do this on the STS. A server without an STS has its own key.

1. Ask the administrator of the National Dashboard for the key.
2. Select **Edit General Configuration** and go to **Connections**.
3. Check that **National Dashboard URL** is correct.
4. Select **Add Key** or **Replace Key**, and paste the key.
5. Leave the field. InteLIS checks the key with the dashboard and shows the
   result under the field. A correct key connects this server at once.
6. Select **Save**. On the STS, confirm the change for all labs.

InteLIS saves only a key that the dashboard accepts. Labs that are already
connected to the dashboard stay connected.

## Test panels

Each test has its own panel: **Viral Load Settings**, **EID Settings**, **CD4
Settings**, **TB Settings**, **Hepatitis Settings**, **Covid-19 Settings** and
**Custom Tests Settings**. A change in one panel does not
reach the others.

| Setting | Controls | Panels |
| --- | --- | --- |
| Sample ID Format | How this module's Sample IDs are built. See [Sample ID formats](#sample-id-formats) | All |
| Minimum Patient ID Length | The shortest patient identifier the request form accepts | All |
| Copy Request On Save and Next Form | Whether **Save and Next** carries the previous request's values forward | Viral Load, EID, Covid-19. Only some country forms use it |
| VL, EID, COVID-19 or TB Auto Approve API Results | Whether results arriving through the API are approved with no human check | Viral Load, EID, Covid-19, TB |
| Show Participant Name in VL, EID, COVID-19, Hepatitis, TB or CD4 Manifest, Show Participant Name in Custom Lab Tests Manifest | Whether the participant name prints on this module's manifest | All |
| Covid-19 Positive Confirmatory Tests Required | Whether a positive COVID-19 result needs a confirmatory test | Covid-19 |
| Show Tests Table in Result PDF | Whether the result PDF lists each test that was done | Covid-19, Custom Tests |

**Viral Load Settings** carries these as well:

| Setting | Controls |
| --- | --- |
| Viral Load Threshold Limit | The value from which a result counts as high |
| VL Monthly Target | **Enable** or **Disable**. Enabled, the dashboard shows each lab's work against its targets. The targets themselves are set per testing lab, under [Set up a testing lab](admin-facilities.md#set-up-a-testing-lab) |
| Interpret and Convert VL Results | Whether InteLIS converts and interprets imported viral load values |
| Display VL Log Result | Whether the log value prints beside the copies per millilitre |
| High Viral Load Message | The message printed on a result at or above the threshold |
| Low Viral Load Message | The message printed on a result below the threshold |
| Viral Load Export Format | **Default Format** or **CRESAR Format**. Only some country forms use it |

**TB Settings** carries this as well:

| Setting | Default | Controls |
| --- | --- | --- |
| Record a negative GeneXpert pool on every sample in it | **No** | Whether InteLIS records a negative GeneXpert pool result as **MTB not detected** on every sample in the pool. Set it to **Yes** only if the national programme accepts pooled testing for release. InteLIS never records a pool that is not negative this way. Set it on the STS, which sends it to every lab. See [Test pooled TB samples on GeneXpert](test-pooled-tb-samples.md) |

??? warning "Auto Approve API Results"

    Results arriving through the API are released with no human check. This is
    safe where the analyzer is trusted and the batch workflow is followed. It is
    not safe where Sample IDs are typed on the analyzer by hand.

## Sample ID formats

Each module has its own format and prefix. The page shows an example of the next
Sample IDs under the format. The running number has at least four
digits and restarts each year.

| Format | Builds | Example with prefix `VL` |
| --- | --- | --- |
| Year | Prefix, 2-digit year, number | `VL260001` |
| Month and year | Prefix, month, 2-digit year, number | `VL08260001` |
| Province code and date | Province code, date as YYMMDD, number | `122608190001` |
| Year and province code | 2-digit year, province code, prefix, number. Only some country forms use it | `2612VL0001` |
| Numeric, Alpha Numeric | Prefix, number. No date | `VL0001` |

Samples registered on the STS carry a leading `R`. On some country forms every
Sample ID carries an extra leading `R`.
Where a lab code is
appended, a hyphen separates it from the running number, as in
`VL0826-NMC-0019`.

A new format or prefix applies to samples registered from that moment. Existing
samples keep the old one, so the lab holds two schemes at once.

## Confirm a change

| Change | Check |
| --- | --- |
| Date Format, Header, Logo Image | Open a report and read it |
| Sample ID Format | Register one request and read the Sample ID issued |
| Barcode Format | Print a batch PDF and scan a barcode |
| Allow the Same User to Review and Approve | Review one result, then try to approve that same result |
| Auto Approve API Results | Send one result through the API and read its status |
| VL Monthly Target | Open the dashboard and find the target charts |
| Result PDF settings | Print one result PDF |
| Sample Lock Days | Open an Accepted or Rejected sample not changed for longer than the limit and try to edit it |
