<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use BackedEnum;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Events\ModerationProviderFailed;
use Eidos\Forms\Moderation\FieldModerationConfig;
use Eidos\Forms\Moderation\ModerationAction;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationContext;
use Eidos\Forms\Moderation\ModerationFlag;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationOutcome;
use Eidos\Forms\Moderation\ModerationResult;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Manager;

final class ModerationManager extends Manager
{
    /** @var list<string> */
    private const DEFAULT_REMOTE_EXCLUDES = [
        'encrypted',
        'sensitive',
        'redacted',
        'sensitivity:special',
        'pii:credential',
        'pii:credentials',
        'pii:financial',
        'pii:government_id',
    ];

    /**
     * GDPR special-category PII values (matched by string so zero compile coupling to E06 enum additions).
     *
     * @var list<string>
     */
    private const SPECIAL_PII_VALUES = [
        'health',
        'biometric',
        'genetic',
        'racial_ethnic_origin',
        'political_opinion',
        'religious_belief',
        'trade_union',
        'sex_life_orientation',
        'criminal_record',
    ];

    private ?FakeModerator $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $configured = $this->config->get('form-builder.moderation.default_using', ['wordlist']);
        if (is_array($configured) && isset($configured[0]) && is_string($configured[0]) && trim($configured[0]) !== '') {
            return trim($configured[0]);
        }

