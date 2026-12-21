<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormChain;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;

final class ChainAccountForm extends AbstractForm
{
    public function id(): string
    {
        return 'chain-account';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/chain/account', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->required(),
            TextInput::make('ssn')->required()->encrypted(),
            PasswordInput::make('password')->required()->excludeFromDrafts(),
            Toggle::make('needs_company')->default(false),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['account_ok' => true];
    }
}

final class ChainCompanyForm extends AbstractForm
{
    public function id(): string
    {
        return 'chain-company';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/chain/company', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('company_name')->required(),
            TextInput::make('tax_id')->nullable()->redacted(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['company_ok' => true];
    }
}

final class ChainConfirmForm extends AbstractForm
{
    public ?string $seenEmail = null;

    public function id(): string
    {
        return 'chain-confirm';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/chain/confirm', 'POST');
    }

    public function schema(): array
    {
        return [
            Toggle::make('confirmed')->default(true),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['confirmed_ok' => true];
    }
}

function chainRequestFor(TestUser $user, string $path = '/chain', string $method = 'GET', array $data = [], array $headers = []): Request
{
    $request = Request::create($path, $method, $data);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_chain_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    foreach ($headers as $key => $value) {
        $request->headers->set($key, $value);
    }

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
});

it('runs sequential FormChain submission with encrypted cache storage, draft exclusion, redaction, and completion purge', function (): void {
    $user = TestUser::query()->create(['name' => 'Chain User', 'email' => 'chain@test.local']);
    $completedContext = null;
    $completedResults = null;

    $chain = FormChain::make('onboarding')
        ->forSubject('sub-42')
        ->step('account', ChainAccountForm::class, 'Account')
        ->step(
            'company',
            ChainCompanyForm::class,
            'Company',
            when: static fn (array $ctx): bool => (bool) ($ctx['account']['needs_company'] ?? false),
        )
        ->step(
            'confirm',
            ChainConfirmForm::class,
            'Confirm',
            configure: static function (AbstractForm $form, array $ctx): void {
                if ($form instanceof ChainConfirmForm) {
                    $form->seenEmail = is_string($ctx['account']['email'] ?? null) ? $ctx['account']['email'] : null;
                }
            },
        )
        ->onComplete(static function (array $ctx, array $results) use (&$completedContext, &$completedResults): string {
            $completedContext = $ctx;
            $completedResults = $results;

            return 'done';
        });

    // Out-of-order submit/navigation rejected with 403 forbidden_chain_step before completing step 1.
    $outOfOrderReq = chainRequestFor($user, '/chain/confirm', 'POST', ['confirmed' => true]);
    try {
        $chain->submitCurrent($outOfOrderReq, 'confirm');
        $this->fail('Expected FormBuilderException for out-of-order FormChain submit.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('forbidden_chain_step');
        expect($exception->statusCode)->toBe(403);
    }

    try {
        $chain->toInertiaProps(chainRequestFor($user), 'confirm');
        $this->fail('Expected FormBuilderException for out-of-order FormChain toInertiaProps.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('forbidden_chain_step');
        expect($exception->statusCode)->toBe(403);
    }

    // Step 1 props & submit.
    $step1Props = $chain->toInertiaProps(chainRequestFor($user));
    expect($step1Props['chain']['currentStep'])->toBe('account');

    $step1Submit = chainRequestFor($user, '/chain/account', 'POST', [
        'email' => 'alice@example.com',
        'ssn' => '123-45-6789',
        'password' => 'super-secret-password',
        'needs_company' => true,
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $step1Props['form']['contextToken'],
    ]);

    $result1 = $chain->submitCurrent($step1Submit);
    expect($result1['status'])->toBe('next_step');
    expect($result1['nextStep'])->toBe('company');
    expect($result1['context']['account']['ssn'])->toBe(Redactor::MASK);

    // state() redacts by default; raw decrypted context is returned only with redact: false.
    expect($chain->state(chainRequestFor($user))['context']['account']['ssn'])->toBe(Redactor::MASK);
    expect($chain->state(chainRequestFor($user), redact: false)['context']['account']['ssn'])->toBe('123-45-6789');

    // Verify cache payload encrypts ssn and strips password.
    $scopeHash = ScopeHash::make(null, 'chain:onboarding', 'user:'.$user->id, 'sub-42');
    $cacheKey = 'fb:chain:'.$scopeHash;
    $rawCached = Cache::get($cacheKey);
    expect($rawCached)->toBeArray();
    expect($rawCached['context']['account'])->not->toHaveKey('password');
    expect(FieldEncryption::isEncrypted($rawCached['context']['account']['ssn']))->toBeTrue();

    // Verify toInertiaProps redacts sensitive/encrypted values.
    $step2Props = $chain->toInertiaProps(chainRequestFor($user));
    expect($step2Props['chain']['currentStep'])->toBe('company');
    expect($step2Props['context']['account']['email'])->toBe('alice@example.com');
    expect($step2Props['context']['account']['ssn'])->toBe(Redactor::MASK);

    // Complete step 2, then back-edit step 1 to flip needs_company=false (pruning step 2).
    $step2Submit = chainRequestFor($user, '/chain/company', 'POST', [
        'company_name' => 'Acme LLC',
        'tax_id' => '99-9999999',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $step2Props['form']['contextToken'],
    ]);
    $result2 = $chain->submitCurrent($step2Submit);
    expect($result2['nextStep'])->toBe('confirm');

    $backProps = $chain->toInertiaProps(chainRequestFor($user), 'account');
    $backSubmit = chainRequestFor($user, '/chain/account', 'POST', [
        'email' => 'alice@example.com',
        'ssn' => '123-45-6789',
        'password' => 'updated-secret',
        'needs_company' => false,
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $backProps['form']['contextToken'],
    ]);
    $backResult = $chain->submitCurrent($backSubmit, 'account');
    expect($backResult['nextStep'])->toBe('confirm');
    expect($backResult['context'])->not->toHaveKey('company');
    expect($chain->state(chainRequestFor($user))['completedSteps'])->toBe(['account']);

    // Verify confirm step configure() receives decrypted account context and completion purges cache.
    $confirmForm = $chain->currentForm(chainRequestFor($user));
    expect($confirmForm)->toBeInstanceOf(ChainConfirmForm::class);
    expect($confirmForm->seenEmail)->toBe('alice@example.com');

    $confirmProps = $chain->toInertiaProps(chainRequestFor($user));
    $confirmSubmit = chainRequestFor($user, '/chain/confirm', 'POST', [
        'confirmed' => true,
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $confirmProps['form']['contextToken'],
    ]);
    $finalResult = $chain->submitCurrent($confirmSubmit);

    expect($finalResult['status'])->toBe('completed');
    expect($finalResult['completionResult'])->toBe('done');
    expect($finalResult['context']['account']['ssn'])->toBe(Redactor::MASK);
    expect($completedContext['account']['ssn'])->toBe('123-45-6789');
    expect($completedContext)->not->toHaveKey('company');
    expect($completedResults)->toHaveKeys(['account', 'confirm']);
    expect(Cache::get($cacheKey))->toBeNull();
});

final class ChainDynamicSecretForm extends AbstractForm
{
    private bool $withDynamicSecret = false;

    public function enableDynamicSecret(bool $enabled = true): static
    {
        $this->withDynamicSecret = $enabled;

        return $this;
    }

    public function id(): string
    {
        return 'chain-dynamic-secret';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/chain/dynamic', 'POST');
    }

    public function schema(): array
    {
        $nodes = [
            TextInput::make('label')->required(),
            TagInput::make('tags')->nullable(),
        ];

        if ($this->withDynamicSecret) {
            $nodes[] = TextInput::make('api_secret')->required()->encrypted();
        }

        return $nodes;
    }

    public function handle(mixed $data): mixed
    {
        return new JsonResponse(['step' => 'dynamic', 'ok' => true]);
    }
}

final class ChainJsonFinalForm extends AbstractForm
{
    public function id(): string
    {
        return 'chain-json-final';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/chain/final', 'POST');
    }

    public function schema(): array
    {
        return [
            Toggle::make('approved')->default(true),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return new JsonResponse(['step' => 'final', 'ok' => true]);
    }
}

it('fails closed without a bound request, honors configure() encrypted fields, strips forged markers, and normalizes symmetric stepResults', function (): void {
    $user = TestUser::query()->create(['name' => 'Hardened Chain', 'email' => 'hardened-chain@test.local']);
    $completedContext = null;
    $completedResults = null;

    $chain = FormChain::make('hardened')
        ->forSubject('sub-99')
        ->step(
            'dynamic',
            ChainDynamicSecretForm::class,
            'Dynamic',
            configure: static function (AbstractForm $form, array $ctx): void {
                if ($form instanceof ChainDynamicSecretForm) {
                    $form->enableDynamicSecret(true);
                }
            },
        )
        ->step('final', ChainJsonFinalForm::class, 'Final')
        ->onComplete(static function (array $ctx, array $results) use (&$completedContext, &$completedResults): string {
            $completedContext = $ctx;
            $completedResults = $results;

            return 'ok';
        });

    // Fail closed when no request is supplied or bound.
    $previousRequest = app()->bound('request') ? app('request') : null;
    app()->forgetInstance('request');
    try {
        expect(fn () => $chain->state(null))->toThrow(InvalidContextTokenException::class);
    } finally {
        if ($previousRequest instanceof Request) {
            app()->instance('request', $previousRequest);
        }
    }

    $step1Props = $chain->toInertiaProps(chainRequestFor($user));
    $step1Submit = chainRequestFor($user, '/chain/dynamic', 'POST', [
        'label' => 'Primary',
        'api_secret' => 'sk_live_super_secret',
        'tags' => ['__fb_enc' => 'forged-ciphertext'],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $step1Props['form']['contextToken'],
    ]);

    $res1 = $chain->submitCurrent($step1Submit);
    expect($res1['context']['dynamic']['api_secret'])->toBe(Redactor::MASK);
    expect($res1['context']['dynamic'])->not->toHaveKey('tags');

    $scopeHash = ScopeHash::make(null, 'chain:hardened', 'user:'.$user->id, 'sub-99');
    $rawCached = Cache::get('fb:chain:'.$scopeHash);
    expect($rawCached)->toBeArray();
    expect(FieldEncryption::isEncrypted($rawCached['context']['dynamic']['api_secret']))->toBeTrue();
    expect($rawCached['context']['dynamic'])->not->toHaveKey('tags');

    expect($chain->state(chainRequestFor($user))['context']['dynamic']['api_secret'])->toBe(Redactor::MASK);
    expect($chain->state(chainRequestFor($user), redact: false)['context']['dynamic']['api_secret'])->toBe('sk_live_super_secret');

    $step2Props = $chain->toInertiaProps(chainRequestFor($user));
    expect($step2Props['context']['dynamic']['api_secret'])->toBe(Redactor::MASK);

    $step2Submit = chainRequestFor($user, '/chain/final', 'POST', [
        'approved' => true,
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $step2Props['form']['contextToken'],
    ]);

    $finalRes = $chain->submitCurrent($step2Submit);
    expect($finalRes['status'])->toBe('completed');
    expect($finalRes['context']['dynamic']['api_secret'])->toBe(Redactor::MASK);
    expect($completedContext['dynamic']['api_secret'])->toBe('sk_live_super_secret');
    expect($completedResults)->toBe([
        'dynamic' => ['step' => 'dynamic', 'ok' => true],
        'final' => ['step' => 'final', 'ok' => true],
    ]);
});

it('isolates FormChain state across tenants via ScopeHash', function (): void {
    $user = TestUser::query()->create(['name' => 'Tenant User', 'email' => 'tenant-chain@test.local']);
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-Id'));

    $chain = FormChain::make('tenant-flow')
        ->step('account', ChainAccountForm::class)
        ->step('confirm', ChainConfirmForm::class);

    $tenantAReq = chainRequestFor($user, '/chain/account', 'GET', [], ['X-Tenant-Id' => 'tenant-a']);
    $tenantAToken = $chain->toInertiaProps($tenantAReq)['form']['contextToken'];

    $tenantASubmit = chainRequestFor($user, '/chain/account', 'POST', [
        'email' => 'a@tenant.local',
        'ssn' => '111-11-1111',
        'password' => 'pw-a',
        'needs_company' => false,
    ], [
        'Accept' => 'application/json',
        'X-Tenant-Id' => 'tenant-a',
        'X-Form-Context-Token' => $tenantAToken,
    ]);
    $chain->submitCurrent($tenantASubmit);

    $tenantBReq = chainRequestFor($user, '/chain', 'GET', [], ['X-Tenant-Id' => 'tenant-b']);
    $tenantBState = $chain->state($tenantBReq);

    expect($tenantBState['completedSteps'])->toBe([]);
    expect($tenantBState['context'])->toBe([]);
    expect($tenantBState['currentStepKey'])->toBe('account');
});
