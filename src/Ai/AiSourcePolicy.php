<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Privacy\Sensitivity;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class AiSourcePolicy
{
    public const string ACTION_ALLOW = 'allow';

    public const string ACTION_REDACT = 'redact';

    public const string ACTION_BLOCK = 'block';

    /** @var list<string> */
    private const array ALWAYS_DEFAULT_BLOCK_CATEGORIES = [
        'credential',
        'financial',
        'government_id',
    ];

    public function __construct(
        private readonly ?ConfigRepository $config = null,
    ) {}

    /**
     * Decide whether a field's content may be sent to an AI provider.
     *
     * Hard invariants:
     * - encrypted(), sensitive(), and PasswordInput fields are ALWAYS unconditionally blocked.
     * - All Sensitivity::Special categories (built-in or custom) and Credential default to 'block',
     *   even when `ai.pii_policy.default` is relaxed.
     * - `ai.pii_policy.default` defaults to 'block'.
     *
     * @param  list<string>  $formAllowCategories
     * @return array{action: 'allow'|'redact'|'block', reason: string|null, categories: list<string>}
     */
    public function evaluate(FieldContract $field, array $formAllowCategories = []): array
    {
        if (
            $field->isEncrypted()
            || $field->isSensitive()
            || $field instanceof PasswordInput
            || $field->getComponent() === 'password'
        ) {
            return [
                'action' => self::ACTION_BLOCK,
                'reason' => 'encrypted_or_sensitive_field',
                'categories' => [],
            ];
        }

        if (! $field instanceof AbstractField) {
            return [
                'action' => self::ACTION_ALLOW,
                'reason' => null,
                'categories' => [],
            ];
        }

        $categories = $field->getPiiCategories();
        if ($categories === []) {
            return [
                'action' => self::ACTION_ALLOW,
                'reason' => null,
                'categories' => [],
            ];
        }

        $allowedOverride = array_fill_keys(array_map('strtolower', $formAllowCategories), true);
        $defaultPolicy = $this->readDefaultPolicy();
        $categoryPolicies = $this->readCategoryPolicies();

        $requiresRedact = false;
        $categoryKeys = [];

        foreach ($categories as $category) {
            $key = strtolower($category->key());
            $categoryKeys[] = $key;

            $isHardDefaultBlock = $this->isSpecialOrCredential($category);
            $effective = $this->resolveCategoryPolicy($key, $isHardDefaultBlock, $defaultPolicy, $categoryPolicies);

            if ($effective === self::ACTION_BLOCK && ! $isHardDefaultBlock && isset($allowedOverride[$key])) {
                $effective = self::ACTION_ALLOW;
            }

            if ($effective === self::ACTION_BLOCK) {
                return [
                    'action' => self::ACTION_BLOCK,
                    'reason' => "pii_category_blocked:{$key}",
                    'categories' => $categoryKeys,
                ];
            }

            if ($effective === self::ACTION_REDACT) {
                $requiresRedact = true;
            }
        }

        return [
            'action' => $requiresRedact ? self::ACTION_REDACT : self::ACTION_ALLOW,
            'reason' => null,
            'categories' => $categoryKeys,
        ];
    }

    /**
     * Decide whether an extraction target field may be populated via AI document autofill.
     *
     * @param  list<string>  $formAllowCategories
     */
    public function allowsExtractionTarget(FieldContract $field, array $formAllowCategories = []): bool
    {
        if (
            $field->isEncrypted()
            || $field->isSensitive()
            || $field instanceof PasswordInput
            || $field->getComponent() === 'password'
        ) {
            if (! $field instanceof AbstractField) {
                return false;
            }

            $categories = $field->getPiiCategories();
            if ($categories === []) {
                return false;
            }

            $allowedOverride = array_fill_keys(array_map('strtolower', $formAllowCategories), true);
            foreach ($categories as $category) {
                if ($this->isSpecialOrCredential($category) || ! isset($allowedOverride[strtolower($category->key())])) {
                    return false;
                }
            }

            return true;
        }

        return $this->evaluate($field, $formAllowCategories)['action'] !== self::ACTION_BLOCK;
    }

    private function isSpecialOrCredential(PiiCategoryContract $category): bool
    {
        if ($category->sensitivity() === Sensitivity::Special) {
            return true;
        }

        return strtolower($category->key()) === PiiCategory::Credential->value;
    }

    /**
     * @param  array<string, string>  $categoryPolicies
     */
    private function resolveCategoryPolicy(
        string $key,
        bool $isHardDefaultBlock,
        string $defaultPolicy,
        array $categoryPolicies,
    ): string {
        if (array_key_exists($key, $categoryPolicies)) {
            return $categoryPolicies[$key];
        }

        if ($isHardDefaultBlock || in_array($key, self::ALWAYS_DEFAULT_BLOCK_CATEGORIES, true)) {
            return self::ACTION_BLOCK;
        }

        return $defaultPolicy;
    }

    private function readDefaultPolicy(): string
    {
        $raw = $this->config?->get('form-builder.ai.pii_policy.default', self::ACTION_BLOCK);
        if (! is_string($raw)) {
            return self::ACTION_BLOCK;
        }

        $normalized = strtolower(trim($raw));

        return in_array($normalized, [self::ACTION_BLOCK, self::ACTION_REDACT, self::ACTION_ALLOW], true)
            ? $normalized
            : self::ACTION_BLOCK;
    }

    /**
     * @return array<string, string>
     */
    private function readCategoryPolicies(): array
    {
        $raw = $this->config?->get('form-builder.ai.pii_policy.categories', []);
        if (! is_array($raw)) {
            return [];
        }

        $policies = [];
        foreach ($raw as $key => $policy) {
            if (! is_string($key) || ! is_string($policy)) {
                continue;
            }
            $normalized = strtolower(trim($policy));
            if (in_array($normalized, [self::ACTION_BLOCK, self::ACTION_REDACT, self::ACTION_ALLOW], true)) {
                $policies[strtolower(trim($key))] = $normalized;
            }
        }

        return $policies;
    }
}