        return 'wordlist';
    }

    public function moderator(string $name): ModeratorContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var ModeratorContract $resolved */
        $resolved = parent::driver($name);

        return $resolved;
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): ModeratorContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var ModeratorContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function fake(?FakeModerator $moderator = null): FakeModerator
    {
        $fake = $moderator ?? new FakeModerator;
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance?->reset();
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function createNullDriver(): ModeratorContract
    {
        return new NullModerator;
    }

    public function createWordlistDriver(): ModeratorContract
    {
        $raw = $this->driverConfig('wordlist');
        $path = isset($raw['path']) && is_string($raw['path']) ? $raw['path'] : null;
        $fallbackLocale = isset($raw['fallback_locale']) && is_string($raw['fallback_locale'])
            ? $raw['fallback_locale']
            : 'en';

        $allow = [];
        $rawAllow = isset($raw['allowlist']) && is_array($raw['allowlist']) && $raw['allowlist'] !== []
            ? $raw['allowlist']
            : (is_array($raw['allow'] ?? null) ? $raw['allow'] : []);
        foreach ($rawAllow as $entry) {
            if (is_string($entry)) {
                $allow[] = $entry;
            }
        }

        $maxChars = $this->config->get('form-builder.moderation.max_chars', WordlistModerator::DEFAULT_MAX_CHARS);

        return new WordlistModerator(
            path: $path,
            allow: $allow,
            fallbackLocale: $fallbackLocale,
            maxChars: is_numeric($maxChars) && (int) $maxChars > 0 ? (int) $maxChars : WordlistModerator::DEFAULT_MAX_CHARS,
        );
    }

    public function createPiiDriver(): ModeratorContract
    {
        $raw = $this->driverConfig('pii');
        $detectors = null;

        if (isset($raw['detectors']) && is_array($raw['detectors'])) {
            $detectors = [];
            foreach ($raw['detectors'] as $detector) {
                if (is_string($detector)) {
                    $detectors[] = $detector;
                }
            }
        }

        return new PiiModerator(detectors: $detectors);
    }

    public function createOpenaiDriver(): ModeratorContract
    {
        $raw = $this->driverConfig('openai');
        $apiKey = isset($raw['api_key']) && is_string($raw['api_key']) ? $raw['api_key'] : null;
        $model = isset($raw['model']) && is_string($raw['model']) ? $raw['model'] : OpenAiModerator::DEFAULT_MODEL;
        $url = isset($raw['url']) && is_string($raw['url']) ? $raw['url'] : OpenAiModerator::DEFAULT_URL;
        $timeoutMs = isset($raw['timeout_ms']) && is_numeric($raw['timeout_ms'])
            ? (int) $raw['timeout_ms']
            : OpenAiModerator::DEFAULT_TIMEOUT_MS;
        $maxChars = $this->config->get('form-builder.moderation.max_chars', OpenAiModerator::DEFAULT_MAX_CHARS);

        return new OpenAiModerator(
            apiKey: $apiKey,
            model: $model,
            url: $url,
            timeoutMs: $timeoutMs,
            maxChars: is_numeric($maxChars) ? (int) $maxChars : OpenAiModerator::DEFAULT_MAX_CHARS,
        );
    }

    public function createFakeDriver(): ModeratorContract
    {
        return $this->fakeInstance ?? new FakeModerator;
    }

    /**
     * Determine whether a field must be excluded from remote moderation providers.
     *
     * Relies on FieldContract security accessors, all categories from getPiiCategories()
     * (plus container-inherited categories when provided), and Sensitivity::Special
     * so sensitive/encrypted/redacted/special-category values never leave the server.
     *
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    public function isExcludedFromRemote(FieldContract $field, array $inheritedCategories = []): bool
    {
        if (method_exists($field, 'allowsRemoteModeration') && $field->allowsRemoteModeration() === true) {
            return false;
        }

        $excludes = $this->remoteExcludes();

        if ($field->isEncrypted() && in_array('encrypted', $excludes, true)) {
            return true;
        }

        if ($field->isSensitive() && in_array('sensitive', $excludes, true)) {
            return true;
        }

        if ($field->isRedacted() && (in_array('redacted', $excludes, true) || in_array('sensitive', $excludes, true))) {
            return true;
        }

        if (
            $field->getComponent() === 'password'
            && (in_array('sensitive', $excludes, true) || in_array('encrypted', $excludes, true) || in_array('redacted', $excludes, true))
        ) {
            return true;
        }

        $notPii = method_exists($field, 'isNotPii') && $field->isNotPii() === true;
        /** @var list<mixed> $categories */
        $categories = [];

        if (method_exists($field, 'getPiiCategories')) {
            $rawCategories = $field->getPiiCategories();
            if (is_array($rawCategories)) {
                $categories = array_values($rawCategories);
            }
        }

        if ($categories === [] && method_exists($field, 'getPiiCategory')) {
            $single = $field->getPiiCategory();
            if ($single !== null) {
                $categories[] = $single;
            }
        }

        if (! $notPii && $inheritedCategories !== []) {
            foreach ($inheritedCategories as $inherited) {
                $categories[] = $inherited;
            }
        }

        foreach ($categories as $category) {
            if ($category === null) {
                continue;
            }

            $rawKey = match (true) {
                $category instanceof PiiCategoryContract => $category->key(),
                $category instanceof BackedEnum => (string) $category->value,
                is_string($category) => $category,
                default => '',
            };

            $categoryValue = strtolower(trim($rawKey));
            if ($categoryValue === '') {
                continue;
            }

            if (in_array('pii:'.$categoryValue, $excludes, true)) {
                return true;
            }

            // Handle singular/plural alias between existing PiiCategory::Credential ('credential') and spec ('pii:credentials').
            if ($categoryValue === 'credential' && in_array('pii:credentials', $excludes, true)) {
                return true;
            }

            if ($categoryValue === 'credentials' && in_array('pii:credential', $excludes, true)) {
                return true;
            }

            if (in_array('sensitivity:special', $excludes, true)) {
                if (in_array($categoryValue, self::SPECIAL_PII_VALUES, true)) {
                    return true;
                }

                if ($category instanceof PiiCategoryContract) {
                    if ($category->sensitivity() === Sensitivity::Special) {
                        return true;
                    }

                    continue;
                }

                if (is_object($category) && method_exists($category, 'sensitivity')) {
                    $sensitivity = $category->sensitivity();
                    if ($sensitivity === Sensitivity::Special) {
                        return true;
                    }

                    if ($sensitivity instanceof BackedEnum && strtolower((string) $sensitivity->value) === 'special') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Evaluate all configured moderators for a field and merge flags into a resolved ModerationOutcome.
     */
    public function evaluate(
        FieldContract $field,
        string $text,
        ModerationContext $context,
        ?FieldModerationConfig $config = null,
    ): ModerationOutcome {
        $effectiveConfig = $config;
        if ($effectiveConfig === null && method_exists($field, 'getModerationConfig')) {
            $candidate = $field->getModerationConfig();
            if ($candidate instanceof FieldModerationConfig) {
                $effectiveConfig = $candidate;
            }
        }

        $effectiveConfig = FieldModerationConfig::fromDefaults($context->defaults, $effectiveConfig);
        if ($effectiveConfig === null || $effectiveConfig->disabled) {
            return ModerationOutcome::clean();
        }

        $fieldPath = $context->fieldPath ?? $field->getPath();
        $driverNames = $this->faking ? ['fake'] : $effectiveConfig->using;
        if ($driverNames === []) {
            return ModerationOutcome::clean();
        }

        $remoteAllowed = $context->allowRemote
            && (! $context->isPrecognition || $effectiveConfig->liveRemote)
            && ! $this->isExcludedFromRemote($field, $context->inheritedPiiCategories);

        $input = new ModerationInput(
            text: $text,
            fieldPath: $fieldPath,
            categories: $effectiveConfig->categories,
            locale: $context->locale,
            formKey: $context->formKey,
            tenantId: $context->tenantId,
        );

        $onError = $this->onErrorPolicy();
        $mergedFlags = [];
        $resolvedActions = [];
        $strongest = null;
        $hasErrors = false;
        $errorModerators = [];

        foreach ($driverNames as $driverName) {
            $moderator = $this->moderator($driverName);

            if ($moderator->isRemote() && ! $remoteAllowed) {
                continue;
            }

            $result = $this->runWithCache($moderator, $input);

            if ($result->error) {
                $hasErrors = true;
                $reason = $result->errorReason ?? 'provider_error';
                $errorModerators[] = [
                    'moderator' => $moderator->name(),
                    'reason' => $reason,
                ];

                $this->dispatchEvent(new ModerationProviderFailed(
                    formKey: $context->formKey,
                    moderator: $moderator->name(),
                    reason: $reason,
                    tenantId: $context->tenantId,
                ));

                if ($onError === 'flag' || $onError === 'block') {
                    $errorAction = $onError === 'block' ? ModerationAction::Block : ModerationAction::Flag;
                    $mergedFlags[] = new ModerationFlag(
                        category: ModerationCategory::Custom,
                        score: 1.0,
                        moderator: $moderator->name(),
                        label: 'moderation_error',
                    );
                    $existing = $resolvedActions[ModerationCategory::Custom->value] ?? null;
                    $resolvedActions[ModerationCategory::Custom->value] = $existing !== null
                        ? ModerationAction::strongest($existing, $errorAction)
                        : $errorAction;
                    $strongest = $strongest !== null
                        ? ModerationAction::strongest($strongest, $errorAction)
                        : $errorAction;
                }

                continue;
            }

            foreach ($result->flags as $flag) {
                if ($flag->score < $effectiveConfig->threshold) {
                    continue;
                }

                $mergedFlags[] = $flag;
                $action = $effectiveConfig->actionFor($flag->category);
                $catKey = $flag->category->value;
                $existing = $resolvedActions[$catKey] ?? null;
                $resolvedActions[$catKey] = $existing !== null
                    ? ModerationAction::strongest($existing, $action)
                    : $action;
                $strongest = $strongest !== null
                    ? ModerationAction::strongest($strongest, $action)
                    : $action;
            }
        }

        return new ModerationOutcome(
            flags: $mergedFlags,
            actions: $resolvedActions,
            strongestAction: $strongest,
            hasErrors: $hasErrors,
            errorModerators: $errorModerators,
        );
    }

    private function runWithCache(ModeratorContract $moderator, ModerationInput $input): ModerationResult
    {
        $ttl = $this->cacheTtlSeconds();
        if ($this->faking || ! $moderator->isRemote() || $ttl <= 0 || ! $this->container->bound(CacheRepository::class)) {
            return $moderator->moderate($input);
        }

        $cache = $this->container->make(CacheRepository::class);
        $cacheKey = $this->buildCacheKey($moderator->name(), $input);
        $cached = $cache->get($cacheKey);

        if ($cached instanceof ModerationResult && ! $cached->error) {
            return $cached;
        }

        $result = $moderator->moderate($input);
        if (! $result->error) {
            $cache->put($cacheKey, $result, $ttl);
        }

        return $result;
    }

    private function buildCacheKey(string $moderatorName, ModerationInput $input): string
    {
        $tenantScope = TenantContext::normalize($input->tenantId) ?? '_global';
        $categories = array_map(static fn (ModerationCategory $c): string => $c->value, $input->categories);
        sort($categories);
        $fingerprint = hash('sha256', implode(',', $categories).'|'.($input->locale ?? '').'|'.$input->text);

        return "fb:mod:{$tenantScope}:{$moderatorName}:{$fingerprint}";
    }

    private function cacheTtlSeconds(): int
    {
        $value = $this->config->get('form-builder.moderation.cache_ttl', 300);

        return is_numeric($value) ? max(0, (int) $value) : 300;
    }

    private function onErrorPolicy(): string
    {
        $policy = $this->config->get('form-builder.moderation.on_error', 'allow');
        if (! is_string($policy)) {
            return 'allow';
        }

        $normalized = strtolower(trim($policy));

        return in_array($normalized, ['allow', 'flag', 'block'], true) ? $normalized : 'allow';
    }

    /**
     * @return list<string>
     */
    private function remoteExcludes(): array
    {
        $configured = $this->config->get('form-builder.moderation.remote_excludes');
        if (! is_array($configured)) {
            return self::DEFAULT_REMOTE_EXCLUDES;
        }

        $excludes = [];
        foreach ($configured as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $excludes[] = strtolower(trim($entry));
            }
        }

        return $excludes;
    }

    /**
     * @return array<string, mixed>
     */
    private function driverConfig(string $name): array
    {
        $raw = $this->config->get("form-builder.moderation.drivers.{$name}", []);

        /** @var array<string, mixed> $normalized */
        $normalized = is_array($raw) ? $raw : [];

        return $normalized;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound(EventDispatcher::class)) {
            return;
        }

        $this->container->make(EventDispatcher::class)->dispatch($event);
    }
}
