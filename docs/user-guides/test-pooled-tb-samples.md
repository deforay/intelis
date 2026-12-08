---
description: Test up to 4 sputum samples on one GeneXpert MTB/RIF Ultra cartridge, and record the results in InteLIS.
audience: [lab-staff]
module: [tb]
type: how-to
reviewed: 2026-12-08
reviewed_against: 5.8.8
---
# Test pooled TB samples on GeneXpert

Test up to 4 sputum samples on one GeneXpert MTB/RIF Ultra cartridge. If the
pool is negative, every sample in it is negative. If not, each sample is tested
again on its own cartridge.

## Before starting

- InteLIS 5.7.90 or later
- The GeneXpert connected through the [Interface Tool](../guides/setting-up-interfacing-tool.md)
- Samples [registered](register-a-request.md), received at the lab and not
  rejected
- Permission to manage batches
- **Record a negative GeneXpert pool on every sample in it** set to **Yes** on
  the STS, in the **TB Settings** panel of **ADMIN → Settings → General
  Configuration**. The STS administrator sets it, and only if the national
  programme accepts pooled testing for release. While it is **No**, a negative
  pool gives no result and each sample needs **MTB not detected** entered by
  hand.

Follow the national guidelines on which samples may be pooled and how to
prepare a pooled cartridge.

## Create the pooled batch

1. Go to **TUBERCULOSIS → Request Management → Manage Batch**.
2. Select **Create New Batch**.
3. Choose the GeneXpert in **Testing Platform**.
4. Move the samples into the batch on the right.
5. Select **Save and Next**.
6. In **GeneXpert sputum pooling**, choose the pool size, for example
   **4 samples per pool**.
7. Drag the samples into pooling order. Each sample shows its pool, for
   example **Pool 1**.
8. Select **Save**.
9. In the **Manage Batch** list, select **Batch PDF** for the batch.
10. Print the worksheet.

After printing, or once a pool has a result, the pools cannot change. The batch also cannot be renamed or
deleted. Put any further samples in a new batch.

??? question "If a sample shows Test individually"

    The sample was in a pool before, or it is the last one left over. It runs
    on its own cartridge with its own sample code.

## Run each cartridge

The worksheet has one row per cartridge. For each row:

1. Prepare the cartridge. A **POOL-** row holds all the samples listed in it.
   Any other row holds one sample.
2. Write the row's code on the cartridge.
3. At the GeneXpert's sample ID prompt, scan the row's barcode.

A **Control** row has no barcode. Run the control as the GeneXpert SOP
describes.

If the code is typed instead, copy every character, including **POOL-**.

## Act on the result

The Interface Tool sends each result to InteLIS, which applies it to every
sample in the pool.

=== "Pool negative"

    Each sample in the pool gets **MTB not detected**, with the comment
    **Pool POOL-… NOT DETECTED, pooled with** and the other sample codes.

    1. Open each sample in **Enter Result Manually**.
    2. Complete the result as for any other sample.
    3. [Review and approve](approve-results.md) the result.

=== "Pool positive, trace, invalid or error"

    InteLIS records no result on the samples and removes them from the batch.

    1. Go to **TUBERCULOSIS → Request Management → Manage Batch**.
    2. Select **Create New Batch**.
    3. Move the samples into the batch. Each one reads **Pool not negative:
       test individually**.
    4. Run each sample on its own cartridge with its own sample code.

    InteLIS never pools these samples again.

??? failure "If no sample in the pool has a result"

    Check the sample ID in the GeneXpert test report. If it is not the pool
    code, the result could not be matched.

    If the pool code is right and the pool was negative, check the setting in
    [Before starting](#before-starting). Enter **MTB not detected** on each
    sample by hand.

    Otherwise a sample in the pool is rejected or already has a final result.
    Test each sample in the pool on its own.

## Check the run is complete

- Every sample of a negative pool has **MTB not detected**.
- Every sample of a pool that was not negative shows **This sample was in
  GeneXpert pool …, which was not negative. Test this sample on its own.** on
  its result page.
- Every cartridge on the worksheet has a result.
