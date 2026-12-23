<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Rules;

use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\PHPStan\Manifest\ManifestRepository;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * Validates that a form's declared `$dto` class exists, matches `handle()`'s first parameter,
 * and has required constructor parameters backed by `savedPaths` in the manifest.
 *
 * @implements Rule<InClassNode>
 */
final class DtoHandleSignatureRule implements Rule
{
    public function __construct(
        private readonly ManifestRepository $manifest,
        private readonly ReflectionProvider $reflectionProvider,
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
        $classReflection = $node->getClassReflection();
        if (! $classReflection->isSubclassOf(AbstractForm::class) || $classReflection->isAbstract()) {
            return [];
        }

        $native = $classReflection->getNativeReflection();
        if (! $native->hasProperty('dto')) {
            return [];
        }

        $dtoClass = $native->getProperty('dto')->getDefaultValue();
        if (! is_string($dtoClass) || $dtoClass === '') {
            return [];
        }

        if (! $this->reflectionProvider->hasClass($dtoClass)) {
            return [
                RuleErrorBuilder::message(sprintf(
                    'DTO class "%s" declared on %s does not exist.',
                    $dtoClass,
                    $classReflection->getName(),
                ))
                    ->identifier('formBuilder.dtoClassNotFound')
                    ->build(),
            ];
        }

        $errors = [];

        if ($classReflection->hasNativeMethod('handle')) {
            $handleMethod = $classReflection->getNativeMethod('handle');
            $variants = $handleMethod->getVariants();
            $firstParam = $variants[0]->getParameters()[0] ?? null;

            if ($firstParam !== null) {
                $dtoType = new ObjectType($dtoClass);
                if (! $firstParam->getType()->isSuperTypeOf($dtoType)->yes()) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Method %s::handle() first parameter must accept DTO class "%s".',
                        $classReflection->getName(),
                        $dtoClass,
                    ))
                        ->identifier('formBuilder.handleDtoMismatch')
                        ->build();
                }
            }
        }

        $this->manifest->trackDependency($scope);
        $entry = $this->manifest->getForm($classReflection->getName());
        if ($entry !== null && ! $this->manifest->isStale($classReflection->getName())) {
            $savedPaths = is_array($entry['savedPaths'] ?? null)
                ? array_values(array_filter($entry['savedPaths'], 'is_string'))
                : [];
            $savedLeaves = array_map(
                static fn (string $path): string => str_contains($path, '.') ? substr($path, (int) strrpos($path, '.') + 1) : $path,
                $savedPaths,
            );

            $dtoClassReflection = $this->reflectionProvider->getClass($dtoClass);
            if ($dtoClassReflection->hasConstructor()) {
                $constructor = $dtoClassReflection->getConstructor();
                foreach ($constructor->getVariants()[0]->getParameters() as $param) {
                    if ($param->isOptional() || TypeCombinator::containsNull($param->getType())) {
                        continue;
                    }

                    $name = $param->getName();
                    if (! in_array($name, $savedPaths, true) && ! in_array($name, $savedLeaves, true)) {
                        $errors[] = RuleErrorBuilder::message(sprintf(
                            'Required DTO parameter "$%s" on %s is not mapped to any saved field path in %s.',
                            $name,
                            $dtoClass,
                            $classReflection->getName(),
                        ))
                            ->identifier('formBuilder.dtoParameterUnmapped')
                            ->build();
                    }
                }
            }
        }

        return $errors;
    }
}
