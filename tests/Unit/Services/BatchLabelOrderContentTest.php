<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\BatchService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The batch positions page lists a batch from its saved label order.
 *
 * The order was saved before any later change to the batch, so it can name a
 * sample taken out of the batch since and miss one put in since. The page
 * must still list every sample now in the batch, each once, and no other.
 */
final class BatchLabelOrderContentTest extends TestCase
{
    private const CONTROLS = [
        'in_house_controls_1' => 'IHC 1',
        'manufacturer_controls_1' => 'MC 1',
        'calibrators_1' => 'Cal 1',
    ];

    private function service(): BatchService
    {
        // Neither branch reads the database, so no connection is needed.
        return (new ReflectionClass(BatchService::class))->newInstanceWithoutConstructor();
    }

    /** @param list<int> $ids */
    private static function samples(array $ids): array
    {
        return array_map(static fn(int $id): array => [
            'vl_sample_id' => $id,
            'sample_code' => 'C' . $id,
            'patient_art_no' => 'P' . $id,
        ], $ids);
    }

    /** @param list<int> $sampleIds */
    private static function savedOrder(array $sampleIds): string
    {
        $order = array_keys(self::CONTROLS);
        foreach ($sampleIds as $id) {
            $order[] = 's_' . $id;
        }
        return json_encode($order);
    }

    /**
     * @param list<array<string, mixed>> $samples
     * @return list<string>
     */
    private function displayOrder(string $labelOrder, array $samples): array
    {
        $result = $this->service()->generateLabelOrderContent(
            ['label_order' => $labelOrder, 'control_names' => json_encode(self::CONTROLS)],
            self::CONTROLS,
            $samples,
            count($samples),
            'vl_sample_id',
            'patient_art_no',
            'form_vl',
            'vl',
            array_column($samples, 'vl_sample_id')
        );
        return $result['displayOrder'];
    }

    /** @return list<string> */
    private static function sampleEntries(array $displayOrder): array
    {
        return array_values(array_filter($displayOrder, static fn(string $e): bool => str_starts_with($e, 's_')));
    }

    public function testTwoSamplesSwappedSinceTheOrderWasSavedAreAllListed(): void
    {
        // Saved with samples 1-93; then 92 and 93 were taken out and 94 and 95 put in.
        $saved = self::savedOrder(range(1, 93));
        $now = self::samples(array_merge(range(1, 91), [94, 95]));

        $order = $this->displayOrder($saved, $now);
        $samples = self::sampleEntries($order);

        $this->assertCount(93, $samples);
        $this->assertNotContains('s_92', $samples);
        $this->assertNotContains('s_93', $samples);
        // The saved arrangement is kept; the new samples go at the end.
        $this->assertSame('s_1', $samples[0]);
        $this->assertSame(['s_94', 's_95'], array_slice($samples, -2));
        $this->assertCount(96, $order, 'three controls and 93 samples');
    }

    public function testTheSavedArrangementIsKeptWhenTheBatchIsUnchanged(): void
    {
        $saved = self::savedOrder([3, 1, 2]);
        $order = $this->displayOrder($saved, self::samples([1, 2, 3]));

        $this->assertSame(array_merge(array_keys(self::CONTROLS), ['s_3', 's_1', 's_2']), $order);
    }

    public function testASampleNamedTwiceInTheSavedOrderIsListedOnce(): void
    {
        $saved = json_encode(array_merge(array_keys(self::CONTROLS), ['s_1', 's_2', 's_1']));
        $order = $this->displayOrder($saved, self::samples([1, 2]));

        $this->assertSame(['s_1', 's_2'], self::sampleEntries($order));
    }

    public function testTheWorksheetOrderDropsSamplesTakenOutAndAddsThosePutIn(): void
    {
        $saved = ['A1' => 'in_house_controls_1', 'A2' => 's_9', 'A3' => 's_1', 'A4' => 's_1', 'A5' => 'calibrators_1'];

        $this->assertSame(
            ['in_house_controls_1', 's_1', 'calibrators_1', 's_2'],
            BatchService::worksheetOrder($saved, [1, 2], ['in_house_controls_1' => 'IHC', 'calibrators_1' => 'Cal'])
        );
    }

