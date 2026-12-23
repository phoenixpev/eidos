<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Closure;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Evaluates the global -> tenant -> form AI enablement hierarchy.
 * Defaults strictly to disabled (`false`).
 */
final class AiAccessGate
{
    /** @var (Closure(?string, AbstractForm): bool)|null */
    private ?Closure $tenantCallback = null;

    public function __construct(
        private readonly ?ConfigRepository $config = null,
    ) {}

    /**
     * @param  Closure(?string, AbstractForm): bool  $callback
     */
    public function enableAiUsing(Closure $callback): void
    {
        $this->tenantCallback = $callback;
    }

    public function isGloballyEnabled(): bool
    {
        return $this->config?->get('form-builder.ai.enabled', false) === true;
    }

    public function isAllowed(?string $tenantId, AbstractForm $form): bool
    {
        if (! $this->isGloballyEnabled()) {
            return false;
        }

        if ($this->tenantCallback !== null && ! ($this->tenantCallback)($tenantId, $form)) {
            return false;
        }

        $formConfig = $form->getConfig();
        if (method_exists($formConfig, 'isAiEnabled')) {
            $formFlag = $formConfig->isAiEnabled();
            if ($formFlag === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function allowedCategoriesForForm(AbstractForm $form): array
    {
        $formConfig = $form->getConfig();
        if (! method_exists($formConfig, 'getAiAllowCategories')) {
            return [];
        }

        $raw = $formConfig->getAiAllowCategories();
        if (! is_array($raw)) {
            return [];
        }

        $categories = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && $entry !== '') {
                $categories[] = $entry;
            } elseif (is_object($entry) && method_exists($entry, 'key')) {
                $key = $entry->key();
                if (is_string($key) && $key !== '') {
                    $categories[] = $key;
                }
            }
        }

        return $categories;
    }
}
