<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\ActivityLogFeedService;
use App\Services\FacilitiesService;
use App\Services\GenericTestsService;
use App\Services\UsersService;
use App\Utilities\TurnaroundTimeUtility;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Every text the code translates through a variable is named in a literal
 * _translate() call, so that Poedit puts it in the catalog.
 *
 * Poedit builds the catalog only from literal calls. A text that reaches
 * _translate() only through a variable is marked obsolete at the next refresh,
 * and French users then see it in English. app/system/translation-keys.php
 * names the texts these maps hold. A new entry in one of the maps must be named
 * there too.
 */
final class TranslationKeysTest extends TestCase
{
    public function testEveryTextTranslatedThroughAVariableIsNamedLiterally(): void
    {
        $root = dirname(__DIR__, 3);
        $keys = self::translationKeys("$root/app");

        $missing = [];
        foreach (self::textsTranslatedThroughVariables($root) as $source => $texts) {
            foreach ($texts as $text) {
                if (!isset($keys[$text])) {
                    $missing[] = "$source: $text";
                }
            }
        }

        self::assertSame(
            [],
            $missing,
            'Name each text in app/system/translation-keys.php, so that Poedit finds it.'
        );
    }

    /** @return array<string, list<string>> source => texts */
    private static function textsTranslatedThroughVariables(string $root): array
    {
        $constant = static fn (string $class, string $name): array
            => array_values((array) (new ReflectionClass($class))->getConstant($name));

        $turnaround = (string) file_get_contents("$root/app/classes/Utilities/TurnaroundTimeUtility.php");
        $descriptions = substr($turnaround, (int) strpos($turnaround, '$descriptions = ['));
        $descriptions = substr($descriptions, 0, (int) strpos($descriptions, '];'));
        preg_match_all("/=> '((?:[^'\\\\]|\\\\.)*)'/", $descriptions, $d);

        $logger = (string) file_get_contents("$root/app/classes/Utilities/LoggerUtility.php");
        preg_match_all('/\$t\("((?:[^"\\\\]|\\\\.)*)"\)/', $logger, $t);

        return [
            'ActivityLogFeedService::ENTITY_LABELS' => $constant(ActivityLogFeedService::class, 'ENTITY_LABELS'),
            'ActivityLogFeedService::TEST_TYPE_PREFIXES'
                => $constant(ActivityLogFeedService::class, 'TEST_TYPE_PREFIXES'),
            'FacilitiesService::ACTIVITY_LABELS' => $constant(FacilitiesService::class, 'ACTIVITY_LABELS'),
            'UsersService::ACTIVITY_LABELS' => $constant(UsersService::class, 'ACTIVITY_LABELS'),
            'GenericTestsService::ACTIVITY_LABELS' => $constant(GenericTestsService::class, 'ACTIVITY_LABELS'),
            'TurnaroundTimeUtility::STAGES' => array_map(
                static fn (array $stage): string => $stage[2],
                array_values(TurnaroundTimeUtility::STAGES)
            ),
            'TurnaroundTimeUtility descriptions' => array_map('stripcslashes', $d[1]),
            'LoggerUtility $t()' => array_map('stripcslashes', $t[1]),
            'EID export choices' => self::eidExportChoices($root),
        ];
    }

    /**
     * Values the EID export translates as stored: the labels written in
     * EidExportService and the option values of the matching form fields.
     *
     * @return list<string>
     */
    private static function eidExportChoices(string $root): array
    {
        $export = (string) file_get_contents("$root/app/classes/Services/EidExportService.php");
        $helper = (string) file_get_contents("$root/app/eid/requests/eid-edit-request-helper.php");

        preg_match_all("/X::(?:choice|withOther)\(\s*_translate\('[^']*'\),\s*'(\w+)'/", $export, $fields);
        preg_match_all('/\'(\w+)\' => [^\n]*?\$_POST\[\'(\w+)\'\]/', $helper, $posted);
        $formNames = array_intersect_key(array_combine($posted[1], $posted[2]), array_flip($fields[1]));

        preg_match_all("/X::choice\((?:[^\[]|\n)*?\[([^\]]*)\]\s*\)/", $export, $lists);
        preg_match_all("/=> '([^']+)'/", implode("\n", $lists[1]), $labels);
        $values = $labels[1];

        foreach (glob("$root/app/eid/requests/forms/*.php") as $form) {
            $source = (string) file_get_contents($form);
            foreach ($formNames as $name) {
                $select = '/<select\b[^>]*\bname="' . $name . '(?:\[\])?"(.*?)<\/select>/s';
                preg_match_all($select, $source, $selects);
                foreach ($selects[1] as $options) {
                    preg_match_all('/<option\b[^>]*\bvalue="([^"]*)"/', $options, $o);
                    array_push($values, ...$o[1]);
                }
                preg_match_all('/<input\b[^>]*\bname="' . $name . '(?:\[\])?"[^>]*>/', $source, $inputs);
                foreach ($inputs[0] as $input) {
                    $isChoice = preg_match('/\btype="(?:radio|checkbox)"/', $input) === 1;
                    if ($isChoice && preg_match('/\bvalue="([^"]*)"/', $input, $v)) {
                        $values[] = $v[1];
                    }
                }
            }
        }

        return array_values(array_unique(array_filter(
            $values,
            static fn (string $v): bool => preg_match('/\p{L}/u', $v) === 1 && !str_contains($v, '<?')
        )));
    }

    /** @return array<string, true> */
    private static function translationKeys(string $dir): array
    {
        $keys = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/_(?:translate|jsTranslate|htmlTranslate)\(\s*"((?:[^"\\\\]|\\\\.)*)"/', $source, $m);
            foreach ($m[1] as $key) {
                $keys[stripcslashes($key)] = true;
            }
            preg_match_all("/_(?:translate|jsTranslate|htmlTranslate)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $m);
            foreach ($m[1] as $key) {
                $keys[str_replace("\\'", "'", $key)] = true;
            }
        }
        return $keys;
    }
}
