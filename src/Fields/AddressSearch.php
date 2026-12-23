<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Enums\AddressPart;
use Eidos\Forms\Enums\PiiCategory;

class AddressSearch extends AbstractField
{
    protected ?string $provider = null;

    /** @var list<string> */
    protected array $countries = [];

    protected ?string $biasCountryPath = null;

    /** @var list<string> */
    protected array $types = ['address'];

    /** @var array<string, AddressPart> */
    protected array $partMap = [];

    /** @var array<string, string> */
    protected array $targets = [];

    protected bool $overwriteDirty = false;

    protected int $minChars = 3;

    protected int $debounceMs = 250;

    protected string $manualEntryLabel = 'Enter address manually';

    protected bool $collapseUntilSelected = false;

    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->pii(PiiCategory::PostalAddress);
        $this->dehydrated(false);
        $this->excludeFromDrafts(true);
        $this->excludeFromAutosave(true);
        $this->excludeFromSubmissionStore(true);
    }

    public function getComponent(): string
    {
        return 'address-search';
    }

    public function provider(?string $provider): static
    {
        $this->provider = $provider !== null && trim($provider) !== '' ? trim($provider) : null;

        return $this;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    /**
     * @param  list<string>  $countries
     */
    public function countries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $country) {
            if (preg_match('/\A[A-Za-z]{2}\z/', $country) === 1) {
                $upper = strtoupper($country);
                if (! in_array($upper, $normalized, true)) {
                    $normalized[] = $upper;
                }
            }
        }
        $this->countries = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getCountries(): array
    {
        return $this->countries;
    }

    public function countryFrom(?string $path): static
    {
        $this->biasCountryPath = $path !== null && trim($path) !== ''
            ? $this->validateSafeFieldPath($path, 'countryFrom')
            : null;

        return $this;
    }

    public function getBiasCountryPath(): ?string
    {
        return $this->biasCountryPath;
    }

    /**
     * @param  list<string>  $types
     */
    public function types(array $types): static
    {
        $this->types = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => strtolower(trim($t)), $types),
            static fn (string $t): bool => $t !== '',
        )));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * @param  array<string, AddressPart>  $map
     */
    public function partMap(array $map): static
    {
        $this->partMap = $map;

        return $this;
    }

    /**
     * @return array<string, AddressPart>
     */
    public function getPartMap(): array
    {
        return $this->partMap;
    }

    /**
     * Map target field paths to AddressPart names for client lookup application.
     *
     * @param  array<string, string>  $targets
     */
    public function targets(array $targets): static
    {
        $this->targets = $targets;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getTargets(): array
    {
        return $this->targets;
    }

    public function overwriteDirty(bool $overwrite = true): static
    {
        $this->overwriteDirty = $overwrite;

        return $this;
    }

    public function shouldOverwriteDirty(): bool
    {
        return $this->overwriteDirty;
    }

    public function minChars(int $minChars): static
    {
        $this->minChars = max(1, $minChars);

        return $this;
    }

    public function debounceMs(int $ms): static
    {
        $this->debounceMs = max(0, $ms);

        return $this;
    }

    public function manualEntryLabel(string $label): static
    {
        $this->manualEntryLabel = $label;

        return $this;
    }

    public function collapseUntilSelected(bool $collapse = true): static
    {
        $this->collapseUntilSelected = $collapse;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $formKey = isset($context['formId']) && is_string($context['formId']) ? $context['formId'] : '';
        $fieldPath = isset($context['path']) && is_string($context['path']) ? $context['path'] : $this->getPath();
        $prefix = '_form-builder';
        if (isset($context['routePrefix']) && is_string($context['routePrefix']) && trim($context['routePrefix'], '/') !== '') {
            $prefix = trim($context['routePrefix'], '/');
        } else {
            try {
                if (function_exists('config')) {
                    $configured = config('form-builder.route_prefix', '_form-builder');
                    if (is_string($configured) && trim($configured, '/') !== '') {
                        $prefix = trim($configured, '/');
                    }
                }
            } catch (\Throwable) {
                // Ignore outside Laravel container.
            }
        }

        $baseUrl = $formKey !== '' && $fieldPath !== ''
            ? "/{$prefix}/".rawurlencode($formKey).'/fields/'.rawurlencode($fieldPath).'/address'
            : '';

        return [
            'address' => [
                'suggestEndpoint' => $baseUrl !== '' ? "{$baseUrl}/suggest" : '',
                'retrieveEndpoint' => $baseUrl !== '' ? "{$baseUrl}/retrieve" : '',
                'minChars' => $this->minChars,
                'debounceMs' => $this->debounceMs,
                'countries' => $this->countries,
                'biasCountryPath' => $this->biasCountryPath,
                'targets' => $this->targets,
                'overwriteDirty' => $this->overwriteDirty,
                'manualEntryLabel' => $this->manualEntryLabel,
                'collapseUntilSelected' => $this->collapseUntilSelected,
            ],
        ];
    }
}
