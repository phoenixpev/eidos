<?php

declare(strict_types=1);

use Eidos\Forms\Caching\CompiledSchemaBlueprint;
use Eidos\Forms\Contracts\NormalizesWireValue;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Schema\DatabaseSchemaDriver;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\MissingBlindIndexKeyException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\SchemaHasher;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Testing\SchemaSnapshotAssertion;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

final class EditionContractNormalizingField extends AbstractField implements NormalizesWireValue
{
    /** @var list<mixed> */
    public static array $seenRawValues = [];

    public function getComponent(): string
    {
        return 'text_input';
    }

    public function normalizeWireValue(mixed $value): mixed
    {
        self::$seenRawValues[] = $value;

        if (is_string($value)) {
            return strtoupper(trim($value));
        }

        return $value;
    }
}

final class EditionContractSimpleForm extends AbstractForm
{
    /** @var array<string, mixed>|null */
    public static ?array $lastHandledPayload = null;

    public static string $endpointMethod = 'POST';

    public function id(): string
    {
        return 'edition-contract-simple';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__edition-contract-simple', self::$endpointMethod);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->pii(PiiCategory::Name)
                ->subjectIdentifier()
                ->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$lastHandledPayload = is_array($data) ? $data : null;

        return $data;
    }
}

final class EditionContractPrefixStripForm extends AbstractForm
{
    /** @var array<string, mixed>|null */
    public static ?array $lastHandledPayload = null;

    public function id(): string
    {
        return 'edition-contract-prefix-strip';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__edition-contract-prefix-strip', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$lastHandledPayload = is_array($data) ? $data : null;

        return $data;
    }
}

final class EditionContractLintWarningForm extends AbstractForm
{
    public function id(): string
    {
        return 'edition-contract-lint-warning';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__edition-contract-lint-warning', 'POST');
    }

