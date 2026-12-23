<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use DateInterval;
use Eidos\Forms\Enums\RecurrenceFrequency;
use Eidos\Forms\Recurrence\RecurrenceEngine;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final readonly class ValidRecurrence implements ValidationRule
{
    /**
     * @param  list<RecurrenceFrequency>  $allowedFrequencies
     */
    public function __construct(
        public array $allowedFrequencies = [
            RecurrenceFrequency::Daily,
            RecurrenceFrequency::Weekly,
            RecurrenceFrequency::Monthly,
            RecurrenceFrequency::Yearly,
        ],
        public bool $allowInfinite = false,
        public int $maxOccurrences = 500,
        public ?string $maxSpan = 'P5Y',
        public bool $allDay = false,
        private RecurrenceEngine $engine = new RecurrenceEngine,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $dtstart = null;
        $rrule = null;
        $tzid = null;
        $allDay = $this->allDay;
        /** @var list<string> $exdates */
        $exdates = [];

        if (is_string($value)) {
            if (strlen($value) > RecurrenceEngine::MAX_RULE_LENGTH * 2) {
                $fail($this->message('form-builder::validation.recurrence.invalid', 'The recurrence rule is invalid.'));

                return;
            }
            foreach (preg_split('/\r\n|\r|\n/', $value) ?: [] as $line) {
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
        } elseif (is_array($value)) {
            $dtstart = isset($value['dtstart']) && is_string($value['dtstart']) ? $value['dtstart'] : null;
            $rrule = isset($value['rrule']) && is_string($value['rrule']) ? $value['rrule'] : null;
            $tzid = isset($value['tzid']) && is_string($value['tzid']) ? $value['tzid'] : null;
            $allDay = isset($value['allDay']) ? (bool) $value['allDay'] : $this->allDay;
            if (isset($value['exdates']) && is_array($value['exdates'])) {
                foreach ($value['exdates'] as $ex) {
                    if (is_string($ex) && trim($ex) !== '') {
                        $exdates[] = trim($ex);
                    }
                }
            }
        } else {
            $fail($this->message('form-builder::validation.recurrence.invalid', 'The recurrence rule is invalid.'));

            return;
        }

        if ($dtstart === null || $rrule === null || $dtstart === '' || $rrule === '') {
            $fail($this->message('form-builder::validation.recurrence.invalid', 'The recurrence rule is invalid.'));

            return;
        }

        if (strlen($rrule) > RecurrenceEngine::MAX_RULE_LENGTH) {
            $fail($this->message('form-builder::validation.recurrence.invalid', 'The recurrence rule is too long.'));

            return;
        }

        try {
            $parsed = $this->engine->parse($rrule);
            $zone = $this->engine->resolveTimezone($tzid, $allDay);
            $start = $this->engine->parseDateTime($dtstart, $zone, $allDay);
        } catch (InvalidArgumentException $exception) {
            $fail($this->message('form-builder::validation.recurrence.invalid', $exception->getMessage()));

            return;
        }

        $allowedNames = array_map(
            static fn (RecurrenceFrequency $f): string => $f->toRfc5545(),
            $this->allowedFrequencies,
        );
        if (! in_array($parsed['freq'], $allowedNames, true)) {
            $fail($this->message('form-builder::validation.recurrence.frequency_not_allowed', 'This recurrence frequency is not allowed.'));

            return;
        }

        if (! $this->allowInfinite && $parsed['count'] === null && $parsed['until'] === null) {
            $fail($this->message('form-builder::validation.recurrence.end_required', 'Specify an end count or end date for the recurrence.'));

            return;
        }

        if ($parsed['until'] !== null) {
            try {
                $untilDt = $this->engine->parseUntil($parsed['until'], $zone, $allDay);
            } catch (InvalidArgumentException) {
                $fail($this->message('form-builder::validation.recurrence.invalid', 'The recurrence end date is invalid.'));

                return;
            }

            if ($untilDt < $start) {
                $fail($this->message('form-builder::validation.recurrence.until_before_start', 'The recurrence end date cannot be before the start date.'));

                return;
            }
        }

        if ($parsed['count'] !== null && $parsed['count'] > $this->maxOccurrences) {
            $fail($this->message(
                'form-builder::validation.recurrence.max_occurrences',
                'The recurrence cannot exceed :max occurrences.',
                ['max' => $this->maxOccurrences],
            ));

            return;
        }

        if (count($exdates) > RecurrenceEngine::MAX_EXDATES) {
            $fail($this->message('form-builder::validation.recurrence.max_exdates', 'Too many exception dates specified.'));

            return;
        }

        $maxEnd = null;
        if ($this->maxSpan !== null && $this->maxSpan !== '') {
            try {
                $maxEnd = $start->add(new DateInterval($this->maxSpan));
            } catch (\Exception) {
                $maxEnd = null;
            }
        }

        $expanded = $this->engine->expand(
            dtstart: $dtstart,
            rrule: $rrule,
            tzid: $tzid,
            allDay: $allDay,
            maxCount: $this->maxOccurrences + 1,
            maxEnd: $maxEnd,
            exdates: $exdates,
        );

        if ($expanded['timedOut']) {
            $fail($this->message('form-builder::validation.recurrence.too_complex', 'The recurrence rule is too complex to evaluate safely.'));

            return;
        }

        if (! $this->allowInfinite && $expanded['truncated'] && count($expanded['occurrences']) > $this->maxOccurrences) {
            $fail($this->message(
                'form-builder::validation.recurrence.max_occurrences',
                'The recurrence cannot exceed :max occurrences.',
                ['max' => $this->maxOccurrences],
            ));
        }
    }

    /**
     * @param  array<string, int|float|string>  $replace
     */
    private function message(string $key, string $fallback, array $replace = []): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key, $replace);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        $message = $fallback;
        foreach ($replace as $name => $val) {
            $message = str_replace(':'.$name, (string) $val, $message);
        }

        return $message;
    }
}
