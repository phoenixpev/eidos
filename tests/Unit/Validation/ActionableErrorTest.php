<?php

declare(strict_types=1);

use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Validation\ActionableError;
use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

it('exposes backed values for SoftValidationMode', function (): void {
    expect(SoftValidationMode::Informational->value)->toBe('informational');
    expect(SoftValidationMode::RequireAcknowledgement->value)->toBe('require_acknowledgement');
    expect(SoftValidationMode::from('informational'))->toBe(SoftValidationMode::Informational);
    expect(SoftValidationMode::from('require_acknowledgement'))->toBe(SoftValidationMode::RequireAcknowledgement);
});

it('builds immutable ActionableError value objects and validates messages', function (): void {
    $base = ActionableError::make('This email address is already registered.');

    expect((string) $base)->toBe('This email address is already registered.');
    expect($base->getMessage())->toBe('This email address is already registered.');
    expect($base->hasAction())->toBeFalse();
    expect($base->getAction())->toBeNull();
    expect($base->toArray())->toBe([
        'message' => 'This email address is already registered.',
        'action' => null,
    ]);

    $withAction = $base->action('Sign in instead', '/login');

    expect($base->hasAction())->toBeFalse();
    expect($withAction->hasAction())->toBeTrue();
    expect($withAction->toArray())->toBe([
        'message' => 'This email address is already registered.',
        'action' => [
            'label' => 'Sign in instead',
            'url' => '/login',
            'method' => 'get',
            'event' => null,
            'external' => false,
        ],
    ]);

    $withEvent = $base->eventAction('Retry payment', 'retry-payment.v2:now');
    expect($withEvent->getAction())->toBe([
        'label' => 'Retry payment',
        'url' => null,
        'method' => 'get',
        'event' => 'retry-payment.v2:now',
        'external' => false,
    ]);

    expect(static fn () => ActionableError::make('   '))
        ->toThrow(InvalidArgumentException::class);
});

it('allows only single-slash relative paths and credential-free http(s) URLs', function (string $url): void {
    expect(ActionableError::isSafeUrl($url))->toBeTrue();
    expect(ActionableError::assertSafeUrl($url))->toBe($url);
})->with([
    'root' => ['/'],
    'relative path' => ['/login'],
    'relative with query and hash' => ['/billing/cards?tab=payment#top'],
    'relative with backslash in query' => ['/billing/cards?ref=a\\b'],
    'https url' => ['https://app.example.com/login'],
    'http ipv4 with port' => ['http://127.0.0.1:8000/reset'],
    'http ipv6 with port' => ['http://[::1]:8000/reset'],
    'max length 2048' => ['/'.str_repeat('a', ActionableError::MAX_URL_LENGTH - 1)],
]);

it('rejects unsafe URL schemes, smuggling vectors, credentials, control characters, and oversized URLs', function (string $url): void {
    expect(ActionableError::isSafeUrl($url))->toBeFalse();
    expect(static fn () => ActionableError::assertSafeUrl($url))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'whitespace only' => ['   '],
    'javascript lower' => ['javascript:alert(1)'],
    'javascript upper' => ['JAVASCRIPT:alert(1)'],
    'javascript leading spaces' => ['  javascript:alert(1)'],
    'javascript tab' => ["java\tscript:alert(1)"],
    'javascript newline' => ["java\nscript:alert(1)"],
    'data html' => ['data:text/html,<script>alert(1)</script>'],
    'data base64' => ['data:text/plain;base64,SGVsbG8='],
    'vbscript' => ['vbscript:msgbox(1)'],
    'file scheme' => ['file:///etc/passwd'],
    'blob scheme' => ['blob:https://example.com/uuid'],
    'mailto scheme' => ['mailto:a@b.com'],
    'tel scheme' => ['tel:+123456'],
    'protocol relative double slash' => ['//evil.example.com/phish'],
    'protocol relative triple slash' => ['///evil.example.com'],
    'backslash after slash' => ['/\\evil.example.com'],
    'backslash in relative path' => ['/billing\\cards'],
    'backslash in authority' => ['https://evil.test\\@good.test'],
    'userinfo credentials' => ['https://user:pass@evil.test/login'],
    'empty userinfo at sign' => ['https://@evil.test/login'],
    'missing host https' => ['https://'],
    'missing host http path' => ['http:///path'],
    'bare relative' => ['login'],
    'parent traversal' => ['../admin'],
    'dot relative' => ['./pay'],
    'null byte' => ["/login\x00"],
    'trailing newline' => ["/login\n"],
    'del control char' => ["/login\x7F"],
    'exceeds 2048 bytes' => ['/'.str_repeat('a', ActionableError::MAX_URL_LENGTH)],
]);