    public function schema(): array
    {
        return [
            Group::make('_internal_group')
                ->schema([
                    TextInput::make('_secret_field')->label('Secret'),
                    TextInput::make('normal_field')->label('Normal'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class EditionContractFormulaNormForm extends AbstractForm
{
    public function id(): string
    {
        return 'edition-contract-formula-norm';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__edition-contract-formula-norm', 'POST')
            ->computedVariable('upper_code', 'code');
    }

    public function schema(): array
    {
        return [
            EditionContractNormalizingField::make('code')->label('Code')->required(),
            Group::make('meta_group')
                ->prefix('meta')
                ->schema([
                    EditionContractNormalizingField::make('tag')->label('Tag'),
                ]),
            Repeater::make('items')
                ->schema([
                    EditionContractNormalizingField::make('sku')->label('SKU'),
                ]),
            BlockBuilder::make('blocks')
                ->blocks([
                    Block::make('note')
                        ->schema([
                            EditionContractNormalizingField::make('heading')->label('Heading'),
                        ]),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class EditionContractOptionProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        return OptionCollection::empty($query->perPage);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return [];
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class EditionContractAllowOtherForm extends AbstractForm
{
    public function id(): string
    {
        return 'edition-contract-allow-other';
    }

    public function schema(): array
    {
        return [
            Select::make('remote_select')
                ->remoteOptions(EditionContractOptionProvider::class)
                ->allowOther('remote_other'),
            MultiSelect::make('remote_multi')
                ->remoteOptions(EditionContractOptionProvider::class)
                ->allowOther(),
            Combobox::make('custom_combo')
                ->options(['x' => 'X', 'y' => 'Y'])
                ->allowCustom()
                ->allowOther('combo_other'),
            Combobox::make('custom_combo_multi')
                ->multiple()
                ->options([1 => 'One', 2 => 'Two'])
                ->allowCustom()
                ->allowOther(),
            Select::make('static_clean')
                ->options(['a' => 'A', 'b' => 'B'])
                ->allowOther('custom_other'),
            Select::make('static_with_sentinel')
                ->options(['a' => 'A', 'custom_other' => 'Custom'])
                ->allowOther('custom_other'),
            MultiSelect::make('static_multi_with_sentinel')
                ->options(['s1' => 'S1', '__other__' => 'Other'])
                ->allowOther(),
            Select::make('static_int_string_sentinel')
                ->options([1 => 'One', 2 => 'Two'])
                ->allowOther('1'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function eclMakeRequest(string $method, string $uri, array $payload = [], ?string $sessionId = null): Request
{
    $request = Request::create($uri, $method, $payload);
    $session = new Store('test', new ArraySessionHandler(120), $sessionId ?? str_repeat('a', 40));
    $session->start();
    $request->setLaravelSession($session);

    return $request;
}

function eclSchemaDriver(): DatabaseSchemaDriver
{
    return new DatabaseSchemaDriver(
        connection: DB::connection(),
        hydrator: app(SchemaDefinitionHydrator::class),
        table: 'form_schema_definitions',
        allowGlobalFallback: true,
    );
}

beforeEach(function (): void {
    EditionContractNormalizingField::$seenRawValues = [];
    EditionContractSimpleForm::$lastHandledPayload = null;
    EditionContractSimpleForm::$endpointMethod = 'POST';
    EditionContractPrefixStripForm::$lastHandledPayload = null;
    config()->set('form-builder.security.allow_legacy_query_token_on_submit', false);
});

it('preserves all 19 shipped v0.3.0 FormErrorCode values verbatim and includes additive Edition codes', function (): void {
    $shippedV030 = [
        'form_builder_error',
        'invalid_context_token',
        'invalid_tenant_context',
        'optimistic_lock_conflict',
        'forbidden_provider',
        'forbidden_lookup',
        'forbidden_upload_field',
        'draft_not_found',
        'record_not_found',
        'upload_not_found',
        'rate_limited',
        'form_closed',
        'quota_exceeded',
        'guest_link_disabled',
        'guest_link_consumed',
        'review_forbidden',
        'pdf_export_disabled',
        'partial_capture_disabled',
        'ssrf_blocked',
    ];

    $allValues = array_map(static fn (FormErrorCode $case): string => $case->value, FormErrorCode::cases());

    foreach ($shippedV030 as $code) {
        expect($allValues)->toContain($code);
        expect(FormErrorCode::tryFrom($code))->not->toBeNull();
    }

    expect($shippedV030)->toHaveCount(19);
    expect(FormErrorCode::GuestLinksDisabled->value)->toBe('guest_link_disabled');
    expect(FormErrorCode::WebhookSecurityError->value)->toBe(WebhookSecurityException::ERROR_CODE);

    $editionCodes = [
        'context_token_expired',
        'preview_token_read_only',
        'missing_blind_index_key',
        'validation_failed',
        'unsupported_schema_format',
    ];

    foreach ($editionCodes as $code) {
        expect(FormErrorCode::tryFrom($code))->not->toBeNull();
    }
});

it('emits { error, code, message } and optional details from FormBuilderException::toArray()', function (): void {
    $withoutDetails = new FormBuilderException('Something broke', FormErrorCode::Forbidden->value, 403);
    expect($withoutDetails->toArray())->toBe([
        'error' => 'forbidden',
        'code' => 'forbidden',
        'message' => 'Something broke',
    ]);
    expect($withoutDetails->toArray())->not->toHaveKey('details');

    $withDetails = new FormBuilderException(
        'Validation failed',
        FormErrorCode::ValidationFailed->value,
        422,
        details: ['field' => 'email'],
    );
    expect($withDetails->toArray())->toBe([
        'error' => 'validation_failed',
        'code' => 'validation_failed',
        'message' => 'Validation failed',
        'details' => ['field' => 'email'],
    ]);

    $request = Request::create('/test', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
    $response = $withDetails->render($request);
    expect($response)->not->toBeFalse();
    expect($response->getStatusCode())->toBe(422);
    expect(json_decode((string) $response->getContent(), true))->toBe($withDetails->toArray());
});

it('unifies SchemaHasher across CompiledSchemaBlueprint and DatabaseSchemaDriver and emits v4 metadata in SchemaSerializer', function (): void {
    $definition = [
        ['component' => 'text', 'name' => 'full_name', 'label' => 'Full Name'],
        ['component' => 'number', 'name' => 'age', 'label' => 'Age'],
    ];
    $reorderedDefinition = [
        ['label' => 'Full Name', 'name' => 'full_name', 'component' => 'text'],
        ['name' => 'age', 'component' => 'number', 'label' => 'Age'],
    ];

    $blueprintHash = CompiledSchemaBlueprint::computeSchemaHash($definition);
    $blueprintHashReordered = CompiledSchemaBlueprint::computeSchemaHash($reorderedDefinition);

    expect($blueprintHash)
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->not->toStartWith('sha256:')
        ->toBe($blueprintHashReordered)
        ->toBe(SchemaHasher::hashCanonical($definition));

    $driver = eclSchemaDriver();
    $saved = $driver->save('ecl-unified-hash', $definition, version: 1, status: DatabaseSchemaDriver::STATUS_PUBLISHED);

    expect($saved['schema_hash'])
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->not->toStartWith('sha256:')
        ->toBe($blueprintHash);

    $overrides = ['mode' => 'wizard'];
    $savedWithOverrides = $driver->save('ecl-unified-hash-ov', $definition, version: 1, configOverrides: $overrides);
    expect($savedWithOverrides['schema_hash'])
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->toBe(CompiledSchemaBlueprint::computeSchemaHash($definition, conditionAsts: ['__config_overrides' => $overrides]));

    // structureHash is sensitive to path/component/nodeType and invariant to label changes and node order.
    $relabeled = [
        ['component' => 'number', 'name' => 'age', 'label' => 'Years'],
        ['component' => 'text', 'name' => 'full_name', 'label' => 'Legal Name'],
    ];
    $renamedPath = [
        ['component' => 'text', 'name' => 'display_name', 'label' => 'Full Name'],
        ['component' => 'number', 'name' => 'age', 'label' => 'Age'],
    ];
    $structureHash = SchemaHasher::hashStructure($definition);
    expect($structureHash)
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->toBe(SchemaHasher::hashStructure($relabeled))
        ->not->toBe(SchemaHasher::hashStructure($renamedPath));

    // SchemaSerializer emits schemaFormat: 1, schemaHash, structureHash, and contextRefreshEndpoint.
    $request = eclMakeRequest('GET', '/__edition-contract-simple');
    $form = EditionContractSimpleForm::make();
    $serializer = app(SchemaSerializer::class);
    $serialized = $serializer->serialize($form, $request);
    $hashes = $serializer->computeHashes($form, $request);

    expect($serialized['schemaFormat'])->toBe(1);
    expect($serialized['schemaHash'])
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->not->toStartWith('sha256:')
        ->toBe($hashes['schemaHash']);
    expect($serialized['structureHash'])
        ->toMatch('/\A[0-9a-f]{64}\z/')
        ->not->toStartWith('sha256:')
        ->toBe($hashes['structureHash']);
    expect($serialized['contextRefreshEndpoint'])
        ->toBe('/_form-builder/edition-contract-simple/context/refresh');
});

it('strips top-level _fb_* keys during submit without mutating AbstractForm::INTERNAL_KEYS', function (): void {
    expect(AbstractForm::INTERNAL_KEYS)->toBe([
        'contextToken',
        '_contextToken',
        '_action',
        '_method',
        '_token',
        'acknowledged_warnings',
    ]);

    foreach (AbstractForm::INTERNAL_KEYS as $key) {
        expect($key)->not->toStartWith('_fb_');
    }

    $getReq = eclMakeRequest('GET', '/__edition-contract-prefix-strip');
    $token = EditionContractPrefixStripForm::make()->toInertiaProps($getReq)['contextToken'];

    $submitReq = eclMakeRequest('POST', '/__edition-contract-prefix-strip', [
        'title' => 'Clean Title',
        '_fb_transport' => 'strip-me',
        '_fb_hp_token' => 'strip-me-too',
        '_fb_custom_flag' => '1',
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $token);

    $result = EditionContractPrefixStripForm::make()->submit($submitReq);

    expect($result)->toBe(['title' => 'Clean Title']);
    expect(EditionContractPrefixStripForm::$lastHandledPayload)->toBe(['title' => 'Clean Title']);
});

it('emits W_LEADING_UNDERSCORE_FIELD warnings and reserved_variable_namespace errors in FormLinter and rejects reserved FormConfig::computedVariable()', function (): void {
    $reservedPrefixes = ['context', 'user', 'index', 'submission', 'quiz', 'score'];

    expect(FormConfig::RESERVED_VARIABLE_PREFIXES)->toBe($reservedPrefixes);

    foreach ($reservedPrefixes as $prefix) {
        $config = FormConfig::fromDefaults('ecl-reserved');
        expect(static fn () => $config->computedVariable($prefix, '1'))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn () => $config->computedVariable('$'.strtoupper($prefix), '1'))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn () => $config->computedVariable("{$prefix}.child", '1'))
            ->toThrow(InvalidArgumentException::class);
    }

    // Leading underscore field & container warnings.
    $linter = new FormLinter;
    $warningReport = $linter->lint(EditionContractLintWarningForm::make(), 'edition-contract-lint-warning');
    $underscoreWarnings = array_values(array_filter(
        $warningReport['diagnostics'],
        static fn (array $d): bool => $d['rule'] === 'W_LEADING_UNDERSCORE_FIELD',
    ));

    expect($underscoreWarnings)->toHaveCount(2);
    expect($underscoreWarnings[0]['severity'])->toBe('warning');
    expect($underscoreWarnings[0]['path'])->toBe('_internal_group');
    expect($underscoreWarnings[1]['severity'])->toBe('warning');
    expect($underscoreWarnings[1]['path'])->toBe('_secret_field');

    // Inject reserved variable keys directly into FormConfig to exercise FormLinter defense-in-depth.
    $reservedForm = EditionContractSimpleForm::make();
    $config = $reservedForm->getConfig();
    $prop = new ReflectionProperty(FormConfig::class, 'computedVariables');
    $prop->setValue($config, [
        'context' => '1',
        'user' => '1',
        'index' => '1',
        'submission' => '1',
        'quiz' => '1',
        'score' => '1',
    ]);

    $reservedReport = $linter->lint($reservedForm, 'edition-contract-simple');
    $reservedErrors = array_values(array_filter(
        $reservedReport['diagnostics'],
        static fn (array $d): bool => $d['rule'] === 'reserved_variable_namespace' && $d['severity'] === 'error',
    ));

    expect($reservedReport['ok'])->toBeFalse();
    expect($reservedErrors)->toHaveCount(6);
    $reportedNamespaces = array_map(static fn (array $d): string => (string) ($d['meta']['namespace'] ?? ''), $reservedErrors);
    expect($reportedNamespaces)->toBe($reservedPrefixes);
});

it('enforces the hardened TenantContext::normalize() regex', function (): void {
    expect(TenantContext::normalize('tenant_1'))->toBe('tenant_1');
    expect(TenantContext::normalize('org-1:sub'))->toBe('org-1:sub');
    expect(TenantContext::normalize('A.b_c:1-2'))->toBe('A.b_c:1-2');
    expect(TenantContext::normalize(str_repeat('a', 64)))->toHaveLength(64);

    foreach (['_leading', 'org/1', 'a\\b', 'a..b', str_repeat('a', 65), '.dotstart', '-dashstart', 'has space'] as $invalid) {
        expect(static fn () => TenantContext::normalize($invalid))
            ->toThrow(InvalidTenantContextException::class);
    }
});

it('derives distinct 32-byte HKDF-SHA256 keys per info label, supports non-prod fallback, and enforces blind index key in production', function (): void {
    $masterKey = 'base64:'.base64_encode(str_repeat('k', 32));

    $blindIndex = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, $masterKey, 'production');
    $otpHmac = KeyDerivation::deriveKey(KeyDerivation::INFO_OTP_HMAC, $masterKey, 'production');
    $ipHash = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH, $masterKey, 'production');
    $signingChain = KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN, $masterKey, 'production');

    foreach ([$blindIndex, $otpHmac, $ipHash, $signingChain] as $derived) {
        expect(strlen($derived))->toBe(32);
    }

    expect(array_unique([$blindIndex, $otpHmac, $ipHash, $signingChain]))->toHaveCount(4);
    expect(KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, $masterKey, 'production'))->toBe($blindIndex);

    // Non-production allowlist ('local', 'testing') falls back to HKDF-derived APP_KEY when FORM_BUILDER_BLIND_INDEX_KEY is absent.
    config()->set('form-builder.security.blind_index_key', null);
    $fallbackKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, null, 'testing');
    expect(strlen($fallbackKey))->toBe(32);
    expect($fallbackKey)->not->toBe($blindIndex);

    // Leading/trailing whitespace on master key and app.key is trimmed before decoding.
    expect(KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, "  {$masterKey}  ", 'production'))
        ->toBe($blindIndex);
    $originalAppKey = config('app.key');
    if (is_string($originalAppKey) && trim($originalAppKey) !== '') {
        config()->set('app.key', "  {$originalAppKey}  ");
        try {
            expect(KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, null, 'testing'))
                ->toBe($fallbackKey);
        } finally {
            config()->set('app.key', $originalAppKey);
        }
    }

    // Any environment outside ['local', 'testing'] throws MissingBlindIndexKeyException when FORM_BUILDER_BLIND_INDEX_KEY is missing.
    foreach (['production', 'prod', 'staging', 'preprod', ''] as $env) {
        expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, null, $env))
            ->toThrow(MissingBlindIndexKeyException::class);
    }
    expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, '', 'prod'))
        ->toThrow(MissingBlindIndexKeyException::class);

    // Explicit blind_index_key shorter than 16 bytes is rejected.
    expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, 'too-short-key', 'testing'))
        ->toThrow(MissingBlindIndexKeyException::class);
    expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, 'base64:'.base64_encode('short'), 'production'))
        ->toThrow(MissingBlindIndexKeyException::class);

    // Empty info string rejected.
    expect(static fn () => KeyDerivation::deriveKey('', $masterKey, 'testing'))
        ->toThrow(InvalidArgumentException::class);
});

