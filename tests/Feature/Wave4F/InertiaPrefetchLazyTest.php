<?php

declare(strict_types=1);

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;

final class W4FLazyNodeForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-lazy-node-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-lazy-node-form', 'POST');
    }

    public function schema(): array
    {
        return [
            Section::make('Public Details', 'public_details')
                ->lazy()
                ->schema([
                    TextInput::make('nickname')->label('Nickname'),
                ]),
            Section::make('Restricted Details', 'restricted_details')
                ->lazy()
                ->canSee(static fn (): bool => false)
                ->schema([
                    TextInput::make('secret_note')->label('Secret note'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function makeW4FLazyToken(TestUser $user): string
{
    $now = now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FLazyNodeForm::class,
        formId: 'w4f-lazy-node-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-w4f-lazy',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));
}

it('serves visible lazy nodes and returns identical 404 node_not_found for unknown and canSee-pruned nodes', function (): void {
    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FLazyNodeForm::class);

    $user = TestUser::query()->create(['name' => 'Lazy User', 'email' => 'lazy@test.local']);
    $token = makeW4FLazyToken($user);

    $ok = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/w4f-lazy-node-form/nodes/public_details');

    $ok->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertJsonPath('node.name', 'public_details')
        ->assertJsonPath('node.props.lazy', true)
        ->assertJsonPath('node.children.0.name', 'nickname');

    $unknown = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/w4f-lazy-node-form/nodes/does_not_exist');

    $pruned = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/w4f-lazy-node-form/nodes/restricted_details');

    $malformed = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/w4f-lazy-node-form/nodes/bad$key');

    $unknown->assertStatus(404)->assertJsonPath('code', 'node_not_found');
    $pruned->assertStatus(404)->assertJsonPath('code', 'node_not_found');
    $malformed->assertStatus(404)->assertJsonPath('code', 'node_not_found');

    expect($pruned->getContent())->toBe($unknown->getContent());
    expect($malformed->getContent())->toBe($unknown->getContent());
});
