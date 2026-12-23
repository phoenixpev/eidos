<?php

declare(strict_types=1);

use Eidos\Forms\Ai\AiAccessGate;
use Eidos\Forms\Exceptions\RegistryFrozenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Headless\HeadlessFormRegistry;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\OctaneSafety;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;

final class W4FOctaneDummyForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-octane-dummy';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-octane-dummy', 'POST');
    }

    public function schema(): array
    {
        return [TextInput::make('a')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('ensures every static property across src/ is explicitly allowlisted in OctaneSafety::ALLOWED_STATICS', function (): void {
    $srcDir = dirname(__DIR__, 3).'/src';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
    $violations = [];

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $tokens = token_get_all((string) file_get_contents($file->getPathname()));
        $count = count($tokens);
        $namespace = '';
        $currentClass = null;
        $braceDepth = 0;
        $classDepth = null;
        $pendingStatic = false;
        $inFunction = false;
        $functionDepth = null;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token)) {
                [$id, $text] = $token;

                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $braceDepth++;
                } elseif ($id === T_NAMESPACE) {
                    $ns = '';
                    for ($j = $i + 1; $j < $count; $j++) {
                        if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_STRING, T_NS_SEPARATOR], true)) {
                            $ns .= $tokens[$j][1];
                        } elseif ($tokens[$j] === ';' || $tokens[$j] === '{') {
                            break;
                        }
                    }
                    $namespace = $ns;
                } elseif (in_array($id, [T_CLASS, T_TRAIT, T_ENUM], true)) {
                    $prev = $i > 0 ? $tokens[$i - 1] : null;
                    if (! (is_array($prev) && $prev[0] === T_DOUBLE_COLON)) {
                        for ($j = $i + 1; $j < $count; $j++) {
                            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                                $currentClass = $namespace !== '' ? $namespace.'\\'.$tokens[$j][1] : $tokens[$j][1];
                                $classDepth = $braceDepth + 1;
                                break;
                            }
                            if ($tokens[$j] === '(' || $tokens[$j] === '{') {
                                break;
                            }
                        }
                    }
                } elseif (($id === T_FUNCTION || $id === T_FN) && $classDepth !== null && $braceDepth === $classDepth) {
                    $inFunction = true;
                    $functionDepth = $braceDepth;
                    $pendingStatic = false;
                } elseif ($id === T_STATIC && ! $inFunction && $classDepth !== null && $braceDepth === $classDepth) {
                    $pendingStatic = true;
                } elseif ($id === T_VARIABLE && $pendingStatic && ! $inFunction && $currentClass !== null) {
                    $prop = ltrim($text, '$');
                    if (! OctaneSafety::isAllowed($currentClass, $prop)) {
                        $violations[] = "{$currentClass}::\${$prop}";
                    }
                    $pendingStatic = false;
                }
            } else {
                if ($token === '{') {
                    $braceDepth++;
                } elseif ($token === '}') {
                    if ($inFunction && $braceDepth === $functionDepth + 1) {
                        $inFunction = false;
                        $functionDepth = null;
                    }
                    if ($classDepth !== null && $braceDepth === $classDepth) {
                        $currentClass = null;
                        $classDepth = null;
                    }
                    $braceDepth = max(0, $braceDepth - 1);
                } elseif ($token === ';') {
                    $pendingStatic = false;
                    if ($inFunction && $braceDepth === $classDepth) {
                        $inFunction = false;
                        $functionDepth = null;
                    }
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('freezes FormBuilderRegistry and HeadlessFormRegistry against post-boot mutation', function (): void {
    config()->set('form-builder.octane.freeze_registries', true);

    $registry = new FormBuilderRegistry(app());
    $registry->freeze();
    expect($registry->isFrozen())->toBeTrue();
    expect(static fn () => $registry->register(W4FOctaneDummyForm::class))
        ->toThrow(RegistryFrozenException::class);

    $headless = new HeadlessFormRegistry(app());
    $headless->freeze();
    expect($headless->isFrozen())->toBeTrue();
    expect(static fn () => $headless->register('w4f-octane-dummy', W4FOctaneDummyForm::class))
        ->toThrow(RegistryFrozenException::class);
});

it('resets FormBuilderContext cleanly across same-worker requests and flush()', function (): void {
    $userA = TestUser::query()->create(['name' => 'Tenant A User', 'email' => 'oct-a@test.local']);

    $ctxA = app(FormBuilderContext::class);
    $ctxA->setForm(new W4FOctaneDummyForm);
    $ctxA->setUser($userA);
    $ctxA->setTenantId('tenant-a');
    $ctxA->setLocale('fr');
    $ctxA->setTimezone('Europe/Paris');
    $ctxA->setTransport(FormBuilderContext::TRANSPORT_HEADLESS);
    $ctxA->set('request_secret', 'leak-me');

    // Simulating Octane worker request boundary.
    $this->app->forgetScopedInstances();
    $ctxB = app(FormBuilderContext::class);
    expect($ctxB)->not->toBe($ctxA);
    expect($ctxB->form())->toBeNull();
    expect($ctxB->user())->toBeNull();
    expect($ctxB->tenantId())->toBeNull();
    expect($ctxB->locale())->toBe('en');
    expect($ctxB->timezone())->toBe('UTC');
    expect($ctxB->transport())->toBe(FormBuilderContext::TRANSPORT_INERTIA);
    expect($ctxB->has('request_secret'))->toBeFalse();

    $ctxB->setTenantId('tenant-b');
    $ctxB->set('tmp', true);
    $ctxB->flush();
    expect($ctxB->tenantId())->toBeNull();
    expect($ctxB->has('tmp'))->toBeFalse();
});

it('retains FormBuilder::enableAiUsing callback across freeze and forgetScopedInstances (ARCH-1/PERF-1/BE-2)', function (): void {
    config()->set('form-builder.ai.enabled', true);

    $form = new W4FOctaneDummyForm;
    FormBuilder::enableAiUsing(
        static fn (?string $tenantId, AbstractForm $candidate): bool => $tenantId === 'tenant-opted-in',
    );
    FormBuilder::freeze();

    expect(app(AiAccessGate::class)->isAllowed('tenant-opted-in', $form))->toBeTrue()
        ->and(app(AiAccessGate::class)->isAllowed('tenant-denied', $form))->toBeFalse()
        ->and(app(AiAccessGate::class)->isAllowed(null, $form))->toBeFalse();

    // Simulate Octane request boundary clearing scoped instances.
    $this->app->forgetScopedInstances();

    expect(app(AiAccessGate::class)->isAllowed('tenant-opted-in', $form))->toBeTrue()
        ->and(app(AiAccessGate::class)->isAllowed('tenant-denied', $form))->toBeFalse()
        ->and(app(AiAccessGate::class)->isAllowed(null, $form))->toBeFalse()
        ->and(static fn () => FormBuilder::enableAiUsing(static fn (): bool => true))
        ->toThrow(RegistryFrozenException::class);
});