it('locks admin config default disabled and nested abilities shape across package and demo configs', function (): void {
    $expectedAbilities = [
        'inbox' => [
            'view' => 'form-builder.inbox.view',
            'transition' => 'form-builder.inbox.transition',
            'export' => 'form-builder.inbox.export',
            'manage' => 'form-builder.inbox.manage',
        ],
        'integrations' => [
            'view' => 'form-builder.integrations.view',
            'replay' => 'form-builder.integrations.replay',
            'manage' => 'form-builder.integrations.manage',
        ],
        'privacy' => [
            'view' => 'form-builder.privacy.view',
            'retention' => 'form-builder.privacy.retention',
            'dsr' => 'form-builder.privacy.dsr',
            'erase' => 'form-builder.privacy.erase',
            'export_sensitive' => 'form-builder.privacy.export-sensitive',
            'holds' => 'form-builder.privacy.holds',
            'audit' => 'form-builder.privacy.audit',
        ],
        'analytics' => [
            'view' => 'form-builder.analytics.view',
            'export' => 'form-builder.analytics.export',
        ],
    ];

    expect(config('form-builder.admin.enabled'))->toBeFalse();
    expect(config('form-builder.admin.abilities'))->toBe($expectedAbilities);

    $demoConfig = require __DIR__.'/../../demo/config/form-builder.php';
    expect($demoConfig['security'])->toHaveKeys(['refresh_grace_minutes', 'allow_legacy_query_token_on_submit', 'blind_index_key']);
    expect($demoConfig['security']['rate_limits'])->toHaveKeys(['context-refresh', 'admin']);
    expect($demoConfig['admin']['enabled'])->toBeFalse();
    expect($demoConfig['admin']['abilities'])->toBe($expectedAbilities);
});

