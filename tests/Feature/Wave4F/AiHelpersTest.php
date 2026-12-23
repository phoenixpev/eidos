<?php

declare(strict_types=1);

use Eidos\Forms\Ai\AiManager;
use Eidos\Forms\Ai\AiSourcePolicy;
use Eidos\Forms\Ai\FormBlueprintGenerator;
use Eidos\Forms\Ai\FormBlueprintValidator;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Models\FormAiRun;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Resources\AiRunsPrivacyResource;
use Eidos\Forms\Support\PhpLiteral;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    if (! Schema::hasTable('form_ai_runs')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_ai_runs_table.php.stub';
        $migration->up();
    }
});

it('defaults AiManager to unconfigured null driver and swaps in FakeAiDriver via AiManager::fake()', function (): void {
    config()->set('form-builder.ai.driver', 'null');
    $manager = new AiManager(app());
    expect($manager->getDefaultDriver())->toBe('null');
    expect($manager->isConfigured())->toBeFalse();

    $fake = AiManager::fake([
        'classify' => [
            'suggestions' => [['value' => 'billing', 'confidence' => 0.92]],
            'model' => 'fake-v1',
        ],
    ]);

    $configured = app(AiManager::class);
    expect($configured->getDefaultDriver())->toBe('fake');
    expect($configured->isConfigured())->toBeTrue();

    $result = $configured->driver()->classify(['text' => 'Need invoice help']);
    expect($result['suggestions'][0]['value'])->toBe('billing');
    expect($result['model'])->toBe('fake-v1');
    $fake->assertClassified();
});

