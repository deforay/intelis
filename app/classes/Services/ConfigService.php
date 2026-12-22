<?php

namespace App\Services;

use App\Utilities\MiscUtility;
use App\Utilities\FileCacheUtility;

final class ConfigService
{
    public function __construct(protected FileCacheUtility $fileCache)
    {
    }

    public function getConfigFile(): string
    {
        // CONFIG_PATH is ROOT_PATH/configs, except where a test hands a script its own.
        $folder = defined('CONFIG_PATH') ? CONFIG_PATH : ROOT_PATH . '/configs';
        $configFile = $folder . "/config." . APPLICATION_ENV . ".php";
        if (!file_exists($configFile)) {
            $configFile = $folder . "/config.production.php";
        }
        return $configFile;
    }

    public function getConfig(): array
    {
        return include $this->getConfigFile();
    }

    public function updateConfig(array $keyValuePairs): void
    {
        $filePath = $this->getConfigFile();
        // The web server's PHP keeps the compiled file and looks for a change
        // only once a minute. Two saves within that minute: the second would
        // start from the file as it was before the first, and undo it.
        $this->forgetCompiledConfig($filePath);
        $config = $this->getConfig();

        // Update nested values
        foreach ($keyValuePairs as $fullKey => $value) {
            $keys = preg_split('/[.:]/', $fullKey);
            $lastKey = array_pop($keys);
            $temp = &$config;

            foreach ($keys as $key) {
                if (!isset($temp[$key]) || !is_array($temp[$key])) {
                    $temp[$key] = [];
                }
                $temp = &$temp[$key];
            }

            $temp[$lastKey] = $value;
            unset($temp);
        }

        $this->writeFormattedConfig($filePath, $config);
        $this->forgetCompiledConfig($filePath);
        $this->fileCache->clear();
    }

    private function forgetCompiledConfig(string $filePath): void
    {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($filePath, true);
        }
    }

    private function writeFormattedConfig(string $filePath, array $config): void
    {
        $formattedConfigArrayDefinition = $this->formatArrayAsPhpCode($config);
        file_put_contents($filePath, "<?php\n\n\$systemConfig = [];\n\n" . $formattedConfigArrayDefinition . "\n\nreturn \$systemConfig;\n");
    }

    private function formatArrayAsPhpCode(array $array, string $parentKey = '$systemConfig'): string
    {
        $sections = [];
        $currentSection = '';
        $lines = [];

        $this->buildArrayLines($array, $parentKey, $lines, $currentSection, $sections);

        // Combine all sections with proper spacing
        $result = '';
        foreach ($sections as $sectionLines) {
            $result .= implode("\n", $sectionLines) . "\n\n";
        }

        return rtrim($result);
    }

    private function buildArrayLines(array $array, string $currentKey, array &$lines, string &$currentSection, array &$sections): void
    {
        foreach ($array as $key => $value) {
            $formattedKey = var_export($key, true);
            $newKey = "{$currentKey}[{$formattedKey}]";

            // Determine section from the top-level key
            $topLevelSection = $this->getTopLevelSection($newKey);

            // If section changed, start a new section
            if ($topLevelSection !== $currentSection) {
                if (!empty($lines) && !empty($currentSection)) {
                    $sections[$currentSection] = $lines;
                }
                $currentSection = $topLevelSection;
                $lines = [];
            }

            if (is_array($value)) {
                $this->buildArrayLines($value, $newKey, $lines, $currentSection, $sections);
            } else {
                $formattedValue = var_export($value, true);
                $lines[] = "{$newKey} = {$formattedValue};";
            }
        }

        // Add the last section
        if (!empty($lines) && !empty($currentSection)) {
            $sections[$currentSection] = $lines;
        }
    }

    private function getTopLevelSection(string $key): string
    {
        // Extract the top-level key from the full key path
        if (preg_match('/\$systemConfig\[([\'"])([^\'"]*)/', $key, $matches)) {
            return $matches[2];
        }
        return '';
    }

    public static function generateAPIKeyForSTS($domain = null): string
    {
        if (empty($domain)) {
            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
            $domain = $protocol . $_SERVER['HTTP_HOST'];
        }

        // Remove any trailing slashes
        $domain = rtrim((string) $domain, '/');
        return MiscUtility::generateUUIDv5($domain);
    }
}