it('checks every ancestor directory for symlinks in SchemaSnapshotAssertion even when subdirectories exist', function (): void {
    $baseDir = sys_get_temp_dir().'/fb-snap-symlink-'.uniqid('', true);
    $realTarget = $baseDir.'/real-target';
    $linkDir = $baseDir.'/link-dir';
    $nestedExisting = $linkDir.'/existing-subdir';
    mkdir($realTarget.'/existing-subdir', 0755, true);

    try {
        if (! @symlink($realTarget, $linkDir)) {
            $this->markTestSkipped('OS does not permit creating directory symlinks.');
        }

        expect(static fn () => SchemaSnapshotAssertion::assertMatches(
            ['ok' => true],
            $nestedExisting.'/snap.json',
            update: true,
        ))->toThrow(RuntimeException::class, 'symlink');
    } finally {
        if (is_link($linkDir)) {
            if (! @unlink($linkDir)) {
                @rmdir($linkDir);
            }
        }
        @rmdir($realTarget.'/existing-subdir');
        @rmdir($realTarget);
        @rmdir($baseDir);
    }
});

it('locks all 22 PiiCategory enum cases including the original 12 and HasPrivacy fluent API on AbstractField', function (): void {
    $expectedOriginal = [
        'name',
        'email',
        'phone',
        'postal_address',
        'precise_location',
        'government_id',
        'financial',
        'health',
        'biometric',
        'credential',
        'free_text',
        'other',
    ];

    $expectedAll = [
        ...$expectedOriginal,
        'online_identifier',
        'demographic',
        'date_of_birth',
        'criminal_record',
        'genetic',
        'racial_ethnic_origin',
        'political_opinion',
        'religious_belief',
        'trade_union',
        'sex_life_orientation',
    ];

    $cases = PiiCategory::cases();
    $values = array_map(static fn (PiiCategory $case): string => $case->value, $cases);
    expect($cases)->toHaveCount(22);
    expect($values)->toBe($expectedAll);
    foreach ($expectedOriginal as $original) {
        expect($values)->toContain($original);
    }
    expect(PiiCategory::Credential->value)->toBe('credential');
    expect(PiiCategory::PostalAddress->value)->toBe('postal_address');
    expect(PiiCategory::PreciseLocation->value)->toBe('precise_location');

    $field = TextInput::make('home_address');
    expect($field->getPiiCategory())->toBeNull();
    expect($field->isSubjectIdentifier())->toBeFalse();

    $field->pii(PiiCategory::PostalAddress)->subjectIdentifier();
    expect($field->getPiiCategory())->toBe(PiiCategory::PostalAddress);
    expect($field->isSubjectIdentifier())->toBeTrue();

    $field->pii('precise_location')->subjectIdentifier(false);
    expect($field->getPiiCategory())->toBe(PiiCategory::PreciseLocation);
    expect($field->isSubjectIdentifier())->toBeFalse();
});

