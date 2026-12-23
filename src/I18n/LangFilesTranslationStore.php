<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use Eidos\Forms\Contracts\TranslationStoreContract;
use Eidos\Forms\Support\PhpLiteral;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class LangFilesTranslationStore implements TranslationStoreContract
{
    public function __construct(
        private readonly ?Container $container = null,
        private readonly ?string $basePath = null,
    ) {}

    /**
     * @return array<string, string>
     */
    public function load(string $formKey, string $locale, int|string|null $tenantId): array
    {
        unset($tenantId);

        $safeLocale = self::assertValidLocale($locale);
        $path = $this->filePath($safeLocale);
        if (! is_file($path)) {
            return [];
        }

        /** @var mixed $loaded */
        $loaded = require $path;
        if (! is_array($loaded)) {
            return [];
        }

        $prefix = "forms.{$formKey}.";
        $result = [];

        foreach ($this->flatten($loaded) as $key => $value) {
            if (str_starts_with($key, $formKey.'.')) {
                $result[$prefix.substr($key, strlen($formKey) + 1)] = $value;
            } elseif (str_starts_with($key, $prefix)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $entries
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     warnings: list<string>,
     *     errors: list<string>,
     * }
     */
    public function put(string $formKey, string $locale, array $entries, int|string|null $tenantId): array
    {
        unset($tenantId);

        $safeLocale = self::assertValidLocale($locale);
        $path = $this->filePath($safeLocale);
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return [
                'imported' => 0,
                'skipped' => count($entries),
                'warnings' => [],
                'errors' => ["Failed to create language directory for locale [{$safeLocale}]."],
            ];
        }

        /** @var array<string, mixed> $existing */
        $existing = [];
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                /** @var array<string, mixed> $loaded */
                $existing = $loaded;
            }
        }

        $formBucket = isset($existing[$formKey]) && is_array($existing[$formKey]) ? $existing[$formKey] : [];
        $imported = 0;
        $skipped = 0;

        foreach ($entries as $key => $value) {
            $relative = TranslationExtractor::relativeKey($key, $formKey);
            if ($relative === '' || str_contains($relative, '..')) {
                $skipped++;

                continue;
            }

            $formBucket[$relative] = $value;
            $imported++;
        }

        ksort($formBucket, SORT_STRING);
        $existing[$formKey] = $formBucket;
        ksort($existing, SORT_STRING);

        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".PhpLiteral::value($existing).";\n";
        $tmpPath = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        if (file_put_contents($tmpPath, $contents, LOCK_EX) === false || ! rename($tmpPath, $path)) {
            @unlink($tmpPath);

            return [
                'imported' => 0,
                'skipped' => count($entries),
                'warnings' => [],
                'errors' => ["Failed to write language file for locale [{$safeLocale}]."],
            ];
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'warnings' => [],
            'errors' => [],
        ];
    }

    public static function assertValidLocale(string $locale): string
    {
        $trimmed = trim($locale);
        if (
            $trimmed === ''
            || strlen($trimmed) > 32
            || str_contains($trimmed, '..')
            || preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,4}\z/', $trimmed) !== 1
        ) {
            throw new InvalidArgumentException("Invalid BCP-47 locale identifier [{$locale}].");
        }

        return $trimmed;
    }

    private function filePath(string $locale): string
    {
        if ($this->basePath !== null && $this->basePath !== '') {
            return rtrim($this->basePath, '/\\').DIRECTORY_SEPARATOR.$locale.DIRECTORY_SEPARATOR.'forms.php';
        }

        $container = $this->container ?? IlluminateContainer::getInstance();
        $langPath = method_exists($container, 'langPath')
            ? $container->langPath()
            : 'lang';

        return rtrim((string) $langPath, '/\\').DIRECTORY_SEPARATOR.$locale.DIRECTORY_SEPARATOR.'forms.php';
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    private function flatten(array $data, string $prefix = ''): array
    {
        $flat = [];
        foreach ($data as $key => $value) {
            $fullKey = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if (is_array($value)) {
                $flat += $this->flatten($value, $fullKey);
            } elseif (is_string($value)) {
                $flat[$fullKey] = $value;
            }
        }

        return $flat;
    }
}
