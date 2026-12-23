<?php

declare(strict_types=1);

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Observability\OpenTelemetryTracer;
use Eidos\Forms\Observability\RedactingLogProcessor;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Eidos\Forms\Pulse\Recorders\PulseRecorderSupport;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\Redactor;

final class W4FObservabilityForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-obs-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-obs-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('tax_code')->label('Tax code')->sensitive(),
            TextInput::make('public_title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('strips PII deny-listed keys, normalizes repeater paths, and HMAC-hashes tenant_id only when opted in', function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('form-builder.observability.otel.include_tenant', false);
    config()->set('form-builder.observability.otel.hash_tenant', true);

    $sanitized = SpanAttributeSanitizer::sanitize([
        'form_builder.field' => 'items.0.email_note',
        'form_builder.key' => 'ok',
        'user_email' => 'alice@example.test',
        'password' => 'hunter2',
        'auth_token' => 'tok_123',
        'search_query' => 'private search',
        'raw_value' => 'secret',
        'tenant_id' => 'tenant-42',
    ], config());

    expect($sanitized)->toHaveKey('form_builder.key', 'ok');
    expect($sanitized)->toHaveKey('form_builder.field', 'items.*.email_note');
    expect($sanitized)->not->toHaveKey('user_email');
    expect($sanitized)->not->toHaveKey('password');
    expect($sanitized)->not->toHaveKey('auth_token');
    expect($sanitized)->not->toHaveKey('search_query');
    expect($sanitized)->not->toHaveKey('raw_value');
    expect($sanitized)->not->toHaveKey('tenant_id');

    config()->set('form-builder.observability.otel.include_tenant', true);
    $withHashedTenant = SpanAttributeSanitizer::sanitize(['tenant_id' => 'tenant-42'], config());
    $derivedKey = KeyDerivation::deriveKey('fb-otel-tenant-v1', (string) config('app.key'));
    expect($withHashedTenant['tenant_id'] ?? null)
        ->toBe(hash_hmac('sha256', 'tenant-42', $derivedKey))
        ->not->toBe(hash_hmac('sha256', 'tenant-42', (string) config('app.key')));
});

it('redacts default secrets and sensitive form fields in log context, extra, and message', function (): void {
    $ctx = app(FormBuilderContext::class);
    $ctx->setForm(new W4FObservabilityForm);

    $processor = new RedactingLogProcessor(app());
    $record = $processor([
        'message' => 'Failed saving tax_code ZX-998877 for form',
        'context' => [
            'password' => 'super-secret-pw',
            'tax_code' => 'ZX-998877',
            'public_title' => 'Safe Title',
            'nested' => ['token' => 'tok_secret_value'],
        ],
        'extra' => [
            'tenant_id' => 'tenant-77',
        ],
    ]);

    expect($record['context']['password'])->toBe(Redactor::MASK);
    expect($record['context']['tax_code'])->toBe(Redactor::MASK);
    expect($record['context']['nested']['token'])->toBe(Redactor::MASK);
    expect($record['context']['public_title'])->toBe('Safe Title');
    expect($record['extra']['tenant_id'])->toBe(Redactor::MASK);
    expect($record['message'])->not->toContain('ZX-998877');
});

it('executes OpenTelemetryTracer callbacks cleanly without optional SDK and normalizes Pulse keys', function (): void {
    config()->set('form-builder.observability.otel.enabled', false);
    $tracer = new OpenTelemetryTracer(app());

    $result = $tracer->span('form_builder.test', static fn (): string => 'span-ok', [
        'form_builder.field' => 'rows.12.title',
        'secret_field' => 'omit',
    ]);
    expect($result)->toBe('span-ok');

    expect(PulseRecorderSupport::buildKey(['order|form', 'items.3.code']))
        ->toBe('order_form|items.*.code');
    expect(PulseRecorderSupport::isIgnored(['ignore' => ['/^internal-/']], 'internal-health'))->toBeTrue();
    expect(PulseRecorderSupport::isIgnored(['ignore' => ['/^internal-/']], 'public-signup'))->toBeFalse();
    expect(PulseRecorderSupport::scoreBucket(0.84))->toBe('0.8-0.9');
});