    public function testTheWorksheetIsBuiltAgainWhenTheControlsChanged(): void
    {
        // As the positions page builds it: the controls now, then the samples.
        $saved = ['s_2', 'in_house_controls_1', 's_1'];
        $now = ['in_house_controls_1' => 'IHC', 'calibrators_1' => 'Cal'];

        $this->assertSame(
            ['in_house_controls_1', 'calibrators_1', 's_1', 's_2'],
            BatchService::worksheetOrder($saved, [1, 2], $now)
        );
        $this->assertSame(
            $this->content(json_encode($saved), self::samples([1, 2]), $now)['displayOrder'],
            BatchService::worksheetOrder($saved, [1, 2], $now)
        );
    }

    public function testAControlReplacedByAnotherIsAChange(): void
    {
        // As many controls as saved, but not the same one.
        $saved = json_encode(['s_1', 'in_house_controls_1']);
        $now = ['calibrators_1' => 'Cal'];

        $this->assertSame(['calibrators_1', 's_1'], $this->content($saved, self::samples([1]), $now)['displayOrder']);
        $this->assertSame(['calibrators_1', 's_1'], BatchService::worksheetOrder(json_decode($saved), [1], $now));
    }

    public function testWithNoControlNamesTheSavedControlsStand(): void
    {
        $saved = ['s_2', 'in_house_controls_1', 's_1'];

        $this->assertSame(['s_2', 'in_house_controls_1', 's_1'], BatchService::worksheetOrder($saved, [1, 2], null));
        $this->assertSame(
            ['s_2', 'in_house_controls_1', 's_1'],
            $this->content(json_encode($saved), self::samples([1, 2]), [])['displayOrder']
        );
    }

    public function testAnotherBatchsControlNamesDoNotChangeTheSavedControls(): void
    {
        // The batch has no names of its own; the page labels its controls by the
        // names of the machine's last batch, which has other controls.
        $saved = ['s_2', 'in_house_controls_1', 's_1'];
        $machineNames = ['in_house_controls_1' => 'Their QC', 'calibrators_1' => 'Cal', 'calibrators_2' => 'Cal 2'];
        $result = $this->content(json_encode($saved), self::samples([1, 2]), [], $machineNames);

        $this->assertSame($saved, $result['displayOrder']);
        // Neither the label nor the field the operator saves carries the other batch's name.
        $this->assertStringNotContainsString('Their QC', $result['content']);
        $this->assertStringNotContainsString('Their QC', $result['labelNewContent']);
        $this->assertStringContainsString('In-House Control', $result['labelNewContent']);
        $this->assertStringContainsString('value=""', $result['labelNewContent']);
        $this->assertSame($saved, BatchService::worksheetOrder($saved, [1, 2], null));
    }

    public function testThePoolOrderKeepsASampleTakenOutOfTheBatchInItsPlace(): void
    {
        // A fixed pool keeps sample 1 after it left the batch; sample 3 is new.
        $saved = ['s_1', 'in_house_controls_1', 's_2'];
        $names = ['in_house_controls_1' => 'IHC'];

        $this->assertSame(['in_house_controls_1', 's_2', 's_3'], BatchService::worksheetOrder($saved, [2, 3], $names));
        $this->assertSame(
            ['s_1', 'in_house_controls_1', 's_2', 's_3'],
            BatchService::worksheetOrder($saved, [2, 3], $names, true)
        );
    }

    public function testThePoolOrderKeepsTheSavedSamplesWhenTheControlsChange(): void
    {
        $saved = ['s_2', 'in_house_controls_1', 's_1', 's_2'];
        $now = ['calibrators_1' => 'Cal'];

        $this->assertSame(['calibrators_1', 's_1', 's_3'], BatchService::worksheetOrder($saved, [1, 3], $now));
        $this->assertSame(
            ['calibrators_1', 's_2', 's_1', 's_3'],
            BatchService::worksheetOrder($saved, [1, 3], $now, true)
        );
    }

    public function testASampleSavedUnderAnotherSpellingIsListedOnce(): void
    {
        // The save reads s_01 as sample 1, so it is sample 1 in its saved place.
        $saved = ['s_01', 's_2'];

        $this->assertSame(['s_1', 's_2'], BatchService::worksheetOrder($saved, [1, 2], null));
        $this->assertSame(['s_1', 's_2'], BatchService::worksheetOrder($saved, [1, 2], null, true));
        $page = $this->content(json_encode($saved), self::samples([1, 2]), []);
        $this->assertSame(['s_1', 's_2'], $page['displayOrder']);
    }

