<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\HasColor;
use Eidos\Forms\Contracts\HasDescription;
use Eidos\Forms\Contracts\HasIcon;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\EloquentOptionProvider;
use Eidos\Forms\DataProviders\EnumOptionProvider;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\CacheAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\DatabaseAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\NullAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\PassthroughClientAutosaveDriver;
use Eidos\Forms\Drivers\Draft\CacheDraftDriver;
use Eidos\Forms\Drivers\Draft\DatabaseDraftDriver;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\NullDraftDriver;
use Eidos\Forms\Drivers\Draft\SessionDraftDriver;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Controllers\OptionsController;
use Eidos\Forms\Tests\Fixtures\Models\Tag;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;

enum DrvOptRichEnum: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Published = 'published';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Draft Copy',
            self::InReview => 'Under Review',
            self::Published => 'Live Published',
        };
    }

    public function getDescription(): ?string
    {
        return match ($this) {
            self::Draft => 'Editable work in progress',
            self::InReview => 'Waiting for moderator approval',
            self::Published => 'Visible to everyone',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::Draft => 'pencil',
            self::InReview => 'clock',
            self::Published => 'check-circle',
        };
    }

    public function getColor(): ?string
    {
        return match ($this) {
            self::Draft => 'slate',
            self::InReview => 'amber',
            self::Published => 'emerald',
        };
    }
}

enum DrvOptPlainEnum: string
{
    case FirstOption = 'first_opt';
    case SecondChoice = 'second_choice';
}

enum DrvOptIntEnum: int
{
    case Low = 1;
    case Medium = 2;
    case High = 3;
}

enum DrvOptUnitEnum
{
    case OnlyCase;
}

final class DrvOptSpyProvider implements OptionProviderContract
{
    public static ?OptionQuery $lastQuery = null;

    public static ?OptionContext $lastSearchContext = null;

    public static ?OptionContext $lastResolveContext = null;

    /** @var list<array<int, int|string>> */
    public static array $validateCalls = [];

    /** @var list<int|string> */
    public static array $acceptedValues = ['valid_a', 'valid_b'];

    public static function reset(): void
    {
        self::$lastQuery = null;
        self::$lastSearchContext = null;
        self::$lastResolveContext = null;
        self::$validateCalls = [];
        self::$acceptedValues = ['valid_a', 'valid_b'];
    }

    public function search(OptionQuery $query): OptionCollection
    {
        self::$lastQuery = $query;
        self::$lastSearchContext = $query->context;

        return new OptionCollection(
            items: [
                OptionItem::make('valid_a', 'Valid A', icon: 'star', color: 'emerald'),
                OptionItem::make('valid_b', 'Valid B'),
            ],
            currentPage: $query->page,
            perPage: $query->perPage,
            hasMore: false,
            total: 2,
        );
    }

    /**
     * @param  array<int, int|string>  $values
     * @return list<OptionItem>
     */
    public function resolveSelected(array $values, OptionContext $context): array
    {
        self::$lastResolveContext = $context;

        return array_map(
            static fn (int|string $value): OptionItem => OptionItem::make($value, "Label {$value}"),
            array_values($values),
        );
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        self::$validateCalls[] = array_values($values);

        foreach ($values as $value) {
            if (! in_array($value, self::$acceptedValues, true)) {
                return false;
            }
        }

        return true;
    }
}

final class DrvOptNotAProvider {}

final class DrvOptLocaleForm extends AbstractForm
{
    public function id(): string
    {
        return 'drv-opt-locale-form';
    }