it('invokes NormalizesWireValue in FormValidator across top-level, group, repeater, and block fields', function (): void {
    $form = EditionContractFormulaNormForm::make();
    $validator = app(FormValidator::class);

    $result = $validator->validate(
        nodes: $form->resolvedSchema(),
        data: [
            'code' => '  ab-12  ',
            'meta' => ['tag' => '  vip  '],
            'items' => [
                ['sku' => '  sku-1 '],
            ],
            'blocks' => [
                [
                    'type' => 'note',
                    'data' => ['heading' => '  hello  '],
                ],
            ],
        ],
        formId: $form->id(),
        computedVariables: $form->getConfig()->getComputedVariables(),
        isSubmit: true,
    );

    expect($result['valid'])->toBeTrue();
    expect($result['data']['code'])->toBe('AB-12');
    expect($result['data']['meta']['tag'])->toBe('VIP');
    expect($result['data']['items'][0]['sku'])->toBe('SKU-1');
    expect($result['data']['blocks'][0]['data']['heading'])->toBe('HELLO');
    expect(EditionContractNormalizingField::$seenRawValues)->toContain('  ab-12  ', '  vip  ', '  sku-1 ', '  hello  ');
});

it('rejects non-alpha and leading-underscore field names in DatabaseSchemaDriver::save()', function (): void {
    $driver = eclSchemaDriver();

    $invalidDefinitions = [
        [['component' => 'text', 'name' => '_leading', 'label' => 'Bad']],
        [['component' => 'text', 'name' => '1numeric', 'label' => 'Bad']],
        [['component' => 'text', 'name' => '-hyphen', 'label' => 'Bad']],
        [[
            'component' => 'section',
            'name' => 'outer',
            'label' => 'Outer',
            'children' => [
                ['component' => 'text', 'name' => '_nested_bad', 'label' => 'Nested Bad'],
            ],
        ]],
        [[
            'component' => 'repeater',
            'name' => 'rows',
            'label' => 'Rows',
            'children' => [
                ['component' => 'text', 'name' => 'ok_child', 'label' => 'OK'],
            ],
            'pivotSchema' => [
                ['component' => 'text', 'name' => '9pivot', 'label' => 'Bad Pivot'],
            ],
        ]],
        [[
            'component' => 'block_builder',
            'name' => 'content',
            'label' => 'Content',
            'blocks' => [
                [
                    'type' => 'callout',
                    'label' => 'Callout',
                    'schema' => [
                        ['component' => 'text', 'name' => '_block_bad', 'label' => 'Bad Block Field'],
                    ],
                ],
            ],
        ]],
    ];

    foreach ($invalidDefinitions as $definition) {
        expect(static fn () => $driver->save('ecl-bad-names', $definition, version: 1))
            ->toThrow(InvalidSchemaDefinitionException::class);
    }

    $valid = $driver->save('ecl-good-names', [
        ['component' => 'text', 'name' => 'valid_Field-1', 'label' => 'Valid'],
    ], version: 1);
    expect($valid['form_key'])->toBe('ecl-good-names');
});

