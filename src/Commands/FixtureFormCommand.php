<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\DevTools\Discovery\FormDiscoverer;
use Eidos\Forms\DevTools\Snapshot\SnapshotRepository;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\SchemaSerializer;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use JsonException;
use Throwable;

final class FixtureFormCommand extends Command
{
    protected $signature = 'form-builder:fixture
        {form : Form class name or registered form key}
        {--variant= : Optional snapshot variant name}
        {--values= : Optional path to JSON file with initial values}
        {--output= : Output path (default: resources/js/tests/fixtures/<formKey>.json)}';

    protected $description = 'Export a guest-evaluated Vitest fixture JSON for an Eidos form (non-production only)';

    public function handle(
        FormDiscoverer $discoverer,
        SchemaSerializer $serializer,
    ): int {
        if ($this->laravel->isProduction()) {
            $this->error('Refusing to run form-builder:fixture in production environment.');

            return 3;
        }

        $target = $this->argument('form');
        if (! is_string($target) || trim($target) === '') {
            $this->error('A form class or form key is required.');

            return 3;
        }

        $discovery = $discoverer->discover([trim($target)]);
        if ($discovery['errors'] !== [] || $discovery['forms'] === []) {
            foreach ($discovery['errors'] as $error) {
                $this->error("[{$error['code']}] {$error['message']}");
            }

            return 3;
        }

        $formClass = reset($discovery['forms']);
        if (! is_string($formClass)) {
            return 3;
        }

        try {
            $form = $this->laravel->make($formClass);
            if (! $form instanceof AbstractForm) {
                $this->error("Class [{$formClass}] did not resolve to an AbstractForm.");

                return 3;
            }

            $variant = $this->option('variant');
            if (is_string($variant) && trim($variant) !== '' && method_exists($formClass, 'snapshotVariants')) {
                $variants = $formClass::snapshotVariants();
                if (is_array($variants) && isset($variants[$variant]) && $variants[$variant] instanceof \Closure) {
                    $configured = ($variants[$variant])($form);
                    if ($configured instanceof AbstractForm) {
                        $form = $configured;
                    }
                }
            }
        } catch (Throwable $exception) {
            $this->error("Unable to resolve form [{$formClass}]: {$exception->getMessage()}");

            return 3;
        }

        // Evaluate strictly as guest (null user) so only guest-visible nodes are serialized.
        $guestRequest = Request::create('/_fake/fixture', 'GET');
        $guestRequest->setUserResolver(static fn (): null => null);

        $props = $serializer->serialize($form, $guestRequest);
        $props['contextToken'] = 'testing';
        $props = $this->rewriteEndpoints($props);

        $valuesFile = $this->option('values');
        if (is_string($valuesFile) && trim($valuesFile) !== '') {
            if (! is_file($valuesFile)) {
                $this->error("Values JSON file [{$valuesFile}] does not exist.");

                return 3;
            }

            $rawValues = file_get_contents($valuesFile);
            if ($rawValues === false) {
                $this->error("Unable to read values JSON file [{$valuesFile}].");

                return 3;
            }

            try {
                $decoded = json_decode($rawValues, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $props['initialValues'] = $decoded;
                }
            } catch (JsonException $exception) {
                $this->error("Invalid values JSON file: {$exception->getMessage()}");

                return 3;
            }
        }

        $formKey = $form->id();
        $outputOpt = $this->option('output');
        $outputPath = is_string($outputOpt) && trim($outputOpt) !== ''
            ? trim($outputOpt)
            : $this->laravel->basePath("resources/js/tests/fixtures/{$formKey}.json");

        $json = json_encode(
            $props,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        $repository = new SnapshotRepository(dirname($outputPath));
        $repository->writeRaw($outputPath, $json);

        $this->info("WROTE fixture {$outputPath}");

        return self::SUCCESS;
    }

    /**
     * Rewrite endpoint URLs to deterministic `/_fake/*` paths for isolated Vitest runs.
     *
     * @param  array<mixed, mixed>  $data
     * @return array<mixed, mixed>
     */
    private function rewriteEndpoints(array $data): array
    {
        $rewritten = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $rewritten[$key] = $this->rewriteEndpoints($value);

                continue;
            }

            if (is_string($key) && is_string($value) && ($key === 'endpoint' || $key === 'url' || str_ends_with($key, 'Endpoint') || str_ends_with($key, 'Url'))) {
                $slug = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', preg_replace('/(Endpoint|Url)$/', '', $key) ?? $key) ?? $key);
                $rewritten[$key] = '/_fake/'.($slug !== '' ? $slug : 'submit');

                continue;
            }

            $rewritten[$key] = $value;
        }

        return $rewritten;
    }
}
