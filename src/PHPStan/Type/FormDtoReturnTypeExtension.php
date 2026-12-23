<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Type;

use Eidos\Forms\Forms\AbstractForm;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

final class FormDtoReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return AbstractForm::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'toDto';
    }

    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        $callerType = $scope->getType($methodCall->var);
        foreach ($callerType->getObjectClassReflections() as $classReflection) {
            $native = $classReflection->getNativeReflection();
            if (! $native->hasProperty('dto')) {
                continue;
            }

            $dtoClass = $native->getProperty('dto')->getDefaultValue();
            if (is_string($dtoClass) && $dtoClass !== '' && class_exists($dtoClass)) {
                return new ObjectType($dtoClass);
            }
        }

        return null;
    }
}