it('gates legacy GET query-param context token fallback off by default and allows opt-in', function (): void {
    expect(config('form-builder.security.allow_legacy_query_token_on_submit'))->toBeFalse();

    EditionContractSimpleForm::$endpointMethod = 'GET';

    $baseReq = eclMakeRequest('GET', '/__edition-contract-simple');
    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: EditionContractSimpleForm::class,
        formId: 'edition-contract-simple',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: ContextSigner::resolveOwnerKey($baseReq),
        idempotencyKey: 'idem-legacy-get-1',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: now()->getTimestamp(),
        expiresAt: now()->addMinutes(30)->getTimestamp(),
    ));

    // Default (false): query param token rejected.
    $deniedReq = eclMakeRequest('GET', '/__edition-contract-simple', [
        'contextToken' => $token,
        'title' => 'Legacy Query',
    ]);
    expect(static fn () => EditionContractSimpleForm::make()->submit($deniedReq))
        ->toThrow(InvalidContextTokenException::class);

    // Also verify _contextToken query param is rejected when false.
    $deniedAltReq = eclMakeRequest('GET', '/__edition-contract-simple', [
        '_contextToken' => $token,
        'title' => 'Legacy Query Alt',
    ]);
    expect(static fn () => EditionContractSimpleForm::make()->submit($deniedAltReq))
        ->toThrow(InvalidContextTokenException::class);

    // Opt-in (true): query param token accepted.
    config()->set('form-builder.security.allow_legacy_query_token_on_submit', true);

    $allowedReq = eclMakeRequest('GET', '/__edition-contract-simple', [
        'contextToken' => $token,
        'title' => 'Legacy Allowed',
    ]);
    $result = EditionContractSimpleForm::make()->submit($allowedReq);
    expect($result)->toBe(['title' => 'Legacy Allowed']);
    expect(EditionContractSimpleForm::$lastHandledPayload)->toBe(['title' => 'Legacy Allowed']);
});

