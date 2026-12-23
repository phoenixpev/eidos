<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Rules;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\PHPStan\Manifest\ManifestRepository;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Validates field-path string literals against the generated PHPStan manifest.
 *
 * @implements Rule<MethodCall>
 */
final class FieldPathReferenceRule implements Rule
{
    /** @var array<string, int> Method name => argument position (or -1 for named mapsTo / array) */
    private const WATCHED_METHODS = [
        'visibleWhen' => 0,
        'hiddenWhen' => 0,
        'disabledWhen' => 0,
        'readonlyWhen' => 0,
        'requiredWhen' => 0,
        'fetchWhen' => 0,
        'overrideWhen' => 0,
        'dependsOn' => 0,
        'defaultFrom' => 0,
        'countFrom' => 0,
        'lookup' => -1,
    ];

    /** @var list<string> */
    private const RESERVED_PREFIXES = [
        '$context.',
        '$user.',
        '$submission.',
        '$quiz.',
        '$score',
    ];

    public function __construct(
        private readonly ManifestRepository $manifest,
        private readonly bool $reportDeprecatedReferences = true,
        private readonly bool $staticFallback = false,
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @param  MethodCall  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Identifier) {
            return [];
        }

        $methodName = $node->name->toString();
        if (! array_key_exists($methodName, self::WATCHED_METHODS)) {
            return [];
        }

        $callerType = $scope->getType($node->var);
        $isField = (new ObjectType(FieldContract::class))->isSuperTypeOf($callerType)->yes();
        $isContainer = (new ObjectType(ContainerContract::class))->isSuperTypeOf($callerType)->yes();
        if (! $isField && ! $isContainer) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return [];
        }

        $className = $classReflection->getName();
        $this->manifest->trackDependency($scope);

        $isForm = $classReflection->isSubclassOf(AbstractForm::class);
        $entry = $isForm
            ? $this->manifest->getForm($className)
            : $this->manifest->getSubSchema($className);

        if ($entry === null || $this->manifest->isStale($className)) {
            return [];
        }

        $literals = $this->extractPathLiterals($node, $methodName, $scope);
        if ($literals === []) {
            return [];
        }

        $knownPaths = $this->stringList($entry['paths'] ?? []);
        $computedVars = $this->stringList($entry['computedVariables'] ?? []);
        $dynamicContainers = $this->stringList($entry['dynamicContainers'] ?? []);
        $repeaterChildren = is_array($entry['repeaterChildren'] ?? null) ? $entry['repeaterChildren'] : [];
        $deprecated = is_array($entry['deprecated'] ?? null) ? $entry['deprecated'] : [];

        $tip = 'Regenerate the manifest: php artisan form-builder:snapshot --all --manifest='
            .($this->manifest->manifestPath() ?? 'build/form-builder/phpstan-manifest.json');

        $errors = [];
        foreach ($literals as $literal) {
            if ($literal === '$index') {
                continue;
            }

            if ($this->isReservedRuntimeNamespace($literal)) {
                continue;
            }

            if (str_starts_with($literal, '$') && ! str_starts_with($literal, '$.')) {
                $varName = substr($literal, 1);
                if (! in_array($varName, $computedVars, true)) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Computed variable "%s" referenced in %s() does not exist in %s.',
                        $literal,
                        $methodName,
                        $className,
                    ))
                        ->identifier('formBuilder.unknownFieldPath')
                        ->tip($tip)
                        ->build();
                }

                continue;
            }

            if ($this->matchesDynamicContainer($literal, $dynamicContainers)) {
                continue;
            }

            if ($this->isValidReference($literal, $knownPaths, $repeaterChildren)) {
                $normalized = $this->normalizeWildcard($literal);
                if (
                    $this->reportDeprecatedReferences
                    && isset($deprecated[$normalized])
                    && is_string($deprecated[$normalized])
                ) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Field path "%s" referenced in %s() is deprecated: %s',
                        $literal,
                        $methodName,
                        $deprecated[$normalized],
                    ))
                        ->identifier('formBuilder.deprecatedFieldReference')
                        ->build();
                }

                continue;
            }

            $suggestion = $this->closestMatch($literal, $knownPaths);
            $didYouMean = $suggestion !== null ? " Did you mean \"{$suggestion}\"?" : '';

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Field path "%s" referenced in %s() does not exist in %s.%s',
                $literal,
                $methodName,
                $className,
                $didYouMean,
            ))
                ->identifier('formBuilder.unknownFieldPath')
                ->tip($tip)
                ->build();
        }

        return $errors;
    }

    public function usesStaticFallback(): bool
    {
        return $this->staticFallback;
    }

    /**
     * @return list<string>
     */
    private function extractPathLiterals(MethodCall $node, string $methodName, Scope $scope): array
    {
        $args = $node->getArgs();
        $literals = [];

        if ($methodName === 'lookup') {
            foreach ($args as $arg) {
                if ($arg->name instanceof Identifier && $arg->name->toString() === 'mapsTo') {
                    foreach ($this->extractStringsFromExpr($arg->value, $scope) as $value) {
                        $literals[] = $value;
                    }
                }
            }

            return $literals;
        }

        $argIndex = self::WATCHED_METHODS[$methodName];
        if (! isset($args[$argIndex])) {
            return [];
        }

        return $this->extractStringsFromExpr($args[$argIndex]->value, $scope);
    }

    /**
     * @return list<string>
     */
    private function extractStringsFromExpr(Node\Expr $expr, Scope $scope): array
    {
        $type = $scope->getType($expr);
        $strings = [];

        foreach ($type->getConstantStrings() as $constantString) {
            $strings[] = $constantString->getValue();
        }

        foreach ($type->getConstantArrays() as $constantArray) {
            foreach ($constantArray->getValueTypes() as $valueType) {
                foreach ($valueType->getConstantStrings() as $constantString) {
                    $strings[] = $constantString->getValue();
                }
            }
        }

        return $strings;
    }

    private function isReservedRuntimeNamespace(string $path): bool
    {
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $dynamicContainers
     */
    private function matchesDynamicContainer(string $path, array $dynamicContainers): bool
    {
        foreach ($dynamicContainers as $container) {
            if ($path === $container || str_starts_with($path, $container.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $knownPaths
     * @param  array<mixed, mixed>  $repeaterChildren
     */
    private function isValidReference(string $path, array $knownPaths, array $repeaterChildren): bool
    {
        if (str_starts_with($path, '$.')) {
            $child = substr($path, 2);
            foreach ($repeaterChildren as $children) {
                if (is_array($children) && in_array($child, $children, true)) {
                    return true;
                }
            }

            return false;
        }

        if (str_starts_with($path, '../')) {
            $target = $path;
            while (str_starts_with($target, '../')) {
                $target = substr($target, 3);
            }
            foreach ($knownPaths as $known) {
                if ($known === $target || str_ends_with($known, '.'.$target)) {
                    return true;
                }
            }

            return false;
        }

        $normalized = $this->normalizeWildcard($path);

        return in_array($normalized, $knownPaths, true);
    }

    private function normalizeWildcard(string $path): string
    {
        return preg_replace('/(?<=\.)\d+(?=\.|\z)/', '*', $path) ?? $path;
    }

    /**
     * @param  list<string>  $candidates
     */
    private function closestMatch(string $needle, array $candidates): ?string
    {
        if (strlen($needle) > 255) {
            return null;
        }

        $best = null;
        $bestDistance = 3;

        foreach ($candidates as $candidate) {
            if (strlen($candidate) > 255) {
                continue;
            }

            $distance = levenshtein($needle, $candidate);
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return $list;
    }
}
