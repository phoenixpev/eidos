<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Closure;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final readonly class HeadlessConfig
{
    /**
     * @param  list<string>  $abilities
     */
    public function __construct(
        public bool $enabled = false,
        public string $guard = 'sanctum',
        public array $abilities = [],
        public bool $guest = false,
        public ?Closure $subjectResolver = null,
    ) {}

    public static function fromForm(AbstractForm $form, ?ConfigRepository $config = null): self
    {
        $formConfig = $form->getConfig();
        $defaultGuard = self::resolveDefaultGuard($config);

        if (method_exists($formConfig, 'getHeadlessConfig')) {
            $raw = $formConfig->getHeadlessConfig();
            if ($raw instanceof self) {
                return $raw;
            }

            if (is_array($raw)) {
                /** @var list<string> $abilities */
                $abilities = [];
                if (isset($raw['abilities']) && is_array($raw['abilities'])) {
                    foreach ($raw['abilities'] as $ability) {
                        if (is_string($ability) && trim($ability) !== '') {
                            $abilities[] = trim($ability);
                        }
                    }
                }

                $rawGuard = $raw['guard'] ?? null;
                $guard = is_string($rawGuard) && trim($rawGuard) !== '' ? trim($rawGuard) : $defaultGuard;
                $subjectResolver = ($raw['subjectResolver'] ?? null) instanceof Closure ? $raw['subjectResolver'] : null;

                return new self(
                    enabled: ($raw['enabled'] ?? false) === true,
                    guard: $guard,
                    abilities: $abilities,
                    guest: ($raw['guest'] ?? false) === true,
                    subjectResolver: $subjectResolver,
                );
            }
        }

        if (method_exists($formConfig, 'isHeadlessEnabled')) {
            $enabled = $formConfig->isHeadlessEnabled() === true;

            return new self(enabled: $enabled, guard: $defaultGuard);
        }

        return new self(enabled: false, guard: $defaultGuard);
    }

    /**
     * Enforce E12 §2 invariant: guest headless forms require bot detection unless explicitly disabled via ->botDetection('null').
     */
    public function assertGuestBotDetection(AbstractForm $form): void
    {
        if (! $this->enabled || ! $this->guest) {
            return;
        }

        $formConfig = $form->getConfig();
        if ($formConfig->isBotDetectionDisabled()) {
            return;
        }

        if ($formConfig->getBotDetectionStack() !== null) {
            return;
        }

        throw HeadlessGuestRequiresBotDetectionException::forForm($form->id(), $form::class);
    }

    public static function hasExplicitFormOptIn(FormConfig $formConfig): bool
    {
        if (method_exists($formConfig, 'isHeadlessEnabled')) {
            return $formConfig->isHeadlessEnabled() === true;
        }

        if (method_exists($formConfig, 'getHeadlessConfig')) {
            $raw = $formConfig->getHeadlessConfig();
            if ($raw instanceof self) {
                return $raw->enabled;
            }

            if (is_array($raw)) {
                return ($raw['enabled'] ?? false) === true;
            }
        }

        return false;
    }

    private static function resolveDefaultGuard(?ConfigRepository $config): string
    {
        $raw = $config?->get('form-builder.headless.guard', 'sanctum');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'sanctum';
    }
}