it('prevents oneOf bare-sentinel overlap in JsonSchemaExporter::wrapWithAllowOther()', function (): void {
    $schema = app(JsonSchemaExporter::class)->exportJsonSchema(EditionContractAllowOtherForm::make());
    $props = $schema['properties'];

    // Remote and custom option fields lack an enum allowlist, so oneOf[0] must exclude the bare sentinel.
    expect($props['remote_select']['oneOf'][0])->toBe([
        'type' => ['string', 'integer'],
        'not' => ['const' => 'remote_other'],
    ]);
    expect($props['remote_multi']['items']['oneOf'][0])->toBe([
        'type' => ['string', 'integer'],
        'not' => ['const' => '__other__'],
    ]);
    expect($props['custom_combo']['oneOf'][0])->toBe([
        'type' => 'string',
        'not' => ['const' => 'combo_other'],
    ]);
    expect($props['custom_combo_multi']['items']['oneOf'][0])->toBe([
        'type' => ['string', 'integer'],
        'not' => ['const' => '__other__'],
    ]);

    // Static option fields whose enum does not strictly contain the sentinel stay clean.
    expect($props['static_clean']['oneOf'][0])->toBe([
        'type' => 'string',
        'enum' => ['a', 'b'],
    ]);
    expect($props['static_clean']['oneOf'][0])->not->toHaveKey('not');
    expect($props['static_int_string_sentinel']['oneOf'][0])->toBe([
        'type' => 'integer',
        'enum' => [1, 2],
    ]);
    expect($props['static_int_string_sentinel']['oneOf'][0])->not->toHaveKey('not');

    // Static option fields whose enum strictly contains the sentinel exclude it from oneOf[0].
    expect($props['static_with_sentinel']['oneOf'][0])->toBe([
        'type' => 'string',
        'enum' => ['a', 'custom_other'],
        'not' => ['const' => 'custom_other'],
    ]);
    expect($props['static_multi_with_sentinel']['items']['oneOf'][0])->toBe([
        'type' => 'string',
        'enum' => ['s1', '__other__'],
        'not' => ['const' => '__other__'],
    ]);
});
