<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Rules;

use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\PHPStan\Manifest\ManifestRepository;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports when a form's source hash no longer matches the generated PHPStan manifest.
 *
 * @implements Rule<InClassNode>
 */
final class ManifestStaleRule implements Rule
{
    public function __construct(
        private readonly ManifestRepository $manifest,
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @param  InClassNode  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->manifest->isConfigured()) {
            return [];
        }

        $classReflection = $node->getClassReflection();
        if (! $classReflection->isSubclassOf(AbstractForm::class) || $classReflection->isAbstract()) {
            return [];
        }

        $this->manifest->trackDependency($scope);
        $className = $classReflection->getName();
        $tip = 'Regenerate the manifest: php artisan form-builder:snapshot --all --manifest='
            .($this->manifest->manifestPath() ?? 'build/form-builder/phpstan-manifest.json');

        if (! $this->manifest->exists()) {
            return [
                RuleErrorBuilder::message(sprintf(
                    'PHPStan form manifest [%s] is missing.',
                    $this->manifest->manifestPath() ?? '',
                ))
                    ->identifier('formBuilder.manifestStale')
                    ->tip($tip)
                    ->build(),
            ];
        }

        if ($this->manifest->isStale($className)) {
            return [
                RuleErrorBuilder::message(sprintf(
                    'PHPStan manifest entry for %s is stale; regenerate before relying on field-path checks.',
                    $className,
                ))
                    ->identifier('formBuilder.manifestStale')
                    ->tip($tip)
                    ->build(),
            ];
        }

        return [];
    }
}