    public function testAControlSavedTwiceIsListedOnce(): void
    {
        $saved = ['in_house_controls_1', 's_1', 'in_house_controls_1'];
        $now = ['in_house_controls_1' => 'IHC'];
        $result = $this->content(json_encode($saved), self::samples([1]), $now);

        $this->assertSame(['in_house_controls_1', 's_1'], $result['displayOrder']);
        $this->assertSame(1, substr_count($result['labelNewContent'], 'name="controls[in_house_controls_1]"'));
        $this->assertSame(['in_house_controls_1', 's_1'], BatchService::worksheetOrder($saved, [1], $now));
    }

    public function testAnEmptySavedOrderKeepsTheBatchsControls(): void
    {
        $result = $this->content('[]', self::samples([1, 2]));

        $this->assertSame(array_merge(array_keys(self::CONTROLS), ['s_1', 's_2']), $result['displayOrder']);
        $this->assertStringContainsString('name="controls[calibrators_1]"', $result['labelNewContent']);
    }

    public function testAControlSavedUnderItsNameIsThatControl(): void
    {
        // An older page saved the control as "Positive", not in_house_controls_1.
        $saved = ['s_2', 's_1', 'Positive'];
        $now = ['in_house_controls_1' => 'Positive'];

        $expected = ['s_2', 's_1', 'in_house_controls_1'];
        $this->assertSame($expected, $this->content(json_encode($saved), self::samples([1, 2]), $now)['displayOrder']);
        $this->assertSame($expected, BatchService::worksheetOrder($saved, [1, 2], $now));
    }

    public function testTwoControlsSavedUnderOneNameEachKeepTheirPlace(): void
    {
        $saved = ['s_2', 'Positive', 's_1', 'Positive'];
        $now = ['in_house_controls_1' => 'Positive', 'calibrators_1' => 'Positive'];

        $expected = ['s_2', 'in_house_controls_1', 's_1', 'calibrators_1'];
        $this->assertSame($expected, $this->content(json_encode($saved), self::samples([1, 2]), $now)['displayOrder']);
        $this->assertSame($expected, BatchService::worksheetOrder($saved, [1, 2], $now));
    }

    public function testANameIsNotReadAsAControlTheOrderPlacesByItsEntry(): void
    {
        $saved = ['s_2', 'in_house_controls_1', 's_1', 'Positive'];
        $now = ['in_house_controls_1' => 'Positive', 'calibrators_1' => 'Positive'];

        $expected = ['s_2', 'in_house_controls_1', 's_1', 'calibrators_1'];
        $this->assertSame($expected, $this->content(json_encode($saved), self::samples([1, 2]), $now)['displayOrder']);
        $this->assertSame($expected, BatchService::worksheetOrder($saved, [1, 2], $now));
    }

    public function testAnAlphaNumericOrderGoesByItsPositions(): void
    {
        // Saved as a JSON object whose members are not listed in plate order.
        $saved = ['A2' => 's_2', 'B1' => 'in_house_controls_1', 'A1' => 's_1'];
        $now = ['in_house_controls_1' => 'IHC'];

        $expected = ['s_1', 's_2', 'in_house_controls_1'];
        $this->assertSame($expected, BatchService::worksheetOrder($saved, [1, 2], $now));
        $this->assertSame($expected, $this->content(json_encode($saved), self::samples([1, 2]), $now)['displayOrder']);
    }

    public function testANumericOrderGoesByItsPositions(): void
    {
        // Saved with JSON_FORCE_OBJECT, so keyed 0, 1, 2: listed out of order here.
        $saved = json_decode('{"1":"s_2","2":"in_house_controls_1","0":"s_1"}', true);
        $now = ['in_house_controls_1' => 'IHC'];

        $this->assertSame(['s_1', 's_2', 'in_house_controls_1'], BatchService::worksheetOrder($saved, [1, 2], $now));
    }

    public function testThePageLabelsAControlAsTheWorksheetDoes(): void
    {
        // A label left empty is saved as "In House Controls 1": shown as the default.
        $now = ['in_house_controls_1' => 'In House Controls 1', 'calibrators_1' => 'Positive QC'];
        $saved = json_encode(['in_house_controls_1', 'calibrators_1', 's_1']);
        $result = $this->content($saved, self::samples([1]), $now);

        $this->assertStringContainsString('>In-House Control 1</li>', $result['content']);
        $this->assertStringContainsString('>Positive QC</li>', $result['content']);
        $this->assertStringContainsString('<th>In-House Control 1 :</th>', $result['labelNewContent']);
        // The field keeps what was saved.
        $this->assertStringContainsString('value="In House Controls 1"', $result['labelNewContent']);
    }

