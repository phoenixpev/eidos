<?php

declare(strict_types=1);

use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Exceptions\InvalidInboxProjectionException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Submissions\RandomReferenceGenerator;
use Eidos\Forms\Submissions\ReferenceContext;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Support\FieldEncryption;

final class E01IndexerSampleForm extends AbstractForm
{
    public function id(): string
    {
        return 'e01-indexer-sample';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/test/e01-indexer-sample', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('subject')
                ->label('Subject')
                ->inboxColumn(label: 'Subject', order: 2)
                ->searchableInInbox(),
            Group::make('requester')
                ->prefix('requester')
                ->schema([
                    TextInput::make('name')
                        ->label('Requester Name')
                        ->inboxColumn(label: 'Requester', order: 1)
                        ->searchableInInbox(),
                    TextInput::make('email')
                        ->label('Email')
                        ->email()
                        ->filterableInInbox(),
                ]),
            TextInput::make('internal_note')
                ->canSee(static fn (): bool => false)
                ->filterableInInbox(),
            TextInput::make('ip_address'),
            TextInput::make('unprojected_secret'),
            PasswordInput::make('password'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('generates Crockford Base32 references with valid format and excludes ambiguous characters', function (): void {
    $generator = new RandomReferenceGenerator;
    $reference = $generator->generate(new ReferenceContext(
        formKey: 'support-ticket',
        tenantId: 'tenant-a',
        prefix: 'REQ',
        attempt: 0,
    ));

    expect($reference)
        ->toMatch('/\AREQ-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}\z/')
        ->and(strlen($reference))->toBe(13);

    $randomSuffix = substr($reference, 4);
    expect($randomSuffix)->not->toMatch('/[ILOU]/');
});

it('normalizes prefixes and caps generated references at 32 characters', function (string $rawPrefix, string $expectedPrefix): void {
    $generator = new RandomReferenceGenerator;
    $reference = $generator->generate(new ReferenceContext(
        formKey: 'prefix-test',
        tenantId: null,
        prefix: $rawPrefix,
        attempt: 0,
    ));

    expect(strlen($reference))->toBeLessThanOrEqual(32)
        ->and($reference)->toMatch('/\A'.preg_quote($expectedPrefix, '/').'-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}\z/');
})->with([
    'lowercase trimmed' => ['  req  ', 'REQ'],
    'punctuation stripped' => ['  ac/me#2026!  ', 'ACME2026'],
    'empty falls back to FB' => ['', 'FB'],
    'whitespace falls back to FB' => ['   ', 'FB'],
    'symbols only falls back to FB' => ['///###', 'FB'],
    'preserves hyphen and underscore' => ['ab_cd-1', 'AB_CD-1'],
    'caps prefix at 22 chars so total is 32' => [str_repeat('A', 45), str_repeat('A', 22)],
]);

it('generates unique references across a large sample', function (): void {
    $generator = new RandomReferenceGenerator;
    $context = new ReferenceContext(
        formKey: 'uniqueness-test',
        tenantId: 'tenant-a',
        prefix: 'UNQ',
        attempt: 0,
    );

    $references = [];
    for ($i = 0; $i < 500; $i++) {
        $reference = $generator->generate($context);
        expect(strlen($reference))->toBeLessThanOrEqual(32);
        $references[] = $reference;
    }

    expect(count(array_unique($references)))->toBe(500);
});

it('rejects non-projectable fields in SubmissionIndexer::assertProjectable()', function (Closure $fieldFactory, string $expectedReason): void {
    $field = $fieldFactory();

    expect(static fn () => SubmissionIndexer::assertProjectable($field))
        ->toThrow(InvalidInboxProjectionException::class, $expectedReason);
})->with([
    'encrypted field' => [
        static fn (): TextInput => TextInput::make('token')->encrypted(),
        'encrypted',
    ],
    'redacted field' => [
        static fn (): TextInput => TextInput::make('secret')->redacted(),
        'redacted',
    ],
    'sensitive field' => [
        static fn (): TextInput => TextInput::make('pin')->sensitive(),
        'sensitive',
    ],
    'password input' => [
        static fn (): PasswordInput => PasswordInput::make('password'),
        'cannot be projected',
    ],
    'file upload' => [
        static fn (): FileUpload => FileUpload::make('document'),
        'file upload',
    ],
    'image upload' => [
        static fn (): ImageUpload => ImageUpload::make('avatar'),
        'file upload',
    ],
    'health PII category' => [
        static fn (): TextInput => TextInput::make('diagnosis')->pii(PiiCategory::Health),
        PiiCategory::Health->value,
    ],
    'financial PII category' => [
        static fn (): TextInput => TextInput::make('iban')->pii(PiiCategory::Financial),
        PiiCategory::Financial->value,
    ],
    'government ID PII category' => [
        static fn (): TextInput => TextInput::make('ssn')->pii(PiiCategory::GovernmentId),
        PiiCategory::GovernmentId->value,
    ],
]);

it('rejects non-literal-true canSee for searchableInInbox() while allowing allowed PII and plain fields', function (): void {
    $closureField = TextInput::make('restricted_note')->canSee(static fn (): bool => true);
    $falseField = TextInput::make('hidden_note')->canSee(false);

    expect(static fn () => SubmissionIndexer::assertProjectable($closureField, requireLiteralTrueCanSee: true))
        ->toThrow(InvalidInboxProjectionException::class, 'searchableInInbox()');

    expect(static fn () => SubmissionIndexer::assertProjectable($falseField, requireLiteralTrueCanSee: true))
        ->toThrow(InvalidInboxProjectionException::class, 'searchableInInbox()');

    expect(static fn () => TextInput::make('late_closure')->searchableInInbox()->canSee(static fn (): bool => true))
        ->not->toThrow(InvalidInboxProjectionException::class);

    $lateClosureField = TextInput::make('late_closure')->searchableInInbox()->canSee(static fn (): bool => true);
    expect(static fn () => (new SubmissionIndexer)->buildIndex([$lateClosureField], ['late_closure' => 'secret']))
        ->toThrow(InvalidInboxProjectionException::class, 'searchableInInbox()');

    // Non-searchable filterable fields may carry a closure canSee policy (enforced at query time via authorizeFor()).
    $filterableRestricted = TextInput::make('admin_flag')->canSee(static fn (): bool => false)->filterableInInbox();
    expect($filterableRestricted->isFilterableInInbox())->toBeTrue();

    // Non-forbidden PII categories and literal canSee(true) remain projectable.
    expect(static function (): void {
        SubmissionIndexer::assertProjectable(TextInput::make('full_name')->pii(PiiCategory::Name), requireLiteralTrueCanSee: true);
        SubmissionIndexer::assertProjectable(TextInput::make('contact_email')->pii(PiiCategory::Email), requireLiteralTrueCanSee: true);
        SubmissionIndexer::assertProjectable(TextInput::make('phone')->pii(PiiCategory::Phone), requireLiteralTrueCanSee: true);
    })->not->toThrow(InvalidInboxProjectionException::class);
});

it('rejects searchableInInbox() nested inside a container with non-literal-true canSee', function (): void {
    $container = Group::make('restricted')
        ->canSee(static fn (): bool => false)
        ->schema([
            TextInput::make('classified_note')->searchableInInbox(),
        ]);

    expect(static fn () => (new SubmissionIndexer)->buildIndex([$container], ['classified_note' => 'top-secret']))
        ->toThrow(InvalidInboxProjectionException::class, 'searchableInInbox()');
});

it('enforces HasInboxPresentation guards and clears column metadata when filterableInInbox is disabled', function (): void {
    expect(static fn () => TextInput::make('secret')->encrypted()->filterableInInbox())
        ->toThrow(InvalidInboxProjectionException::class);

    expect(static fn () => TextInput::make('secret')->canSee(static fn (): bool => true)->searchableInInbox())
        ->toThrow(InvalidInboxProjectionException::class);

    $field = TextInput::make('title')->inboxColumn(label: 'Request Title', order: 5);
    expect($field->isInboxColumn())->toBeTrue()
        ->and($field->isFilterableInInbox())->toBeTrue()
        ->and($field->getInboxColumnLabel())->toBe('Request Title')
        ->and($field->getInboxColumnOrder())->toBe(5);

    $field->filterableInInbox(false);
    expect($field->isInboxColumn())->toBeFalse()
        ->and($field->isFilterableInInbox())->toBeFalse()
        ->and($field->getInboxColumnLabel())->toBeNull()
        ->and($field->getInboxColumnOrder())->toBe(0);
});

it('rejects encrypted envelope values passed into SubmissionIndexer::buildIndex()', function (): void {
    $field = TextInput::make('summary')->filterableInInbox()->searchableInInbox();

    expect(static fn () => (new SubmissionIndexer)->buildIndex(
        [$field],
        ['summary' => [FieldEncryption::MARKER_KEY => 'ciphertext-blob']],
    ))->toThrow(InvalidInboxProjectionException::class, 'encrypted envelope');
});

it('builds ordered metadata, excludes unprojected values and raw IPs, and truncates search_text to max_length', function (): void {
    config()->set('form-builder.submissions.search.max_length', 24);

    $form = new E01IndexerSampleForm;
    $indexer = new SubmissionIndexer;

    $indexed = $indexer->index($form, [
        'subject' => "  Alpha   beta\n\tgamma   delta  ",
        'requester' => [
            'name' => 'Élodie',
            'email' => 'elodie@example.test',
        ],
        'internal_note' => 'admin-only',
        'ip_address' => '203.0.113.99',
        'unprojected_secret' => 'do-not-index-me',
        'password' => 'hunter2',
    ]);

    expect($indexed['filterablePaths'])->toBe([
        'subject',
        'requester.name',
        'requester.email',
        'internal_note',
    ])
        ->and($indexed['searchablePaths'])->toBe([
            'subject',
            'requester.name',
        ])
        ->and($indexed['inboxColumns'])->toBe([
            ['path' => 'requester.name', 'label' => 'Requester', 'order' => 1],
            ['path' => 'subject', 'label' => 'Subject', 'order' => 2],
        ])
        ->and($indexed['indexData'])->toBe([
            'subject' => "  Alpha   beta\n\tgamma   delta  ",
            'requester.name' => 'Élodie',
            'requester.email' => 'elodie@example.test',
            'internal_note' => 'admin-only',
        ])
        ->and($indexed['indexData'])->not->toHaveKey('ip_address')
        ->and($indexed['indexData'])->not->toHaveKey('unprojected_secret')
        ->and($indexed['indexData'])->not->toHaveKey('password')
        ->and($indexed['searchText'])->toBe('Alpha beta gamma delta É')
        ->and(mb_strlen($indexed['searchText'], 'UTF-8'))->toBe(24)
        ->and($indexed['searchText'])->not->toContain('203.0.113.99')
        ->and($indexed['searchText'])->not->toContain('do-not-index-me')
        ->and($indexed['searchText'])->not->toContain('hunter2');

    // Explicit maxSearchLength overrides config.
    $truncated = $indexer->buildIndex(
        [TextInput::make('body')->searchableInInbox()],
        ['body' => 'one   two   three   four'],
        maxSearchLength: 10,
    );

    expect($truncated)->toBe([
        'index_data' => null,
        'search_text' => 'one two th',
    ]);

    // Explicit null projected values stay in index_data with null while yielding null search_text.
    $nullProjected = $indexer->buildIndex(
        [
            TextInput::make('title')->filterableInInbox()->searchableInInbox(),
            TextInput::make('ip_address'),
        ],
        [
            'title' => null,
            'ip_address' => '198.51.100.7',
        ],
    );

    expect($nullProjected)->toBe([
        'index_data' => ['title' => null],
        'search_text' => null,
    ]);

    // Missing projected keys are omitted, yielding null index_data and null search_text.
    $missingProjected = $indexer->buildIndex(
        [
            TextInput::make('title')->filterableInInbox()->searchableInInbox(),
            TextInput::make('ip_address'),
        ],
        [
            'ip_address' => '198.51.100.7',
        ],
    );

    expect($missingProjected)->toBe([
        'index_data' => null,
        'search_text' => null,
    ]);
});