    public function schema(): array
    {
        return [
            Select::make('item')->label('Item')->remoteOptions(DrvOptSpyProvider::class),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DrvOptSnapshotForm extends AbstractForm
{
    public function id(): string
    {
        return 'drv-opt-snapshot-form';
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            Select::make('plan')
                ->label('Plan')
                ->options([
                    OptionItem::make('free', 'Free'),
                    OptionItem::make('pro', 'Pro', icon: 'bolt', color: 'violet'),
                ])
                ->allowOther(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function drvOptRequestFor(TestUser $user): Request
{
    $request = Request::create('/drv-opt', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_drv_opt_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

function drvOptDeleteDir(string $dir): void
{
    if (! is_dir($dir) && ! is_link($dir)) {
        return;
    }

    if (is_link($dir)) {
        @unlink($dir);

        return;
    }

    $entries = scandir($dir);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                drvOptDeleteDir($path);
            }
        }
    }

    @rmdir($dir);
}

beforeEach(function (): void {
    DrvOptSpyProvider::reset();
    Cache::store('array')->flush();
});

it('isolates deleteForOwner strictly by ownerKey and tenantId across all four built-in draft drivers', function (string $driverName): void {
    $session = new Store('test', new ArraySessionHandler(120), 'sess_draft_delete_owner');
    $session->start();

    $driver = match ($driverName) {
        'database' => new DatabaseDraftDriver(DB::connection(), 'form_drafts', 30, $this->app),
        'cache' => new CacheDraftDriver(Cache::store('array'), 30, $this->app),
        'session' => new SessionDraftDriver($session, 30, $this->app),
        'null' => new NullDraftDriver,
    };

    $tenantAForm1 = new DraftKey('form-alpha', 'user:1', null, 'tenant-a');
    $tenantAForm2 = new DraftKey('form-beta', 'user:1', 42, 'tenant-a');
    $tenantBForm1 = new DraftKey('form-alpha', 'user:1', null, 'tenant-b');
    $nullTenantForm1 = new DraftKey('form-alpha', 'user:1', null, null);
    $tenantAOtherOwner = new DraftKey('form-alpha', 'user:2', null, 'tenant-a');

    $driver->save($tenantAForm1, new DraftPayload(['v' => 'a1']));
    $driver->save($tenantAForm2, new DraftPayload(['v' => 'a2']));
    $driver->save($tenantBForm1, new DraftPayload(['v' => 'b1']));
    $driver->save($nullTenantForm1, new DraftPayload(['v' => 'n1']));
    $driver->save($tenantAOtherOwner, new DraftPayload(['v' => 'a-other']));

    if ($driverName === 'null') {
        expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(0);
        expect($driver->deleteForOwner('user:1', null))->toBe(0);

        return;
    }

    // Deleting null tenant never touches tenant-a or tenant-b or other owner.
    expect($driver->deleteForOwner('user:1', null))->toBe(1);
    expect($driver->deleteForOwner('user:1', null))->toBe(0);
    expect($driver->find($nullTenantForm1))->toBeNull();
    expect($driver->find($tenantAForm1))->not->toBeNull();
    expect($driver->find($tenantAForm2))->not->toBeNull();
    expect($driver->find($tenantBForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();

    // Deleting tenant-a never touches tenant-b or user:2 on tenant-a.
    expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(2);
    expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(0);
    expect($driver->find($tenantAForm1))->toBeNull();
    expect($driver->find($tenantAForm2))->toBeNull();
    expect($driver->find($tenantBForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();

    // Re-seed null tenant and confirm deleting tenant-b never touches null tenant.
    $driver->save($nullTenantForm1, new DraftPayload(['v' => 'n2']));
    expect($driver->deleteForOwner('user:1', 'tenant-b'))->toBe(1);
    expect($driver->find($tenantBForm1))->toBeNull();
    expect($driver->find($nullTenantForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();
    expect($driver->deleteForOwner('missing-owner', 'tenant-a'))->toBe(0);
})->with([
    'database' => ['database'],
    'cache' => ['cache'],
    'session' => ['session'],
    'null' => ['null'],
]);

it('isolates deleteForOwner strictly by ownerKey and tenantId across all four built-in autosave drivers', function (string $driverName): void {
    $driver = match ($driverName) {
        'database' => new DatabaseAutosaveDriver(DB::connection(), 'form_autosaves', 72, $this->app),
        'cache' => new CacheAutosaveDriver(Cache::store('array'), 72, $this->app),
        'null' => new NullAutosaveDriver,
        'passthrough' => new PassthroughClientAutosaveDriver('local_storage'),
    };

    $tenantAForm1 = new AutosaveKey('form-alpha', 'user:1', null, 'tenant-a');
    $tenantAForm2 = new AutosaveKey('form-beta', 'user:1', 42, 'tenant-a');
    $tenantBForm1 = new AutosaveKey('form-alpha', 'user:1', null, 'tenant-b');
    $nullTenantForm1 = new AutosaveKey('form-alpha', 'user:1', null, null);
    $tenantAOtherOwner = new AutosaveKey('form-alpha', 'user:2', null, 'tenant-a');

    $driver->save($tenantAForm1, new AutosavePayload(['v' => 'a1']));
    $driver->save($tenantAForm2, new AutosavePayload(['v' => 'a2']));
    $driver->save($tenantBForm1, new AutosavePayload(['v' => 'b1']));
    $driver->save($nullTenantForm1, new AutosavePayload(['v' => 'n1']));
    $driver->save($tenantAOtherOwner, new AutosavePayload(['v' => 'a-other']));

    if ($driverName === 'null' || $driverName === 'passthrough') {
        expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(0);
        expect($driver->deleteForOwner('user:1', null))->toBe(0);

        return;
    }

    // Deleting null tenant never touches tenant-a, tenant-b, or other owner.
    expect($driver->deleteForOwner('user:1', null))->toBe(1);
    expect($driver->deleteForOwner('user:1', null))->toBe(0);
    expect($driver->find($nullTenantForm1))->toBeNull();
    expect($driver->find($tenantAForm1))->not->toBeNull();
    expect($driver->find($tenantAForm2))->not->toBeNull();
    expect($driver->find($tenantBForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();

    // Deleting tenant-a never touches tenant-b or user:2 on tenant-a.
    expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(2);
    expect($driver->deleteForOwner('user:1', 'tenant-a'))->toBe(0);
    expect($driver->find($tenantAForm1))->toBeNull();
    expect($driver->find($tenantAForm2))->toBeNull();
    expect($driver->find($tenantBForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();

    // Re-seed null tenant and confirm deleting tenant-b never touches null tenant.
    $driver->save($nullTenantForm1, new AutosavePayload(['v' => 'n2']));
    expect($driver->deleteForOwner('user:1', 'tenant-b'))->toBe(1);
    expect($driver->find($tenantBForm1))->toBeNull();
    expect($driver->find($nullTenantForm1))->not->toBeNull();
    expect($driver->find($tenantAOtherOwner))->not->toBeNull();
    expect($driver->deleteForOwner('missing-owner', 'tenant-a'))->toBe(0);
})->with([
    'database' => ['database'],
    'cache' => ['cache'],
    'null' => ['null'],
    'passthrough' => ['passthrough'],
]);

it('supports EnumOptionProvider contracts, headline fallback, search, pagination, and int-backed enum matching', function (): void {
    $rich = new EnumOptionProvider(DrvOptRichEnum::class);
    $page1 = $rich->search(new OptionQuery(page: 1, perPage: 2));

    expect($page1->currentPage)->toBe(1);
    expect($page1->perPage)->toBe(2);
    expect($page1->hasMore)->toBeTrue();
    expect($page1->total)->toBe(3);
    expect($page1->items)->toHaveCount(2);
    expect($page1->items[0]->toArray())->toBe([
        'value' => 'draft',
        'label' => 'Draft Copy',
        'description' => 'Editable work in progress',
        'icon' => 'pencil',
        'color' => 'slate',
    ]);

    $page2 = $rich->search(new OptionQuery(page: 2, perPage: 2));
    expect($page2->hasMore)->toBeFalse();
    expect($page2->items)->toHaveCount(1);
    expect($page2->items[0]->value)->toBe('published');

    $beyondEnd = $rich->search(new OptionQuery(page: 99, perPage: 2));
    expect($beyondEnd->items)->toBe([]);
    expect($beyondEnd->hasMore)->toBeFalse();
    expect($beyondEnd->total)->toBe(3);

    // Case-insensitive search matches label, description, and value.
    expect($rich->search(new OptionQuery(search: 'UNDER REVIEW'))->items[0]->value)->toBe('in_review');
    expect($rich->search(new OptionQuery(search: 'MODERATOR'))->items[0]->value)->toBe('in_review');
    expect($rich->search(new OptionQuery(search: 'IN_REVIEW'))->items[0]->value)->toBe('in_review');
    expect($rich->search(new OptionQuery(search: 'no-match-xyz'))->items)->toBe([]);

    // Plain enum falls back to headline label and omits icon/color/description.
    $plain = new EnumOptionProvider(DrvOptPlainEnum::class);
    $plainItems = $plain->search(new OptionQuery)->toArray()['data'];
    expect($plainItems)->toBe([
        ['value' => 'first_opt', 'label' => 'First Option'],
        ['value' => 'second_choice', 'label' => 'Second Choice'],
    ]);

    // Int-backed enum handles exact ints and canonical numeric strings, rejecting non-canonical input.
    $intProvider = new EnumOptionProvider(DrvOptIntEnum::class);
    $ctx = new OptionContext;
    $resolved = $intProvider->resolveSelected([2, '3', 2, '02', '3abc', 99], $ctx);
    expect(array_map(static fn (OptionItem $item): string|int => $item->value, $resolved))->toBe([2, 3]);
    expect($intProvider->validateValues([1, '2', 3], $ctx))->toBeTrue();
    expect($intProvider->validateValues(['02'], $ctx))->toBeFalse();
    expect($intProvider->validateValues(['2abc'], $ctx))->toBeFalse();
    expect($intProvider->validateValues([99], $ctx))->toBeFalse();

    expect(static fn () => new EnumOptionProvider(DrvOptUnitEnum::class))->toThrow(InvalidArgumentException::class);
    /** @phpstan-ignore argument.type */
    expect(static fn () => new EnumOptionProvider(stdClass::class))->toThrow(InvalidArgumentException::class);
});

it('validates column allowlists, parameterizes search, preserves scope callbacks, paginates, and matches exact values in EloquentOptionProvider', function (): void {
    // Column allowlist and model validation.
    expect(static fn () => new EloquentOptionProvider(Tag::class, 'name; DROP TABLE tags'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => new EloquentOptionProvider(Tag::class, 'name', 'id) OR 1=1--'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => new EloquentOptionProvider(Tag::class, 'name', 'id', ['a.b.c']))->toThrow(InvalidArgumentException::class);
    expect(static fn () => new EloquentOptionProvider(Tag::class, 'name', 'id', [], 'slug; --'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => new EloquentOptionProvider(Model::class, 'name'))->toThrow(InvalidArgumentException::class);
    /** @phpstan-ignore argument.type */
    expect(static fn () => new EloquentOptionProvider(stdClass::class, 'name'))->toThrow(InvalidArgumentException::class);

    $pubAlpha = Tag::query()->create(['name' => 'Alpha Public', 'slug' => 'pub-alpha']);
    $pubPercent = Tag::query()->create(['name' => '100% Wild', 'slug' => 'pub-percent']);
    $pubZeta = Tag::query()->create(['name' => 'Zeta Public', 'slug' => 'pub-zeta']);
    $secretTag = Tag::query()->create(['name' => 'Alpha Secret', 'slug' => 'priv-secret']);

    $seenContext = null;
    $provider = new EloquentOptionProvider(
        modelClass: Tag::class,
        labelColumn: 'tags.name',
        valueColumn: 'tags.id',
        searchColumns: ['tags.name', 'tags.slug'],
        descriptionColumn: 'tags.slug',
        scope: static function (Builder $builder, ?OptionContext $context) use (&$seenContext): void {
            $seenContext = $context;
            $builder->where('tags.slug', 'like', 'pub-%');
        },
    );

    $ctx = new OptionContext(tenantId: 'tenant-a');

    // Pagination inside scope.
    $page1 = $provider->search(new OptionQuery(page: 1, perPage: 2, context: $ctx));
    expect($seenContext)->toBe($ctx);
    expect($page1->total)->toBe(3);
    expect($page1->hasMore)->toBeTrue();
    expect($page1->items)->toHaveCount(2);
    expect($page1->items[0]->description)->toBe('pub-percent');

    $page2 = $provider->search(new OptionQuery(page: 2, perPage: 2, context: $ctx));
    expect($page2->hasMore)->toBeFalse();
    expect($page2->items)->toHaveCount(1);

    $outOfRange = $provider->search(new OptionQuery(page: 5, perPage: 2, context: $ctx));
    expect($outOfRange->items)->toBe([]);
    expect($outOfRange->hasMore)->toBeFalse();
    expect($outOfRange->total)->toBe(3);

    // Search with OR columns never bypasses the scope callback, and resists SQL injection strings.
    expect($provider->search(new OptionQuery(search: 'Alpha', context: $ctx))->items)->toHaveCount(1);
    expect($provider->search(new OptionQuery(search: 'secret', context: $ctx))->items)->toBe([]);
    expect($provider->search(new OptionQuery(search: "' OR 1=1 --", context: $ctx))->items)->toBe([]);

    // resolveSelected preserves order, deduplicates, and honors scope callback.
    $selected = $provider->resolveSelected([$pubZeta->id, $secretTag->id, $pubAlpha->id, $pubZeta->id], $ctx);
    expect(array_map(static fn (OptionItem $item): string|int => $item->value, $selected))
        ->toBe([$pubZeta->id, $pubAlpha->id]);
    expect($provider->resolveSelected([], $ctx))->toBe([]);

    // validateValues enforces exact matches and scope boundaries (rejects coerced IDs and out-of-scope IDs).
    expect($provider->validateValues([], $ctx))->toBeTrue();
    expect($provider->validateValues([$pubAlpha->id, $pubZeta->id], $ctx))->toBeTrue();
    expect($provider->validateValues([$secretTag->id], $ctx))->toBeFalse();
    expect($provider->validateValues(["{$pubAlpha->id}abc"], $ctx))->toBeFalse();
    expect($provider->validateValues(['0'.$pubAlpha->id], $ctx))->toBeFalse();

    // String valueColumn enforces exact string match (case-sensitive on SQLite).
    $slugProvider = new EloquentOptionProvider(Tag::class, 'name', 'slug');
    expect($slugProvider->validateValues(['pub-alpha'], $ctx))->toBeTrue();
    expect($slugProvider->validateValues(['PUB-ALPHA'], $ctx))->toBeFalse();
    expect($slugProvider->validateValues(['pub-alpha '], $ctx))->toBeFalse();
});

it('escapes LIKE wildcard characters literally in EloquentOptionProvider search', function (): void {
    Tag::query()->create(['name' => '100% Wild', 'slug' => 'pub-percent']);
    Tag::query()->create(['name' => '1000 Plain', 'slug' => 'pub-thousand']);

    $provider = new EloquentOptionProvider(
        modelClass: Tag::class,
        labelColumn: 'tags.name',
        valueColumn: 'tags.id',
        searchColumns: ['tags.name', 'tags.slug'],
    );

    $matches = $provider->search(new OptionQuery(search: '100%'))->items;
    expect(array_map(static fn (OptionItem $item): string => $item->label, $matches))
        ->toBe(['100% Wild']);
});

it('propagates X-Form-Locale to OptionQuery and OptionContext and includes additive code on OptionsController errors', function (): void {
    $user = TestUser::query()->create(['name' => 'Locale User', 'email' => 'locale-opts@test.local']);
    $token = DrvOptLocaleForm::make()->toInertiaProps(drvOptRequestFor($user))['contextToken'];

    app()->setLocale('de');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Form-Locale', 'fr-CA')
        ->postJson('/_form-builder/drv-opt-locale-form/fields/item/options', [
            'selected' => ['valid_a'],
        ])
        ->assertOk()
        ->assertJsonPath('data.0.icon', 'star')
        ->assertJsonPath('data.0.color', 'emerald');

    expect(DrvOptSpyProvider::$lastQuery?->locale)->toBe('fr-CA');
    expect(DrvOptSpyProvider::$lastSearchContext?->locale)->toBe('fr-CA');
    expect(DrvOptSpyProvider::$lastResolveContext?->locale)->toBe('fr-CA');

    // Invalid locale header falls back to app locale.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Form-Locale', 'fr; DROP TABLE users')
        ->postJson('/_form-builder/drv-opt-locale-form/fields/item/options')
        ->assertOk();

    expect(DrvOptSpyProvider::$lastQuery?->locale)->toBe('de');
    expect(DrvOptSpyProvider::$lastSearchContext?->locale)->toBe('de');

    // Forbidden field returns both error and additive code.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/drv-opt-locale-form/fields/unlisted/options')
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_provider')
        ->assertJsonPath('code', 'forbidden_provider');

    // Missing context token returns InvalidContextTokenException::STATUS_CODE (403) with both error and additive code.
    $this->actingAs($user)
        ->withoutHeader('X-Form-Context-Token')
        ->postJson('/_form-builder/drv-opt-locale-form/fields/item/options')
        ->assertStatus(InvalidContextTokenException::STATUS_CODE)
        ->assertJsonPath('error', InvalidContextTokenException::ERROR_CODE)
        ->assertJsonPath('code', InvalidContextTokenException::ERROR_CODE);

    // Direct controller invocation without middleware context attribute also includes additive code.
    $directResponse = app(OptionsController::class)(
        Request::create('/_form-builder/drv-opt-locale-form/fields/item/options', 'POST'),
        'drv-opt-locale-form',
        'item',
    );
    expect($directResponse->getStatusCode())->toBe(InvalidContextTokenException::STATUS_CODE);
    expect($directResponse->getData(true)['code'] ?? null)->toBe(InvalidContextTokenException::ERROR_CODE);
});

it('omits OptionItem icon and color when null and includes them when set', function (): void {
    $minimal = OptionItem::make('a', 'Alpha')->toArray();
    expect($minimal)->toBe(['value' => 'a', 'label' => 'Alpha']);
    expect(array_key_exists('icon', $minimal))->toBeFalse();
    expect(array_key_exists('color', $minimal))->toBeFalse();

    $iconOnly = OptionItem::make('b', 'Beta', icon: 'bolt')->toArray();
    expect($iconOnly)->toHaveKey('icon', 'bolt');
    expect(array_key_exists('color', $iconOnly))->toBeFalse();

    $colorOnly = OptionItem::make('c', 'Gamma', color: 'rose')->toArray();
    expect($colorOnly)->toHaveKey('color', 'rose');
    expect(array_key_exists('icon', $colorOnly))->toBeFalse();

    $both = OptionItem::make('d', 'Delta', icon: 'check', color: 'emerald')->toArray();
    expect($both['icon'])->toBe('check');
    expect($both['color'])->toBe('emerald');
});

it('validates allowOther(), custom sentinels, remote sentinel ignoring, and exclusiveOptions() in FormValidator', function (): void {
    $validator = app(FormValidator::class);

    $singleSelect = Select::make('plan')->options(['basic' => 'Basic', 'pro' => 'Pro'])->allowOther();
    expect(AbstractOptionField::DEFAULT_OTHER_SENTINEL)->toBe('__other__');
    expect($singleSelect->toArray()['props']['allowOther'])->toBe([
        'sentinel' => '__other__',
        'label' => 'Other',
        'placeholder' => 'Please specify...',
    ]);
    expect(static fn () => Select::make('bad')->allowOther('   '))->toThrow(InvalidArgumentException::class);
    $disabledOther = Select::make('no_other')->options(['a' => 'A'])->allowOther()->allowOther(false);
    expect(array_key_exists('allowOther', $disabledOther->toArray()['props'] ?? []))->toBeFalse();

    $multiCheck = CheckboxGroup::make('reasons')
        ->options(['price' => 'Price', 'speed' => 'Speed', 'none' => 'None'])
        ->allowOther()
        ->exclusiveOptions(['none']);
    $customRadio = RadioGroup::make('channel')
        ->options(['web' => 'Web'])
        ->allowOther('custom_other', 'Custom', 'Type channel');
    $multiCombo = Combobox::make('tags')
        ->multiple()
        ->options([0 => 'Zero', 1 => 'One'])
        ->exclusiveOptions([0]);
    $multiSelect = MultiSelect::make('extras')
        ->options(['a' => 'A', 'b' => 'B'])
        ->allowOther()
        ->exclusiveOptions(['__other__']);
    $remoteSingle = Select::make('remote_single')->remoteOptions(DrvOptSpyProvider::class)->allowOther();
    $remoteMulti = MultiSelect::make('remote_multi')->remoteOptions(DrvOptSpyProvider::class)->allowOther();

    $nodes = [$singleSelect, $multiCheck, $customRadio, $multiCombo, $multiSelect, $remoteSingle, $remoteMulti];

    // Happy paths: single & multi with sentinel strings and { value, other } objects, exclusive alone, duplicates.
    DrvOptSpyProvider::reset();
    $ok = $validator->validate($nodes, [
        'plan' => ['value' => '__other__', 'other' => 'Enterprise'],
        'reasons' => ['price', ['value' => '__other__', 'other' => 'Support']],
        'channel' => 'custom_other',
        'tags' => [0, 0],
        'extras' => ['__other__'],
        'remote_single' => ['value' => '__other__', 'other' => 'Manual Remote'],
        'remote_multi' => ['valid_a', ['value' => '__other__', 'other' => 'Extra Remote']],
    ], 'opt-ext-ok');
    expect($ok['valid'])->toBeTrue();
    expect($ok['errors'])->toBe([]);
    // Remote single sentinel completely skipped validateValues(); remote multi passed only 'valid_a'.
    expect(DrvOptSpyProvider::$validateCalls)->toBe([['valid_a']]);

    // Bare sentinel and object without `other` key are accepted on single static field.
    $okBare = $validator->validate([$singleSelect], ['plan' => '__other__'], 'opt-ext-bare');
    expect($okBare['valid'])->toBeTrue();
    $okNoOther = $validator->validate([$singleSelect], ['plan' => ['value' => '__other__']], 'opt-ext-no-other');
    expect($okNoOther['valid'])->toBeTrue();

    // Invalid shapes, wrong sentinel, unknown option, and remote invalid non-sentinel value are rejected.
    $invalidCases = [
        'unknown single option' => [$singleSelect, ['plan' => 'bogus']],
        'single object with non-sentinel value' => [$singleSelect, ['plan' => ['value' => 'basic', 'other' => 'x']]],
        'single object with non-string other' => [$singleSelect, ['plan' => ['value' => '__other__', 'other' => 42]]],
        'single object with extra key' => [$singleSelect, ['plan' => ['value' => '__other__', 'extra' => 'bad']]],
        'single array list' => [$singleSelect, ['plan' => ['__other__']]],
        'custom sentinel rejects default' => [$customRadio, ['channel' => '__other__']],
        'multi non-list assoc array' => [$multiCheck, ['reasons' => ['a' => 'price']]],
        'multi unknown option' => [$multiCheck, ['reasons' => ['price', 'unknown']]],
        'multi invalid object shape' => [$multiCheck, ['reasons' => ['price', ['value' => 'speed', 'other' => 'bad']]]],
        'multi non-string other' => [$multiCheck, ['reasons' => ['price', ['value' => '__other__', 'other' => 99]]]],
        'multi extra key in object' => [$multiCheck, ['reasons' => ['price', ['value' => '__other__', 'other' => 'ok', 'x' => 1]]]],
    ];

    foreach ($invalidCases as $label => [$field, $payload]) {
        $result = $validator->validate([$field], $payload, 'opt-ext-invalid');
        expect($result['valid'])->toBeFalse("Expected case [{$label}] to fail validation.");
    }

    DrvOptSpyProvider::reset();
    $remoteBad = $validator->validate([$remoteMulti], [
        'remote_multi' => ['bad_value', ['value' => '__other__', 'other' => 'Custom']],
    ], 'opt-ext-remote-bad');
    expect($remoteBad['valid'])->toBeFalse();
    expect($remoteBad['errors'])->toHaveKey('remote_multi');
    expect(DrvOptSpyProvider::$validateCalls)->toBe([['bad_value']]);

    // exclusiveOptions() rejects combinations with regular options, other sentinel, or int values.
    $exclusiveNone = $validator->validate([$multiCheck], ['reasons' => ['none', 'price']], 'opt-excl-1');
    expect($exclusiveNone['errors']['reasons'][0] ?? null)->toBe('The selected option cannot be combined with other options.');

    $exclusiveWithOther = $validator->validate([$multiCheck], ['reasons' => ['none', ['value' => '__other__', 'other' => 'X']]], 'opt-excl-2');
    expect($exclusiveWithOther['errors']['reasons'][0] ?? null)->toBe('The selected option cannot be combined with other options.');

    $exclusiveInt = $validator->validate([$multiCombo], ['tags' => [0, 1]], 'opt-excl-3');
    expect($exclusiveInt['errors']['tags'][0] ?? null)->toBe('The selected option cannot be combined with other options.');

    $exclusiveSentinel = $validator->validate([$multiSelect], ['extras' => ['__other__', 'a']], 'opt-excl-4');
    expect($exclusiveSentinel['errors']['extras'][0] ?? null)->toBe('The selected option cannot be combined with other options.');

    $exclusiveAlone = $validator->validate([$multiCheck], ['reasons' => ['none']], 'opt-excl-ok');
    expect($exclusiveAlone['valid'])->toBeTrue();
});

it('defaults and preserves FormSubmitted optional trailing props ($source, $durationMs, $transport)', function (): void {
    $minimal = new FormSubmitted(
        formId: 'demo',
        formClass: DrvOptLocaleForm::class,
        ownerKey: 'user:1',
        subjectId: null,
        idempotencyKey: 'idem-1',
    );
    expect($minimal->source)->toBeNull();
    expect($minimal->durationMs)->toBeNull();
    expect($minimal->transport)->toBeNull();

    $populated = new FormSubmitted(
        formId: 'demo',
        formClass: DrvOptLocaleForm::class,
        ownerKey: 'user:1',
        subjectId: 10,
        idempotencyKey: 'idem-2',
        actionName: 'submit',
        redactedData: ['email' => '***'],
        tenantId: 'tenant-a',
        source: 'ui',
        durationMs: 142,
        transport: 'inertia',
    );
    expect($populated->source)->toBe('ui');
    expect($populated->durationMs)->toBe(142);
    expect($populated->transport)->toBe('inertia');
});

it('produces deterministic normalized snapshots in TestableForm::assertSchemaMatchesSnapshot()', function (): void {
    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos_snap_'.uniqid('', true);
    mkdir($tempDir, 0755, true);
    $snapshotPath = $tempDir.DIRECTORY_SEPARATOR.'form.snapshot.json';

    try {
        $user = TestUser::query()->create(['name' => 'Snap User', 'email' => 'snap@test.local']);

        // Missing snapshot fails cleanly.
        expect(static fn () => DrvOptSnapshotForm::test()->actingAs($user)->assertSchemaMatchesSnapshot($snapshotPath))
            ->toThrow(AssertionFailedError::class);

        // Update creates normalized deterministic snapshot.
        $this->travelTo(now()->setTimestamp(1700000000));
        DrvOptSnapshotForm::test()
            ->actingAs($user)
            ->assertSchemaMatchesSnapshot($snapshotPath, update: true);

        expect(is_file($snapshotPath))->toBeTrue();
        $contents = (string) file_get_contents($snapshotPath);
        expect($contents)->toContain('"contextToken": "<contextToken>"');
        expect($contents)->not->toContain('1700000000');

        // Re-running at a different timestamp (different token/timestamps) still matches identically.
        $this->travelTo(now()->setTimestamp(1800000000));
        DrvOptSnapshotForm::test()
            ->actingAs($user)
            ->assertSchemaMatchesSnapshot($snapshotPath, update: false);

        // Mutating snapshot triggers AssertionFailedError.
        file_put_contents($snapshotPath, "{\"tampered\": true}\n");
        expect(static fn () => DrvOptSnapshotForm::test()->actingAs($user)->assertSchemaMatchesSnapshot($snapshotPath))
            ->toThrow(AssertionFailedError::class);

        // Symlink target rejection on $update = true (enforced where OS allows symlink creation).
        $targetFile = $tempDir.DIRECTORY_SEPARATOR.'target.json';
        $linkFile = $tempDir.DIRECTORY_SEPARATOR.'link.json';
        file_put_contents($targetFile, "{\"keep\": true}\n");

        if (@symlink($targetFile, $linkFile)) {
            expect(static fn () => DrvOptSnapshotForm::test()
                ->actingAs($user)
                ->assertSchemaMatchesSnapshot($linkFile, update: true))
                ->toThrow(RuntimeException::class, 'symlink');
            expect(file_get_contents($targetFile))->toBe("{\"keep\": true}\n");
        } else {
            expect(is_link($linkFile))->toBeFalse();
        }
    } finally {
        drvOptDeleteDir($tempDir);
    }
});