    public function testWhatWasSavedDecidesHowThePositionsAreBuilt(): void
    {
        $names = json_encode(['calibrators_1' => 'Positive QC']);

        $this->assertTrue(BatchService::usesSavedOrder(['label_order' => '["s_1"]']));
        // An empty or unreadable order is built from the batch's controls, if it names them,
        $this->assertTrue(BatchService::usesSavedOrder(['label_order' => '[]', 'control_names' => $names]));
        $this->assertTrue(BatchService::usesSavedOrder(['label_order' => '["s_1"', 'control_names' => $names]));
        // and otherwise as for a new batch, with the instrument's controls.
        $this->assertFalse(BatchService::usesSavedOrder(['label_order' => '[]', 'control_names' => null]));
        $this->assertFalse(BatchService::usesSavedOrder(['label_order' => '["s_1"', 'control_names' => '{}']));
        $this->assertFalse(BatchService::usesSavedOrder(['label_order' => '', 'control_names' => $names]));
        $this->assertFalse(BatchService::usesSavedOrder(['label_order' => null]));
    }

    public function testAControlNamedLikeASampleIsNoControl(): void
    {
        $now = ['s_1' => 'QC'];

        $this->assertSame(['s_1'], $this->content(json_encode(['s_1']), self::samples([1]), $now)['displayOrder']);
        $this->assertSame(['s_1'], BatchService::worksheetOrder(['s_1'], [1], $now));
    }

    public function testAControlLabelIsEscapedInItsField(): void
    {
        $now = ['in_house_controls_1' => 'Low "QC" &lt;5'];
        $saved = json_encode(['in_house_controls_1', 's_1']);
        $fields = $this->content($saved, self::samples([1]), $now)['labelNewContent'];

        $this->assertStringContainsString('value="Low &quot;QC&quot; &lt;5"', $fields);
    }

    public function testTheOperatorsArrangementOfTheRemainingSamplesIsKept(): void
    {
        // Saved 3, 1, 2; then 2 was taken out and 4 put in. The page's own order
        // would be 1, 3, 4.
        $saved = array_merge(array_keys(self::CONTROLS), ['s_3', 's_1', 's_2']);
        $expected = array_merge(array_keys(self::CONTROLS), ['s_3', 's_1', 's_4']);

        $this->assertSame($expected, $this->content(json_encode($saved), self::samples([1, 3, 4]))['displayOrder']);
        $this->assertSame($expected, BatchService::worksheetOrder($saved, [1, 3, 4], self::CONTROLS));
    }

    public function testAControlNameIsTextOnThePage(): void
    {
        $now = ['in_house_controls_1' => 'Low <b>QC</b>'];
        $result = $this->content(json_encode(['in_house_controls_1', 's_1']), self::samples([1]), $now);

        $this->assertStringNotContainsString('<b>', $result['content'] . $result['labelNewContent']);
        $this->assertStringContainsString('>Low &lt;b&gt;QC&lt;/b&gt;</li>', $result['content']);
    }

    public function testTheWorksheetLabelsAControlByItsName(): void
    {
        $names = ['in_house_controls_1' => 'Positive &lt;QC&gt;', 'calibrators_1' => ''];

        $this->assertSame('Positive &lt;QC&gt;', BatchService::controlLabel('in_house_controls_1', $names));
        // A label left empty is saved as one made from its entry: no name of the lab's.
        $saved = ['in_house_controls_1' => 'In House Controls 1', 'no_of_calibrators_1' => 'Calibrators 1'];
        $this->assertSame('In-House Control 1', BatchService::controlLabel('in_house_controls_1', $saved));
        $this->assertSame('Calibrator 1', BatchService::controlLabel('no_of_calibrators_1', $saved));
        // With no name, as a batch with no saved order prints it.
        $this->assertSame('Calibrator 1', BatchService::controlLabel('calibrators_1', $names));
        $this->assertSame('In-House Control 2', BatchService::controlLabel('in_house_controls_2', null));
        $label = static fn(string $entry): string => BatchService::controlLabel($entry, []);
        $this->assertSame('Manufacturer Control 12', $label('manufacturer_controls_12'));
        // Older orders name a control no_of_<kind>_<n>.
        $this->assertSame('In-House Control 1', $label('no_of_in_house_controls_1'));
    }