it('enforces AiSourcePolicy default block, unconditional encrypted/sensitive/password blocks, and Special/Credential blocking', function (): void {
    config()->set('form-builder.ai.pii_policy.default', 'block');
    config()->set('form-builder.ai.pii_policy.categories', []);
    $policy = new AiSourcePolicy(config());

    // Non-PII regular field allowed.
    expect($policy->evaluate(TextInput::make('topic'))['action'])->toBe(AiSourcePolicy::ACTION_ALLOW);

    // Unconditional blocks regardless of formAllowCategories or relaxed default.
    config()->set('form-builder.ai.pii_policy.default', 'allow');
    expect($policy->evaluate(TextInput::make('secret_enc')->encrypted(), ['name'])['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);
    expect($policy->evaluate(TextInput::make('secret_sens')->sensitive(), ['name'])['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);
    expect($policy->evaluate(PasswordInput::make('pw'), ['credential'])['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);

    // Special category and Credential stay blocked by default even when global default is relaxed.
    expect($policy->evaluate(TextInput::make('health_note')->pii(PiiCategory::Health), ['health'])['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);
    expect($policy->evaluate(TextInput::make('api_cred')->pii(PiiCategory::Credential), ['credential'])['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);

    // Standard PII respects default='block', allows explicit form opt-in, and honors redact policy.
    config()->set('form-builder.ai.pii_policy.default', 'block');
    expect($policy->evaluate(TextInput::make('customer_email')->pii(PiiCategory::Email))['action'])->toBe(AiSourcePolicy::ACTION_BLOCK);
    expect($policy->evaluate(TextInput::make('customer_email')->pii(PiiCategory::Email), ['email'])['action'])->toBe(AiSourcePolicy::ACTION_ALLOW);

    config()->set('form-builder.ai.pii_policy.categories', ['email' => 'redact']);
    expect($policy->evaluate(TextInput::make('customer_email')->pii(PiiCategory::Email))['action'])->toBe(AiSourcePolicy::ACTION_REDACT);
});

it('validates form blueprints strictly and generates injection-safe PHP via PhpLiteral', function (): void {
    $validator = new FormBlueprintValidator;
    $generator = new FormBlueprintGenerator;

    // Unknown root key, _fb_ reserved name, invalid component, and regex without flag are rejected.
    $invalid = $validator->validate([
        'formName' => 'BadBlueprintForm',
        'unexpected' => true,
        'fields' => [
            [
                'name' => '_fb_reserved',
                'component' => 'raw_php',
                'label' => 'Bad',
                'rules' => ['regex:/abc/'],
            ],
        ],
    ], ['text', 'select']);

    expect($invalid['valid'])->toBeFalse();
    expect($invalid['blueprint'])->toBeNull();
    expect(implode(' ', $invalid['errors']))
        ->toContain('Unknown root blueprint key')
        ->toContain('_fb_')
        ->toContain('component')
        ->toContain('--allow-regex');

    // Valid blueprint containing quotes, dollar signs, and newlines escapes cleanly via PhpLiteral.
    $maliciousLabel = "User's \$name\n// injected";
    $valid = $validator->validate([
        'formName' => 'SafeContactForm',
        'mode' => 'single_page',
        'fields' => [
            [
                'name' => 'contact_name',
                'component' => 'text',
                'label' => $maliciousLabel,
                'rules' => ['required', 'string'],
                'pii' => 'name',
            ],
            [
                'name' => 'topic',
                'component' => 'select',
                'label' => "Topic 'A' \$x",
                'rules' => ['required'],
                'options' => [
                    ['value' => 'sales', 'label' => "Sales & 'Info'"],
                ],
            ],
        ],
    ], ['text', 'select']);

    expect($valid['valid'])->toBeTrue();
    $code = $generator->generate($valid['blueprint'], 'App\\Forms');
    expect($code)->toContain('final class SafeContactForm extends AbstractForm');
    expect($code)->toContain('->pii(PiiCategory::Name)');
    expect($code)->toContain(PhpLiteral::string("Topic 'A' \$x"));
    expect($code)->not->toContain("->label('User's");
    // Must not contain raw unescaped newline/comment injection from label text.
    expect($code)->not->toContain("\n// injected");
});

it('locates, anonymises, and deletes form_ai_runs records via AiRunsPrivacyResource', function (): void {
    $user = TestUser::query()->create(['name' => 'AI User', 'email' => 'ai-dsr@test.local']);

    $run = FormAiRun::query()->create([
        'tenant_id' => 'tenant-ai',
        'form_key' => 'support-form',
        'field_path' => 'category',
        'capability' => 'classify',
        'driver' => 'fake',
        'model' => 'fake-v1',
        'status' => 'ok',
        'input_hash' => hash('sha256', 'hello'),
        'input_chars' => 5,
        'latency_ms' => 12,
        'actor_type' => $user::class,
        'actor_id' => (string) $user->id,
        'payload' => ['prompt' => 'secret text'],
    ]);

    $resource = new AiRunsPrivacyResource;
    expect($resource->name())->toBe('form_ai_runs');
    expect($resource->supportsAnonymise())->toBeTrue();

    $subject = SubjectIdentity::make('tenant-ai')->user($user);
    $refs = $resource->locate($subject, app(SubjectIndex::class))->all();
    expect($refs)->toHaveCount(1);
    expect($refs[0]->recordId)->toBe($run->id);

    $anonPlan = $resource->plan($refs[0], ErasureStrategy::Anonymise);
    expect($resource->erase($anonPlan)->status)->toBe('anonymised');

    $refreshed = FormAiRun::query()->findOrFail($run->id);
    expect($refreshed->actor_type)->toBeNull();
    expect($refreshed->actor_id)->toBeNull();
    expect($refreshed->payload)->toBeNull();

    $delPlan = $resource->plan($refs[0], ErasureStrategy::Delete);
    expect($resource->erase($delPlan)->status)->toBe('deleted');
    expect(FormAiRun::query()->find($run->id))->toBeNull();
});

it('scaffolds forms with make:form --prompt and --from-blueprint and rejects combining both', function (): void {
    // Mutually exclusive flags -> Command::INVALID (2).
    $this->artisan('make:form', [
        'name' => 'ConflictAiForm',
        '--prompt' => 'A contact form',
        '--from-blueprint' => 'blueprint.json',
    ])->assertExitCode(2);

    $generatedPath = app()->path('Forms/W4FPromptScaffoldForm.php');
    $blueprintPath = sys_get_temp_dir().'/w4f_bp_'.bin2hex(random_bytes(4)).'.json';
    $fromBpPath = app()->path('Forms/W4FImportedBlueprintForm.php');

    $blueprint = [
        'formName' => 'W4FPromptScaffoldForm',
        'mode' => 'single_page',
        'fields' => [
            [
                'name' => 'full_name',
                'component' => 'text',
                'label' => 'Full name',
                'rules' => ['required', 'string'],
            ],
        ],
    ];

    try {
        AiManager::fake([
            'scaffold' => ['blueprint' => $blueprint, 'model' => 'fake-v1'],
        ]);

        $this->artisan('make:form', [
            'name' => 'W4FPromptScaffoldForm',
            '--prompt' => 'Collect full name',
            '--accept-ai-output' => true,
            '--force' => true,
        ])->assertExitCode(0);

        expect(is_file($generatedPath))->toBeTrue();
        expect((string) file_get_contents($generatedPath))->toContain('final class W4FPromptScaffoldForm extends AbstractForm');

        $blueprint['formName'] = 'W4FImportedBlueprintForm';
        file_put_contents($blueprintPath, json_encode($blueprint, JSON_THROW_ON_ERROR));

        $this->artisan('make:form', [
            'name' => 'W4FImportedBlueprintForm',
            '--from-blueprint' => $blueprintPath,
            '--force' => true,
        ])->assertExitCode(0);

        expect(is_file($fromBpPath))->toBeTrue();
        expect((string) file_get_contents($fromBpPath))->toContain('final class W4FImportedBlueprintForm extends AbstractForm');
    } finally {
        File::delete($generatedPath);
        File::delete($fromBpPath);
        File::delete($blueprintPath);
    }
});