it('validates action labels, methods, event names, and rejects external or cross-origin post actions', function (): void {
    config()->set('app.url', 'https://app.example.com');

    expect(static fn () => ActionableError::make('Err')->action('   ', '/login'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->action(str_repeat('a', ActionableError::MAX_LABEL_LENGTH + 1), '/login'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->action('Fix'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->action('Fix', '/login', method: 'delete'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->action('Fix', '/login', method: 'post', external: true))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->action('Fix', 'https://other.test/pay', method: 'post'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->eventAction('Fix', 'bad event!'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ActionableError::make('Err')->eventAction('Fix', "retry-payment\n"))
        ->toThrow(InvalidArgumentException::class);

    $relativePost = ActionableError::make('Err')->action('Retry', '/retry', method: 'post');
    expect($relativePost->getAction()['method'] ?? null)->toBe('post');

    $sameOriginPost = ActionableError::make('Err')->action('Retry', 'https://app.example.com/retry', method: 'post');
    expect($sameOriginPost->getAction()['url'] ?? null)->toBe('https://app.example.com/retry');

    $externalGet = ActionableError::make('Err')->action('Docs', 'https://other.test/docs', method: 'get', external: true);
    expect($externalGet->getAction()['external'] ?? null)->toBeTrue();

    // Fail closed when no allowed origins can be resolved for an absolute POST URL.
    $previousAppUrl = config('app.url');
    $hadRequest = app()->bound('request');
    $previousRequest = $hadRequest ? app('request') : null;
    try {
        config()->set('app.url', '');
        app()->forgetInstance('request');

        expect(static fn () => ActionableError::make('Err')->action('Retry', 'https://other.test/pay', method: 'post'))
            ->toThrow(InvalidArgumentException::class);

        $stillAllowedRelative = ActionableError::make('Err')->action('Retry', '/retry', method: 'post');
        expect($stillAllowedRelative->getAction()['url'] ?? null)->toBe('/retry');
    } finally {
        config()->set('app.url', $previousAppUrl);
        if ($hadRequest && $previousRequest !== null) {
            app()->instance('request', $previousRequest);
        }
    }
});

it('evaluates soft rules, suppresses hard-errored paths, scopes onlyKeys, and mints deterministic tokens', function (): void {
    $validator = new SoftValidator;

    $empty = $validator->validate([], [], [], []);
    expect($empty)->toBe([
        'warnings' => [],
        'requiredWarnings' => [],
        'warningModes' => [],
    ]);

    $result = $validator->validate(
        softRules: [
            'discount' => ['numeric', 'lte:30'],
            'memo' => ['min:10'],
            'note' => ['min:10'],
            'other' => ['min:5'],
            'items.0.discount' => ['numeric', 'lte:20'],
        ],
        softMessages: [
            'discount.lte' => 'Discount exceeds 30%.',
            'memo.min' => 'Memo is brief.',
            'items.0.discount.lte' => 'Line discount exceeds 20%.',
        ],
        attributes: [],
        data: [
            'discount' => 45,
            'memo' => 'hi',
            'note' => 'short',
            'other' => 'no',
            'items' => [['discount' => 25]],
        ],
        defaultMode: SoftValidationMode::Informational,
        fieldModes: [
            'discount' => SoftValidationMode::RequireAcknowledgement,
            'items.0.discount' => SoftValidationMode::RequireAcknowledgement,
        ],
        onlyKeys: ['discount', 'memo', 'note', 'items'],
        hardErrors: [
            'note' => ['Note is invalid.'],
            'discount' => [],
        ],
    );

    $expectedDiscountToken = SoftValidator::tokenFor('discount', 'Discount exceeds 30%.');
    $expectedRowToken = SoftValidator::tokenFor('items.0.discount', 'Line discount exceeds 20%.');

    expect($result['warnings'])->toBe([
        'discount' => ['Discount exceeds 30%.'],
        'memo' => ['Memo is brief.'],
        'items.0.discount' => ['Line discount exceeds 20%.'],
    ]);
    expect($result['warningModes'])->toBe([
        'discount' => 'require_acknowledgement',
        'memo' => 'informational',
        'items.0.discount' => 'require_acknowledgement',
    ]);
    expect($result['requiredWarnings'])->toBe([$expectedDiscountToken, $expectedRowToken]);
    expect($expectedDiscountToken)->toBe('discount:'.substr(hash('sha256', "discount\0Discount exceeds 30%."), 0, 12));

    expect(SoftValidator::unacknowledgedTokens($result['requiredWarnings'], [$expectedDiscountToken]))
        ->toBe([$expectedRowToken]);
    expect(SoftValidator::unacknowledgedTokens($result['requiredWarnings'], ['discount:000000000000']))
        ->toBe([$expectedDiscountToken, $expectedRowToken]);

    expect(SoftValidator::extractPathFromToken($expectedDiscountToken))->toBe('discount');
    expect(SoftValidator::extractPathFromToken($expectedRowToken))->toBe('items.0.discount');
    expect(SoftValidator::extractPathFromToken('items.0:meta:abcdef123456'))->toBe('items.0:meta');
    expect(SoftValidator::extractPathFromToken(':abcdef123456'))->toBeNull();
    expect(SoftValidator::extractPathFromToken('discount:short'))->toBeNull();
    expect(SoftValidator::extractPathFromToken('discount:ABCDEF123456'))->toBeNull();
    expect(SoftValidator::extractPathFromToken('discount'))->toBeNull();
});

it('builds FormValidationException JSON 422 responses with object maps and parity keys', function (): void {
    $exception = FormValidationException::fromFeedback(
        errors: ['email' => ['Already registered.']],
        errorBag: 'signupForm',
        warnings: ['discount' => ['High discount.']],
        requiredWarnings: ['discount:a1b2c3d4e5f6'],
        warningsRequireAcknowledgement: true,
        asJsonResponse: true,
    );

    expect($exception)->toBeInstanceOf(ValidationException::class);
    expect($exception->errorBag)->toBe('signupForm');
    expect($exception->warnings)->toBe(['discount' => ['High discount.']]);
    expect($exception->requiredWarnings)->toBe(['discount:a1b2c3d4e5f6']);
    expect($exception->warningsRequireAcknowledgement)->toBeTrue();
    expect($exception->positive)->toBe([]);
    expect($exception->info)->toBe([]);
    expect($exception->actionableErrors)->toBe([]);
    expect($exception->response)->toBeInstanceOf(JsonResponse::class);
    expect($exception->response->getStatusCode())->toBe(422);

    $rawJson = $exception->response->getContent();
    expect($rawJson)->toBeString();
    expect($rawJson)->toContain('"positive":{}');
    expect($rawJson)->toContain('"info":{}');
    expect($rawJson)->toContain('"actionableErrors":{}');

    $decoded = json_decode((string) $rawJson, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded)->toBe([
        'message' => 'Already registered.',
        'errors' => ['email' => ['Already registered.']],
        'warnings' => ['discount' => ['High discount.']],
        'requiredWarnings' => ['discount:a1b2c3d4e5f6'],
        'warningsRequireAcknowledgement' => true,
        'positive' => [],
        'info' => [],
        'actionableErrors' => [],
    ]);
});

it('flashes formBuilder feedback for Inertia 302 responses without attaching a JsonResponse', function (): void {
    $request = Request::create('/orders', 'POST');
    $session = app('session')->driver();
    $session->start();
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    $actionable = [
        'card_number' => [
            ActionableError::make('Card declined.')
                ->action('Update card', '/billing/cards')
                ->toArray(),
        ],
    ];

    $exception = FormValidationException::fromFeedback(
        errors: ['card_number' => ['Card declined.']],
        errorBag: 'orderForm',
        warnings: ['discount' => ['High discount.']],
        requiredWarnings: ['discount:a1b2c3d4e5f6'],
        warningsRequireAcknowledgement: false,
        positive: ['coupon' => 'Coupon applied.'],
        info: ['vat' => 'Verified.'],
        actionableErrors: $actionable,
        asJsonResponse: false,
        formId: 'order-form',
    );

    expect($exception->response)->toBeNull();
    expect($exception->errorBag)->toBe('orderForm');

    $expectedFlash = [
        'warnings' => ['discount' => ['High discount.']],
        'requiredWarnings' => ['discount:a1b2c3d4e5f6'],
        'warningsRequireAcknowledgement' => false,
        'positive' => ['coupon' => 'Coupon applied.'],
        'info' => ['vat' => 'Verified.'],
        'actionableErrors' => $actionable,
        'formId' => 'order-form',
    ];

    expect($session->get('formBuilder'))->toBe($expectedFlash);
    expect($session->get('inertia.flash_data.formBuilder'))->toBe($expectedFlash);
});

it('does not flash formBuilder feedback when an Inertia FormValidationException has no feedback payload', function (): void {
    $request = Request::create('/orders', 'POST');
    $session = app('session')->driver();
    $session->start();
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    $exception = FormValidationException::fromFeedback(
        errors: ['title' => ['Title is required.']],
        errorBag: 'orderForm',
        asJsonResponse: false,
    );

    expect($exception->response)->toBeNull();
    expect($session->has('formBuilder'))->toBeFalse();
    expect($session->has('inertia.flash_data'))->toBeFalse();
});