    public function testAControlWithNoNameIsLabelledInTheLabsLanguage(): void
    {
        $GLOBALS['testTranslations'] = [
            'In-House Control' => 'Contrôle interne',
            'Manufacturer Control' => 'Contrôle du fabricant',
            'Calibrator' => 'Calibrateur',
        ];
        try {
            $this->assertSame('Contrôle interne 1', BatchService::controlLabel('in_house_controls_1', null));
            $this->assertSame('Contrôle du fabricant 2', BatchService::controlLabel('manufacturer_controls_2', null));
            $this->assertSame('Calibrateur 1', BatchService::controlLabel('no_of_calibrators_1', null));
        } finally {
            unset($GLOBALS['testTranslations']);
        }
    }

    public function testControlsNamedInAnotherOrderAreNoChange(): void
    {
        $saved = ['s_1', 'calibrators_1', 'in_house_controls_1'];
        $now = ['in_house_controls_1' => 'IHC', 'calibrators_1' => 'Cal'];

        $this->assertSame($saved, BatchService::worksheetOrder($saved, [1], $now));
    }

    public function testPlatePositionsRunPastTheEndOfThePlate(): void
    {
        $positions = BatchService::platePositions(97);

        $this->assertSame(['A1', 'A2'], array_slice($positions, 0, 2));
        $this->assertSame('B1', $positions[12]);
        $this->assertSame('H12', $positions[95]);
        $this->assertSame(['97', '98'], array_slice($positions, 96));
    }

    /** @return list<string> the ids of the page's list items, top to bottom */
    private static function shownOrder(string $content): array
    {
        preg_match_all('~<li class="ui-state-default" id="([^"]+)">~', $content, $m);
        return $m[1];
    }

    /**
     * The page as it is built for a batch whose own control names are $controls.
     * $shownNames are the names the page has to label them by: the batch's own, or,
     * with none, another batch's on the same machine.
     *
     * @return array{content: string, labelNewContent: string, displayOrder: list<string>}
     */
    private function content(
        string $labelOrder,
        array $samples,
        array $controls = self::CONTROLS,
        ?array $shownNames = null
    ): array {
        return $this->service()->generateLabelOrderContent(
            ['label_order' => $labelOrder, 'control_names' => $controls === [] ? null : json_encode($controls)],
            $shownNames ?? $controls,
            $samples,
            count($samples),
            'vl_sample_id',
            'patient_art_no',
            'form_vl',
            'vl',
            array_column($samples, 'vl_sample_id')
        );
    }

    public function testAControlBetweenSamplesIsShownWhereItIsSaved(): void
    {
        $saved = json_encode(['s_1', 'calibrators_1', 's_2', 'in_house_controls_1', 'manufacturer_controls_1']);
        $result = $this->content($saved, self::samples([1, 2, 3]));

        $expected = ['s_1', 'calibrators_1', 's_2', 'in_house_controls_1', 'manufacturer_controls_1', 's_3'];
        $this->assertSame($expected, $result['displayOrder']);
        $this->assertSame($expected, self::shownOrder($result['content']));
    }

    public function testWhenTheControlsChangedTheListIsShownAsItIsSaved(): void
    {
        // Two controls saved, three now: the list is built again, controls first.
        $saved = json_encode(['s_2', 'in_house_controls_1', 's_1', 'calibrators_1']);
        $result = $this->content($saved, self::samples([1, 2]));

        $expected = ['in_house_controls_1', 'manufacturer_controls_1', 'calibrators_1', 's_1', 's_2'];
        $this->assertSame($expected, $result['displayOrder']);
        $this->assertSame($expected, self::shownOrder($result['content']));
    }

    public function testASampleLabelIsPrintedAsText(): void
    {
        $samples = [
            // Saved raw, before the input encoding or by an import.
            ['vl_sample_id' => 1, 'sample_code' => 'C1', 'patient_art_no' => 'P<b>1'],
            // Saved encoded by the input purifier: shown as typed, not as &amp;lt;.
            ['vl_sample_id' => 2, 'sample_code' => 'C2', 'patient_art_no' => 'P&lt;2 &amp; 3'],
        ];
        $content = $this->content(self::savedOrder([1]), $samples)['content'];

        $this->assertStringContainsString('>C1 - P&lt;b&gt;1</li>', $content);
        $this->assertStringNotContainsString('<b>', $content);
        $this->assertStringContainsString('>C2 - P&lt;2 &amp; 3</li>', $content);
    }

    public function testAnEmptySavedOrderStillListsTheBatch(): void
    {
        $order = $this->displayOrder('[]', self::samples([1, 2]));

        $this->assertSame(['s_1', 's_2'], self::sampleEntries($order));
    }
}
