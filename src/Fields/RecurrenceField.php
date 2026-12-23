<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Enums\RecurrenceFrequency;
use Eidos\Forms\Enums\RecurrenceStorage;
use Eidos\Forms\Recurrence\RecurrenceEngine;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Validation\Rules\ValidRecurrence;
use InvalidArgumentException;

class RecurrenceField extends AbstractField implements ContextualNormalizesWireValue
{
    /** @var list<RecurrenceFrequency> */
    protected array $frequencies = [
        RecurrenceFrequency::Daily,
        RecurrenceFrequency::Weekly,
        RecurrenceFrequency::Monthly,
        RecurrenceFrequency::Yearly,
    ];

    protected mixed $defaultStart = null;

    protected ?string $timezone = null;

    protected ?string $timezoneFrom = null;

    protected bool $allDay = false;

    protected bool $allowExceptions = false;

    protected bool $allowInfinite = false;

    protected int $maxOccurrences = 500;

    protected string $maxSpan = 'P5Y';

    protected int $previewCount = 5;

    protected bool $allowCustomRule = false;

    protected RecurrenceStorage $storeAs = RecurrenceStorage::Object;

    protected RecurrenceEngine $engine;

    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->engine = new RecurrenceEngine;
    }

    public function getComponent(): string
    {
        return 'recurrence';
    }

    /**
     * @param  list<RecurrenceFrequency|string>  $frequencies
     */
    public function frequencies(array $frequencies): static
    {
        $resolved = [];
        foreach ($frequencies as $freq) {
            $case = $freq instanceof RecurrenceFrequency ? $freq : RecurrenceFrequency::from(strtolower($freq));
            if (! in_array($case, $resolved, true)) {
                $resolved[] = $case;
            }
        }
        $this->frequencies = $resolved;

        return $this;
    }

    public function defaultStart(mixed $start): static
    {
        $this->defaultStart = $start;

        return $this;
    }

    public function timezone(?string $timezone): static
    {
        $this->timezone = $timezone !== null ? trim($timezone) : null;

        return $this;
    }

    public function timezoneFrom(string $fieldPath): static
    {
        $this->timezoneFrom = $this->validateSafeFieldPath($fieldPath, 'timezoneFrom');

        return $this;
    }

    public function allDay(bool $allDay = true): static
    {
        $this->allDay = $allDay;

        return $this;
    }

    public function allowExceptions(bool $allow = true): static
    {
        $this->allowExceptions = $allow;

        return $this;
    }

    public function allowInfinite(bool $allow = true): static
    {
        $this->allowInfinite = $allow;

        return $this;
    }

    public function maxOccurrences(int $max): static
    {
        $this->maxOccurrences = max(1, $max);

        return $this;
    }

    public function maxSpan(string $isoDuration): static
    {
        $this->maxSpan = $isoDuration;

        return $this;
    }

    public function previewCount(int $count): static
    {
        $this->previewCount = max(1, min(50, $count));

        return $this;
    }

    public function allowCustomRule(bool $allow = true): static
    {
        $this->allowCustomRule = $allow;

        return $this;
    }

    public function storeAs(RecurrenceStorage|string $storage): static
    {
        $this->storeAs = is_string($storage) ? RecurrenceStorage::from($storage) : $storage;

        return $this;
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        if ($wire === null || $wire === '') {
            return null;
        }

        if (! is_array($wire) && ! is_string($wire)) {
            return new WireNormalizationFailure('form-builder::validation.recurrence.invalid', original: $wire);
        }

        $parsedInput = $this->extractInput($wire, $context);
        if ($parsedInput === null) {
            return new WireNormalizationFailure('form-builder::validation.recurrence.invalid', original: $wire);
        }

        try {
            $canonicalRrule = $this->engine->canonicalize(
                $parsedInput['rrule'],
                $parsedInput['allDay'],
                $parsedInput['tzid'],
            );

            $exdates = array_slice($parsedInput['exdates'], 0, RecurrenceEngine::MAX_EXDATES);

            if ($this->storeAs === RecurrenceStorage::ICalendar) {
                return $this->engine->toICalendar(
                    $parsedInput['dtstart'],
                    $canonicalRrule,
                    $parsedInput['tzid'],
                    $parsedInput['allDay'],
                    $exdates,
                );
            }

            return [
                'dtstart' => $parsedInput['dtstart'],
                'tzid' => $parsedInput['allDay'] ? null : $parsedInput['tzid'],
                'allDay' => $parsedInput['allDay'],
                'rrule' => $canonicalRrule,
                'exdates' => $exdates,
            ];
        } catch (InvalidArgumentException $exception) {
            return new WireNormalizationFailure('form-builder::validation.recurrence.invalid', ['error' => $exception->getMessage()], original: $wire);
        }
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        if ($canonical === null || $canonical === '') {
            return null;
        }

        if (is_array($canonical)) {
            return $canonical;
        }

        if (is_string($canonical)) {
            return $this->extractInput($canonical, $context);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        $rules[] = new ValidRecurrence(
            allowedFrequencies: $this->frequencies,
            allowInfinite: $this->allowInfinite,
            maxOccurrences: $this->maxOccurrences,
            maxSpan: $this->maxSpan,
            allDay: $this->allDay,
            engine: $this->engine,
        );

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $startValue = $this->defaultStart instanceof Closure
            ? ($this->defaultStart)($context)
            : $this->defaultStart;
        if ($startValue instanceof \DateTimeInterface) {
            $startValue = $this->allDay
                ? $startValue->format('Y-m-d')
                : $startValue->format('Y-m-d\TH:i:s');
        }

        return [
            'recurrence' => [
                'frequencies' => array_map(static fn (RecurrenceFrequency $f): string => $f->value, $this->frequencies),
                'timezone' => $this->resolveTimezone(),
                'timezoneFrom' => $this->timezoneFrom,
                'defaultStart' => is_string($startValue) ? $startValue : null,
                'allDay' => $this->allDay,
                'allowExceptions' => $this->allowExceptions,
                'allowInfinite' => $this->allowInfinite,
                'maxOccurrences' => $this->maxOccurrences,
                'previewCount' => $this->previewCount,
                'allowCustomRule' => $this->allowCustomRule,
                'storeAs' => $this->storeAs->value,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function resolveTimezone(array $state = []): string
    {
        if ($this->timezoneFrom !== null) {
            $raw = PathResolver::get($state, $this->timezoneFrom);
            if (is_string($raw)) {
                $candidate = trim($raw);
                if (in_array($candidate, timezone_identifiers_list(), true)) {
                    return $candidate;
                }
            }
        }

        if ($this->timezone !== null && $this->timezone !== '') {
            return $this->timezone;
        }

        try {
            if (function_exists('config')) {
                $appTz = config('app.timezone', 'UTC');
                if (is_string($appTz) && $appTz !== '') {
                    return $appTz;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel container.
        }

        return 'UTC';
    }

    /**
     * @param  array<string, mixed>|string  $wire
     * @return array{dtstart: string, tzid: string|null, allDay: bool, rrule: string, exdates: list<string>}|null
     */
    private function extractInput(array|string $wire, NormalizationContext $context): ?array
    {
        if (is_string($wire)) {
            $dtstart = null;
            $rrule = null;
            $tzid = null;
            $allDay = $this->allDay;
            $exdates = [];
            foreach (preg_split('/\r\n|\r|\n/', $wire) ?: [] as $line) {
                $line = trim($line);
                if (str_starts_with(strtoupper($line), 'DTSTART')) {
                    if (str_contains(strtoupper($line), 'VALUE=DATE')) {
                        $allDay = true;
                    }
                    if (preg_match('/TZID=([^;:]+)/i', $line, $m) === 1) {
                        $tzid = $m[1];
                    }
                    $colon = strrpos($line, ':');
                    if ($colon !== false) {
                        $dtstart = substr($line, $colon + 1);
                    }
                } elseif (str_starts_with(strtoupper($line), 'RRULE:')) {
                    $rrule = substr($line, 6);
                } elseif (str_starts_with(strtoupper($line), 'EXDATE')) {
                    $colon = strrpos($line, ':');
                    if ($colon !== false) {
                        foreach (explode(',', substr($line, $colon + 1)) as $ex) {
                            if (trim($ex) !== '') {
                                $exdates[] = trim($ex);
                            }
                        }
                    }
                }
            }

            if ($dtstart === null || $rrule === null) {
                return null;
            }

            return [
                'dtstart' => $dtstart,
                'tzid' => $allDay ? null : ($tzid ?? $this->resolveTimezone($context->state)),
                'allDay' => $allDay,
                'rrule' => $rrule,
                'exdates' => $exdates,
            ];
        }

        $dtstart = isset($wire['dtstart']) && is_string($wire['dtstart']) ? trim($wire['dtstart']) : '';
        $rrule = isset($wire['rrule']) && is_string($wire['rrule']) ? trim($wire['rrule']) : '';
        if ($dtstart === '' || $rrule === '') {
            return null;
        }

        $allDay = isset($wire['allDay']) ? (bool) $wire['allDay'] : $this->allDay;
        $tzid = isset($wire['tzid']) && is_string($wire['tzid']) && trim($wire['tzid']) !== ''
            ? trim($wire['tzid'])
            : $this->resolveTimezone($context->state);

        $exdates = [];
        if (isset($wire['exdates']) && is_array($wire['exdates'])) {
            foreach ($wire['exdates'] as $ex) {
                if (is_string($ex) && trim($ex) !== '') {
                    $exdates[] = trim($ex);
                }
            }
        }

        return [
            'dtstart' => $dtstart,
            'tzid' => $allDay ? null : $tzid,
            'allDay' => $allDay,
            'rrule' => $rrule,
            'exdates' => $exdates,
        ];
    }
}
