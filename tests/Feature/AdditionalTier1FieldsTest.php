<?php

declare(strict_types=1);

namespace Filament\Support\Contracts {
    use Illuminate\Contracts\Support\Htmlable;

    interface HasLabel
    {
        public function getLabel(): ?string;
    }

    interface HasDescription
    {
        public function getDescription(): ?string;
    }

    interface HasIcon
    {
        public function getIcon(): string|Htmlable|null;
    }

    interface HasColor
    {
        /**
         * @return string|array<string, string>|null
         */
        public function getColor(): string|array|null;
    }
}

namespace {
    use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
    use Eidos\Forms\Contracts\HasColor;
    use Eidos\Forms\Contracts\HasDescription;
    use Eidos\Forms\Contracts\HasIcon;
    use Eidos\Forms\Contracts\HasLabel;
    use Eidos\Forms\Contracts\NormalizesWireValue;
    use Eidos\Forms\Contracts\OptionProviderContract;
    use Eidos\Forms\Contracts\TreeOptionProviderContract;
    use Eidos\Forms\DataProviders\EloquentOptionProvider;
    use Eidos\Forms\DataProviders\EnumOptionProvider;
    use Eidos\Forms\DataProviders\OptionCollection;
    use Eidos\Forms\DataProviders\OptionContext;
    use Eidos\Forms\DataProviders\OptionItem;
    use Eidos\Forms\DataProviders\OptionQuery;
    use Eidos\Forms\DataProviders\ScoutOptionProvider;
    use Eidos\Forms\DataProviders\TreeOptionItem;
    use Eidos\Forms\Enums\DurationStorage;
    use Eidos\Forms\Enums\EnumSort;
    use Eidos\Forms\Enums\SearchMode;
    use Eidos\Forms\Enums\TreeSelectable;
    use Eidos\Forms\Enums\TreeStoreStrategy;
    use Eidos\Forms\Exceptions\InvalidEnumMetadataException;
    use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
    use Eidos\Forms\Exceptions\InvalidOptionProviderException;
    use Eidos\Forms\Facades\FormBuilder;
    use Eidos\Forms\Fields\AbstractField;
    use Eidos\Forms\Fields\DurationInput;
    use Eidos\Forms\Fields\MonthPicker;
    use Eidos\Forms\Fields\MorphToSelect;
    use Eidos\Forms\Fields\MorphToSelect\Type;
    use Eidos\Forms\Fields\Select;
    use Eidos\Forms\Fields\TreeSelect;
    use Eidos\Forms\Fields\UnitNumberInput;
    use Eidos\Forms\Fields\WeekPicker;
    use Eidos\Forms\Fields\YearPicker;
    use Eidos\Forms\Forms\AbstractForm;
    use Eidos\Forms\Persistence\EloquentPersister;
    use Eidos\Forms\Support\CapabilityAllowlistCollector;
    use Eidos\Forms\Support\EnumOptionResolver;
    use Eidos\Forms\Support\FormErrorCode;
    use Eidos\Forms\Support\FormLinter;
    use Eidos\Forms\Support\MorphReference;
    use Eidos\Forms\Support\NormalizationContext;
    use Eidos\Forms\Support\PrecognitionResponse;
    use Eidos\Forms\Support\WireNormalizationFailure;
    use Eidos\Forms\Tests\Fixtures\Models\TestUser;
    use Eidos\Forms\Units\UnitConverter;
    use Eidos\Forms\Units\UnitRegistry;
    use Eidos\Forms\Validation\FormValidator;
    use Eidos\Forms\Validation\Rules\IsoWeek;
    use Eidos\Forms\Validation\Rules\UnitBounds;
    use Filament\Support\Contracts\HasColor as FilamentHasColor;
    use Filament\Support\Contracts\HasDescription as FilamentHasDescription;
    use Filament\Support\Contracts\HasIcon as FilamentHasIcon;
    use Filament\Support\Contracts\HasLabel as FilamentHasLabel;
    use Illuminate\Contracts\Support\Htmlable;
    use Illuminate\Database\Eloquent\Builder;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\BelongsTo;
    use Illuminate\Database\Eloquent\Relations\MorphTo;
    use Illuminate\Database\Eloquent\Relations\Relation;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Http\Request;
    use Illuminate\Pagination\LengthAwarePaginator;
    use Illuminate\Session\ArraySessionHandler;
    use Illuminate\Session\Store;
    use Illuminate\Support\Facades\Schema;
    use Illuminate\Support\Facades\Validator;
    use Illuminate\Support\HtmlString;

    enum E07T1BothContractsEnum: string implements FilamentHasColor, FilamentHasDescription, FilamentHasIcon, FilamentHasLabel, HasColor, HasDescription, HasIcon, HasLabel
    {
        case Urgent = 'urgent';

        public function getLabel(): string
        {
            return 'Eidos Urgent';
        }

        public function getDescription(): ?string
        {
            return 'Eidos description';
        }

        public function getIcon(): ?string
        {
            return 'alert-triangle';
        }

        public function getColor(): ?string
        {
            return 'danger';
        }
    }

    enum E07T1FilamentOnlyEnum: string implements FilamentHasColor, FilamentHasDescription, FilamentHasIcon, FilamentHasLabel
    {
        case Standard = 'standard';
        case HtmlIconAndPalette = 'html_icon';
        case NullLabelFallback = 'null_fallback';

        public function getLabel(): ?string
        {
            return match ($this) {
                self::Standard => 'Filament Standard',
                self::HtmlIconAndPalette => 'Filament Complex',
                self::NullLabelFallback => null,
            };
        }

        public function getDescription(): ?string
        {
            return match ($this) {
                self::Standard => 'Filament desc',
                self::HtmlIconAndPalette => null,
                self::NullLabelFallback => null,
            };
        }

        public function getIcon(): string|Htmlable|null
        {
            return match ($this) {
                self::Standard => 'check',
                self::HtmlIconAndPalette => new HtmlString('<svg></svg>'),
                self::NullLabelFallback => null,
            };
        }

        /**
         * @return string|array<string, string>|null
         */
        public function getColor(): string|array|null
        {
            return match ($this) {
                self::Standard => 'success',
                self::HtmlIconAndPalette => ['500' => '#ff0000'],
                self::NullLabelFallback => null,
            };
        }
    }

    enum E07T1LangFallbackEnum: string
    {
        case FirstCase = 'first_case';
        case SecondFallback = 'second_fallback';
    }

    enum E07T1ValidColorEnum: string implements HasColor
    {
        case SemanticPrimary = 'primary';
        case SemanticNeutral = 'neutral';
        case SemanticInfo = 'info';
        case SemanticSuccess = 'success';
        case SemanticWarning = 'warning';
        case SemanticDanger = 'danger';
        case HexShort = '#fff';
        case HexFull = '#112233';
        case HexAlpha = '#112233aa';
        case Rgb = 'rgb(10, 20, 30)';
        case Oklch = 'oklch(0.7 0.15 200)';

        public function getColor(): ?string
        {
            return $this->value;
        }
    }

    final class E07T1DynamicInvalidColorState
    {
        public static string $color = 'slate';
    }

    enum E07T1DynamicInvalidColorEnum: string implements HasColor
    {
        case Sample = 'sample';

        public function getColor(): ?string
        {
            return E07T1DynamicInvalidColorState::$color;
        }
    }

    enum E07T1OtherEnum: string
    {
        case Foreign = 'foreign';
    }

    enum E07T1SortableEnum: string implements HasLabel
    {
        case Zebra = 'zebra';
        case Alpha = 'alpha';
        case Middle = 'middle';

        public function getLabel(): string
        {
            return match ($this) {
                self::Zebra => 'Zebra Item',
                self::Alpha => 'alpha item',
                self::Middle => 'Middle Item',
            };
        }
    }

    final class E07T1Team extends Model
    {
        protected $table = 'e07_t1_teams';

        protected $guarded = [];
    }

    final class E07T1Item extends Model
    {
        protected $table = 'e07_t1_items';

        protected $guarded = [];

        /**
         * @return BelongsTo<E07T1Team, $this>
         */
        public function team(): BelongsTo
        {
            return $this->belongsTo(E07T1Team::class, 'team_id');
        }
    }

    final class E07T1Article extends Model
    {
        protected $table = 'e07_t1_articles';

        protected $guarded = [];

        public static int $searchCalls = 0;

        /** @var list<E07T1Article> */
        public static array $staleIndexRecords = [];

        public static function resetScoutFake(): void
        {
            self::$searchCalls = 0;
            self::$staleIndexRecords = [];
        }

        public static function search(string $term): object
        {
            self::$searchCalls++;
            $records = self::$staleIndexRecords;

            return new class($records, $term)
            {
                /**
                 * @param  list<E07T1Article>  $records
                 */
                public function __construct(
                    private array $records,
                    private readonly string $term,
                ) {}

                public function where(string $field, mixed $value): self
                {
                    return $this;
                }

                /**
                 * @return LengthAwarePaginator<int, E07T1Article>
                 */
                public function paginate(int $perPage = 20, string $pageName = 'page', int $page = 1): LengthAwarePaginator
                {
                    $matched = array_values(array_filter(
                        $this->records,
                        fn (E07T1Article $article): bool => str_contains(
                            strtolower((string) $article->getAttribute('title')),
                            strtolower($this->term),
                        ),
                    ));
                    $slice = array_slice($matched, ($page - 1) * $perPage, $perPage);

                    return new LengthAwarePaginator($slice, count($matched), $perPage, $page);
                }
            };
        }
    }

    final class E07T1Post extends Model
    {
        protected $table = 'e07_t1_posts';

        protected $guarded = [];
    }

    final class E07T1Video extends Model
    {
        protected $table = 'e07_t1_videos';

        protected $guarded = [];
    }

    final class E07T1Comment extends Model
    {
        protected $table = 'e07_t1_comments';

        protected $guarded = [];

        /**
         * @return MorphTo<Model, $this>
         */
        public function commentable(): MorphTo
        {
            return $this->morphTo();
        }
    }

    final class E07T1FlatOptionProvider implements OptionProviderContract
    {
        public function search(OptionQuery $query): OptionCollection
        {
            return new OptionCollection([OptionItem::make('a', 'Alpha')], 1, $query->perPage, false, 1);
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

    final class E07T1RegionTreeProvider implements TreeOptionProviderContract
    {
        public function search(OptionQuery $query): OptionCollection
        {
            if ($query->context?->tenantId !== 'tenant-a') {
                return OptionCollection::empty($query->perPage);
            }

            $item = TreeOptionItem::make(
                value: 'ldn',
                label: 'London',
                hasChildren: false,
                selectable: true,
                path: [
                    ['value' => 'eu', 'label' => 'Europe'],
                    ['value' => 'uk', 'label' => 'United Kingdom'],
                ],
            );

            return new OptionCollection([$item->toOptionItem()], 1, $query->perPage, false, 1);
        }

        public function children(int|string|null $parent, OptionContext $context): OptionCollection
        {
            if ($context->tenantId !== 'tenant-a') {
                return OptionCollection::empty();
            }

            if ($parent === 'eu') {
                $uk = TreeOptionItem::make(
                    value: 'uk',
                    label: 'United Kingdom',
                    hasChildren: true,
                    selectable: true,
                    children: [
                        TreeOptionItem::make('ldn', 'London', hasChildren: false, selectable: true),
                    ],
                );
                $fr = TreeOptionItem::make(
                    value: 'fr',
                    label: 'France',
                    hasChildren: false,
                    selectable: true,
                );

                return new OptionCollection([$uk->toOptionItem(), $fr->toOptionItem()], 1, 20, false, 2);
            }

            return OptionCollection::empty();
        }

        public function ancestors(array $values, OptionContext $context): array
        {
            return [];
        }

        public function resolveSelected(array $values, OptionContext $context): array
        {
            return [];
        }

        public function validateValues(array $values, OptionContext $context): bool
        {
            return $context->tenantId === 'tenant-a';
        }
    }

    final class E07T1InstanceProviderForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-instance-provider';
        }

        public function schema(): array
        {
            return [
                Select::make('item')
                    ->label('Item')
                    ->remoteOptions(
                        EloquentOptionProvider::for(E07T1Item::class)
                            ->searchIn(['name', 'team.name'])
                            ->labelUsing('name')
                            ->scope(static function (Builder $query, ?OptionContext $context): void {
                                $query->where('tenant_id', $context?->tenantId);
                            }),
                    ),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E07T1ScoutMissingScopeForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-scout-missing';
        }

        public function schema(): array
        {
            return [
                Select::make('article')
                    ->label('Article')
                    ->remoteOptions(
                        ScoutOptionProvider::for(E07T1Article::class)
                            ->query(static fn (object $builder, OptionContext $ctx): object => $builder)
                            ->labelUsing('title'),
                    ),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E07T1ScoutScopedForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-scout-scoped';
        }

        public function schema(): array
        {
            return [
                Select::make('article')
                    ->label('Article')
                    ->remoteOptions(
                        ScoutOptionProvider::for(E07T1Article::class)
                            ->query(static fn (object $builder, OptionContext $ctx): object => $builder)
                            ->eloquentScope(static function (Builder $query, ?OptionContext $context): void {
                                $query->where('tenant_id', $context?->tenantId);
                            })
                            ->labelUsing('title'),
                    ),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E07T1TreeForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-tree-form';
        }

        public function schema(): array
        {
            return [
                TreeSelect::make('regions')
                    ->label('Regions')
                    ->multiple()
                    ->cascade()
                    ->storeStrategy(TreeStoreStrategy::Ancestors)
                    ->lazy()
                    ->remoteOptions(new E07T1RegionTreeProvider),
                Select::make('flat')
                    ->label('Flat')
                    ->remoteOptions(new E07T1FlatOptionProvider),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E07T1MorphForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-morph-form';
        }

        public function schema(): array
        {
            return [
                MorphToSelect::make('commentable')
                    ->label('Attach to')
                    ->types([
                        Type::make(E07T1Post::class)
                            ->label('Post')
                            ->provider(
                                EloquentOptionProvider::for(E07T1Post::class)
                                    ->searchIn(['title'])
                                    ->labelUsing('title')
                                    ->scope(static function (Builder $query, ?OptionContext $context): void {
                                        $query->where('tenant_id', $context?->tenantId);
                                    }),
                            ),
                        Type::make(E07T1Video::class)
                            ->label('Video')
                            ->titleAttribute('name')
                            ->canSee(static fn (?TestUser $user): bool => $user?->isAdmin() === true),
                    ])
                    ->typeAliases(['App\\Models\\LegacyPost' => 'post'])
                    ->relationship('commentable'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E07T1ContextualField extends AbstractField implements ContextualNormalizesWireValue
    {
        public static ?NormalizationContext $lastContext = null;

        public function getComponent(): string
        {
            return 'text';
        }

        public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
        {
            self::$lastContext = $context;

            if ($wire === null || $wire === '') {
                return null;
            }

            if (! is_string($wire)) {
                return new WireNormalizationFailure('form-builder::validation.code.invalid', original: $wire);
            }

            $trimmed = trim($wire);
            if ($trimmed === 'INVALID') {
                return new WireNormalizationFailure('form-builder::validation.code.invalid', original: $wire);
            }

            return strtoupper($trimmed);
        }

        public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
        {
            return $canonical;
        }
    }

    final class E07T1LegacyNormalizerField extends AbstractField implements NormalizesWireValue
    {
        public function getComponent(): string
        {
            return 'text';
        }

        public function normalizeWireValue(mixed $value): mixed
        {
            if (! is_string($value)) {
                return $value;
            }

            return strtolower(trim($value));
        }
    }

    final class E07T1NormForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e07-t1-norm-form';
        }

        public function schema(): array
        {
            return [
                E07T1ContextualField::make('code')->label('Code'),
                E07T1LegacyNormalizerField::make('legacy')->label('Legacy'),
                UnitNumberInput::make('parcel_length')
                    ->label('Parcel Length')
                    ->dimension('length')
                    ->units(['mm', 'cm', 'm', 'in'])
                    ->storageUnit('mm')
                    ->storagePrecision(0)
                    ->min(1, 'cm')
                    ->max(2, 'm'),
                UnitNumberInput::make('temp')
                    ->label('Temperature')
                    ->dimension('temperature')
                    ->units(['K', 'C', 'F'])
                    ->storageUnit('K')
                    ->storagePrecision(2),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    function e07T1StaticTree(): array
    {
        return [
            [
                'value' => 'eu',
                'label' => 'Europe',
                'children' => [
                    [
                        'value' => 'uk',
                        'label' => 'United Kingdom',
                        'children' => [
                            ['value' => 'ldn', 'label' => 'London'],
                            ['value' => 'man', 'label' => 'Manchester'],
                        ],
                    ],
                    [
                        'value' => 'fr',
                        'label' => 'France',
                        'children' => [
                            ['value' => 'par', 'label' => 'Paris'],
                        ],
                    ],
                ],
            ],
        ];
    }

    function e07T1CreateTables(): void
    {
        if (! Schema::hasTable('e07_t1_teams')) {
            Schema::create('e07_t1_teams', static function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id');
                $table->string('name');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('e07_t1_items')) {
            Schema::create('e07_t1_items', static function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id');
                $table->string('department_id')->nullable();
                $table->string('name');
                $table->string('code')->unique();
                $table->foreignId('team_id')->nullable()->constrained('e07_t1_teams')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('e07_t1_articles')) {
            Schema::create('e07_t1_articles', static function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id');
                $table->string('title');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('e07_t1_posts')) {
            Schema::create('e07_t1_posts', static function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id');
                $table->string('title');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('e07_t1_videos')) {
            Schema::create('e07_t1_videos', static function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id');
                $table->string('name');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('e07_t1_comments')) {
            Schema::create('e07_t1_comments', static function (Blueprint $table): void {
                $table->id();
                $table->string('body');
                $table->string('commentable_type')->nullable();
                $table->unsignedBigInteger('commentable_id')->nullable();
                $table->timestamps();
            });
        }
    }

    function e07T1RequestFor(TestUser $user): Request
    {
        $request = Request::create('/e07-t1', 'GET');
        $session = new Store('test', new ArraySessionHandler(120), 'sess_e07_t1_'.$user->id);
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(static fn (): TestUser => $user);

        return $request;
    }

    beforeEach(function (): void {
        EnumOptionResolver::flushCache();
        UnitRegistry::flush();
        E07T1Article::resetScoutFake();
        E07T1ContextualField::$lastContext = null;
        E07T1DynamicInvalidColorState::$color = 'slate';
        $this->originalMorphMap = Relation::morphMap();
        FormBuilder::resolveTenantUsing(null);
        app()->setLocale('en');
        config()->set('form-builder.enums.filament_interop', true);
        config()->set('form-builder.enums.label_lang_prefix', 'forms.enums');
    });

    afterEach(function (): void {
        FormBuilder::resolveTenantUsing(null);
        Relation::morphMap($this->originalMorphMap, false);
        EnumOptionResolver::flushCache();
        UnitRegistry::flush();
        E07T1Article::resetScoutFake();
    });

    // -------------------------------------------------------------------------
    // 1. EnumOptionResolver
    // -------------------------------------------------------------------------

    it('resolves enum metadata with Eidos > Filament > lang > headline precedence and respects filament_interop config', function (): void {
        app('translator')->addLines([
            'forms.enums.e07_t1_both_contracts_enum.urgent' => 'Lang Urgent',
            'forms.enums.e07_t1_lang_fallback_enum.first_case' => 'Translated First',
        ], 'en');

        $both = EnumOptionResolver::resolve(E07T1BothContractsEnum::Urgent, 'en');
        expect($both->toArray())->toBe([
            'value' => 'urgent',
            'label' => 'Eidos Urgent',
            'description' => 'Eidos description',
            'icon' => 'alert-triangle',
            'color' => 'danger',
        ]);

        $filamentOnly = EnumOptionResolver::resolve(E07T1FilamentOnlyEnum::Standard, 'en');
        expect($filamentOnly->toArray())->toBe([
            'value' => 'standard',
            'label' => 'Filament Standard',
            'description' => 'Filament desc',
            'icon' => 'check',
            'color' => 'success',
        ]);

        $langFallback = EnumOptionResolver::resolve(E07T1LangFallbackEnum::FirstCase, 'en');
        expect($langFallback->toArray())->toBe([
            'value' => 'first_case',
            'label' => 'Translated First',
        ]);

        $headlineFallback = EnumOptionResolver::resolve(E07T1LangFallbackEnum::SecondFallback, 'en');
        expect($headlineFallback->toArray())->toBe([
            'value' => 'second_fallback',
            'label' => 'Second Fallback',
        ]);

        config()->set('form-builder.enums.filament_interop', false);
        EnumOptionResolver::flushCache();

        $interopDisabled = EnumOptionResolver::resolve(E07T1FilamentOnlyEnum::Standard, 'en');
        expect($interopDisabled->toArray())->toBe([
            'value' => 'standard',
            'label' => 'Standard',
        ]);
    });

    it('falls back to lang key when Filament getLabel returns null and ignores Htmlable icons and array color palettes', function (): void {
        app('translator')->addLines([
            'forms.enums.e07_t1_filament_only_enum.null_fallback' => 'Localized Null Fallback',
        ], 'en');

        $complex = EnumOptionResolver::resolve(E07T1FilamentOnlyEnum::HtmlIconAndPalette, 'en');
        expect($complex->label)->toBe('Filament Complex');
        expect($complex->icon)->toBeNull();
        expect($complex->color)->toBeNull();

        $nullLabel = EnumOptionResolver::resolve(E07T1FilamentOnlyEnum::NullLabelFallback, 'en');
        expect($nullLabel->label)->toBe('Localized Null Fallback');
    });

    it('isolates EnumOptionResolver cache by locale', function (): void {
        app('translator')->addLines([
            'forms.enums.e07_t1_lang_fallback_enum.first_case' => 'English First',
        ], 'en');
        app('translator')->addLines([
            'forms.enums.e07_t1_lang_fallback_enum.first_case' => 'Erster Fall',
        ], 'de');
        app('translator')->addLines([
            'forms.enums.e07_t1_lang_fallback_enum.first_case' => 'Premier Cas',
        ], 'fr');

        app()->setLocale('en');
        expect(EnumOptionResolver::resolve(E07T1LangFallbackEnum::FirstCase)->label)->toBe('English First');

        app()->setLocale('de');
        expect(EnumOptionResolver::resolve(E07T1LangFallbackEnum::FirstCase)->label)->toBe('Erster Fall');
        expect(EnumOptionResolver::resolve(E07T1LangFallbackEnum::FirstCase, 'fr')->label)->toBe('Premier Cas');
        expect(EnumOptionResolver::resolve(E07T1LangFallbackEnum::FirstCase, 'en')->label)->toBe('English First');
    });

    it('accepts semantic tokens and valid CSS colors in EnumOptionResolver', function (E07T1ValidColorEnum $case): void {
        expect(EnumOptionResolver::isValidColor($case->value))->toBeTrue();
        expect(EnumOptionResolver::resolve($case)->color)->toBe($case->value);
    })->with([
        'primary' => [E07T1ValidColorEnum::SemanticPrimary],
        'neutral' => [E07T1ValidColorEnum::SemanticNeutral],
        'info' => [E07T1ValidColorEnum::SemanticInfo],
        'success' => [E07T1ValidColorEnum::SemanticSuccess],
        'warning' => [E07T1ValidColorEnum::SemanticWarning],
        'danger' => [E07T1ValidColorEnum::SemanticDanger],
        'hex 3' => [E07T1ValidColorEnum::HexShort],
        'hex 6' => [E07T1ValidColorEnum::HexFull],
        'hex 8' => [E07T1ValidColorEnum::HexAlpha],
        'rgb' => [E07T1ValidColorEnum::Rgb],
        'oklch' => [E07T1ValidColorEnum::Oklch],
    ]);

    it('throws InvalidEnumMetadataException for invalid colors under EnumOptionResolver and EnumOptionProvider::for while keeping legacy constructor BC', function (string $badColor): void {
        E07T1DynamicInvalidColorState::$color = $badColor;

        expect(EnumOptionResolver::isValidColor($badColor))->toBeFalse();
        expect(static fn () => EnumOptionResolver::resolve(E07T1DynamicInvalidColorEnum::Sample))
            ->toThrow(InvalidEnumMetadataException::class);

        expect(static fn () => EnumOptionProvider::for(E07T1DynamicInvalidColorEnum::class)->search(new OptionQuery))
            ->toThrow(InvalidEnumMetadataException::class);

        $legacy = new EnumOptionProvider(E07T1DynamicInvalidColorEnum::class);
        $items = $legacy->search(new OptionQuery)->items;
        expect($items)->toHaveCount(1);
        expect($items[0]->color)->toBe($badColor);
    })->with([
        'non-semantic token' => ['slate'],
        'named css color' => ['rebeccapurple'],
        'injection semicolon' => ['red; background:url(x)'],
        'rgb injection' => ['rgb(10, 20, 30); evil'],
        'oklch injection' => ['oklch(0.5 0.1 100){color:red}'],
        'url scheme' => ['url(javascript:alert(1))'],
    ]);

    // -------------------------------------------------------------------------
    // 2. EnumOptionProvider::for()
    // -------------------------------------------------------------------------

    it('applies EnumOptionProvider::for only, except, when, and sortBy immutably across search, resolveSelected, and validateValues', function (): void {
        $base = EnumOptionProvider::for(E07T1SortableEnum::class);
        $onlyProvider = $base->only([E07T1SortableEnum::Zebra, E07T1SortableEnum::Alpha]);
        $exceptProvider = $base->except([E07T1SortableEnum::Middle]);
        $whenProvider = $base->when(
            static fn (BackedEnum $case, OptionContext $ctx): bool => $ctx->tenantId === 'tenant-a'
                ? $case !== E07T1SortableEnum::Zebra
                : $case === E07T1SortableEnum::Zebra,
        );
        $sortedProvider = $base->sortBy(EnumSort::Label);

        // Original builder remains untouched (immutability).
        expect(array_column($base->search(new OptionQuery)->toArray()['data'], 'value'))
            ->toBe(['zebra', 'alpha', 'middle']);

        // only()
        $ctx = new OptionContext;
        expect(array_column($onlyProvider->search(new OptionQuery)->toArray()['data'], 'value'))
            ->toBe(['zebra', 'alpha']);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $onlyProvider->resolveSelected(['zebra', 'middle', 'alpha'], $ctx)))
            ->toBe(['zebra', 'alpha']);
        expect($onlyProvider->validateValues(['zebra', 'alpha'], $ctx))->toBeTrue();
        expect($onlyProvider->validateValues(['middle'], $ctx))->toBeFalse();

        // except()
        expect(array_column($exceptProvider->search(new OptionQuery)->toArray()['data'], 'value'))
            ->toBe(['zebra', 'alpha']);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $exceptProvider->resolveSelected(['middle', 'alpha'], $ctx)))
            ->toBe(['alpha']);
        expect($exceptProvider->validateValues(['middle'], $ctx))->toBeFalse();

        // when()
        $tenantA = new OptionContext(tenantId: 'tenant-a');
        $tenantB = new OptionContext(tenantId: 'tenant-b');
        expect(array_column($whenProvider->search(new OptionQuery(context: $tenantA))->toArray()['data'], 'value'))
            ->toBe(['alpha', 'middle']);
        expect(array_column($whenProvider->search(new OptionQuery(context: $tenantB))->toArray()['data'], 'value'))
            ->toBe(['zebra']);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $whenProvider->resolveSelected(['zebra', 'alpha'], $tenantA)))
            ->toBe(['alpha']);
        expect($whenProvider->validateValues(['zebra'], $tenantA))->toBeFalse();
        expect($whenProvider->validateValues(['zebra'], $tenantB))->toBeTrue();

        // sortBy(EnumSort::Label) is case-insensitive.
        expect(array_column($sortedProvider->search(new OptionQuery)->toArray()['data'], 'value'))
            ->toBe(['alpha', 'middle', 'zebra']);
    });

    it('rejects cases from another enum in EnumOptionProvider only and except', function (): void {
        expect(static fn () => EnumOptionProvider::for(E07T1SortableEnum::class)->only([E07T1OtherEnum::Foreign]))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn () => EnumOptionProvider::for(E07T1SortableEnum::class)->except([E07T1OtherEnum::Foreign]))
            ->toThrow(InvalidArgumentException::class);
    });

    // -------------------------------------------------------------------------
    // 3. EloquentOptionProvider::for(), OptionsController & ScoutOptionProvider
    // -------------------------------------------------------------------------

    it('enforces cross-tenant scope across search, resolveSelected, and validateValues in EloquentOptionProvider::for', function (): void {
        e07T1CreateTables();

        $a1 = E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Alpha Widget', 'code' => 'A1']);
        $a2 = E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Beta Widget', 'code' => 'A2']);
        $b1 = E07T1Item::query()->create(['tenant_id' => 'tenant-b', 'name' => 'Alpha Secret', 'code' => 'B1']);

        $provider = EloquentOptionProvider::for(E07T1Item::class)
            ->searchIn(['name', 'code'])
            ->labelUsing('name')
            ->scope(static function (Builder $query, ?OptionContext $context): void {
                $query->where('tenant_id', $context?->tenantId);
            });

        $ctxA = new OptionContext(tenantId: 'tenant-a');
        $ctxB = new OptionContext(tenantId: 'tenant-b');

        // search
        $searchA = $provider->search(new OptionQuery(search: 'Alpha', context: $ctxA));
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $searchA->items))->toBe([$a1->id]);

        $searchB = $provider->search(new OptionQuery(search: 'Alpha', context: $ctxB));
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $searchB->items))->toBe([$b1->id]);

        // resolveSelected omits foreign-tenant records
        $resolvedA = $provider->resolveSelected([$a1->id, $b1->id, $a2->id], $ctxA);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $resolvedA))->toBe([$a1->id, $a2->id]);

        // validateValues rejects foreign-tenant records
        expect($provider->validateValues([$a1->id, $a2->id], $ctxA))->toBeTrue();
        expect($provider->validateValues([$b1->id], $ctxA))->toBeFalse();
        expect($provider->validateValues([$a1->id, $b1->id], $ctxA))->toBeFalse();
    });

    it('escapes LIKE wildcards %, _, and backslash literally across search modes in EloquentOptionProvider::for', function (): void {
        e07T1CreateTables();

        E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => '50%_off\\item', 'code' => 'LIT']);
        E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => '500Xoff\\item', 'code' => 'WILD1']);
        E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => '50%_offYitem', 'code' => 'WILD2']);
        E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => '50%_off/item', 'code' => 'WILD3']);

        $contains = EloquentOptionProvider::for(E07T1Item::class)
            ->searchIn(['name'])
            ->labelUsing('name')
            ->searchMode(SearchMode::Contains);

        $matches = $contains->search(new OptionQuery(search: '50%_off\\item'))->items;
        expect(array_map(static fn (OptionItem $i): string => $i->label, $matches))->toBe(['50%_off\\item']);

        $startsWith = $contains->searchMode(SearchMode::StartsWith);
        expect(array_map(static fn (OptionItem $i): string => $i->label, $startsWith->search(new OptionQuery(search: '50%_off\\'))->items))
            ->toBe(['50%_off\\item']);

        $exact = $contains->searchMode(SearchMode::Exact);
        expect($exact->search(new OptionQuery(search: '50%_off\\'))->items)->toBe([]);
        expect(array_map(static fn (OptionItem $i): string => $i->label, $exact->search(new OptionQuery(search: '50%_off\\item'))->items))
            ->toBe(['50%_off\\item']);
    });

    it('supports relation-chain dot paths, fluent metadata builders, required dependencies, orderBy, authorizeEach, and rejects invalid relations', function (): void {
        e07T1CreateTables();

        $platform = E07T1Team::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Platform Core']);
        $foreignTeam = E07T1Team::query()->create(['tenant_id' => 'tenant-b', 'name' => 'Platform Foreign']);

        $allowed = E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'department_id' => 'eng', 'name' => 'Router', 'code' => 'RTR', 'team_id' => $platform->id]);
        E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'department_id' => 'eng', 'name' => 'Blocked', 'code' => 'BLK', 'team_id' => $platform->id]);
        E07T1Item::query()->create(['tenant_id' => 'tenant-b', 'department_id' => 'eng', 'name' => 'Foreign Router', 'code' => 'FRT', 'team_id' => $foreignTeam->id]);

        $provider = EloquentOptionProvider::for(E07T1Item::class)
            ->searchIn(['name', 'team.name'])
            ->valueUsing('code')
            ->labelUsing(static fn (Model $m): string => (string) $m->getAttribute('name'))
            ->descriptionUsing(static fn (Model $m): ?string => (string) $m->getAttribute('code'))
            ->iconUsing(static fn (Model $m): ?string => 'cpu')
            ->metaUsing(static fn (Model $m): array => ['dept' => $m->getAttribute('department_id')])
            ->groupUsing(static fn (Model $m): ?string => $m instanceof E07T1Item ? $m->team?->name : null)
            ->with(['team'])
            ->scope(static function (Builder $query, ?OptionContext $context): void {
                $query->where('tenant_id', $context?->tenantId);
            })
            ->dependency('department_id', 'department_id', required: true)
            ->orderBy('name', 'desc')
            ->authorizeEach(static fn (Model $m): bool => $m->getAttribute('code') !== 'BLK')
            ->maxPerPage(1);

        $ctxMissingDep = new OptionContext(tenantId: 'tenant-a');
        expect($provider->search(new OptionQuery(search: 'Platform', context: $ctxMissingDep))->items)->toBe([]);
        expect($provider->validateValues(['RTR'], $ctxMissingDep))->toBeFalse();

        $ctxEng = new OptionContext(tenantId: 'tenant-a', dependencies: ['department_id' => 'eng']);
        $found = $provider->search(new OptionQuery(search: 'Platform', perPage: 10, context: $ctxEng));
        expect($found->perPage)->toBe(1);
        expect($found->items)->toHaveCount(1);
        expect($found->items[0]->toArray())->toBe([
            'value' => 'RTR',
            'label' => 'Router',
            'description' => 'RTR',
            'group' => 'Platform Core',
            'meta' => ['dept' => 'eng'],
            'icon' => 'cpu',
        ]);

        expect($provider->validateValues(['RTR'], $ctxEng))->toBeTrue();
        expect($provider->validateValues(['BLK'], $ctxEng))->toBeFalse();
        expect($provider->validateValues(['FRT'], $ctxEng))->toBeFalse();
        expect($allowed->code)->toBe('RTR');

        expect(static fn () => EloquentOptionProvider::for(E07T1Item::class)->searchIn(['nonexistent.name']))
            ->toThrow(InvalidOptionProviderException::class);
    });

    it('resolves live EloquentOptionProvider instances in OptionsController with tenant scoping and rejects foreign-tenant values on validate', function (): void {
        e07T1CreateTables();

        $teamA = E07T1Team::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Platform Ops']);
        $teamB = E07T1Team::query()->create(['tenant_id' => 'tenant-b', 'name' => 'Platform Ops']);
        $itemA = E07T1Item::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Allowed', 'code' => 'OK-A', 'team_id' => $teamA->id]);
        $itemB = E07T1Item::query()->create(['tenant_id' => 'tenant-b', 'name' => 'Forbidden', 'code' => 'NO-B', 'team_id' => $teamB->id]);

        $user = TestUser::query()->create(['name' => 'Tenant User', 'email' => 'tenant-user@test.local']);
        FormBuilder::resolveTenantUsing(static fn (?Request $request = null): string => 'tenant-a');

        $form = new E07T1InstanceProviderForm;
        $allowlist = CapabilityAllowlistCollector::collect($form->resolvedSchema(), ['user' => $user]);
        expect($allowlist['allowedProviders'])->toBe([]);

        $token = $form->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-instance-provider/fields/item/options', [
                'search' => 'Platform',
            ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.value', $itemA->id)
            ->assertJsonPath('data.0.label', 'Allowed');

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-instance-provider/validate', [
                'item' => $itemB->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['item']);
    });

    it('uses Eloquent and eloquentScope for ScoutOptionProvider empty search, resolveSelected, and validateValues and flags missing eloquentScope in FormLinter', function (): void {
        e07T1CreateTables();

        $own = E07T1Article::query()->create(['tenant_id' => 'tenant-a', 'title' => 'Alpha Own']);
        $foreign = E07T1Article::query()->create(['tenant_id' => 'tenant-b', 'title' => 'Alpha Foreign']);
        E07T1Article::$staleIndexRecords = [$own, $foreign];

        $provider = ScoutOptionProvider::for(E07T1Article::class)
            ->query(static fn (object $builder, OptionContext $ctx): object => $builder)
            ->eloquentScope(static function (Builder $query, ?OptionContext $context): void {
                $query->where('tenant_id', $context?->tenantId);
            })
            ->labelUsing('title');

        $ctxA = new OptionContext(tenantId: 'tenant-a');

        // Empty search falls back to Eloquent without invoking Scout::search().
        $empty = $provider->search(new OptionQuery(search: '', context: $ctxA));
        expect(E07T1Article::$searchCalls)->toBe(0);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $empty->items))->toBe([$own->id]);

        // Non-empty search hits Scout (which deliberately includes stale foreign row).
        $scoutHits = $provider->search(new OptionQuery(search: 'Alpha', context: $ctxA));
        expect(E07T1Article::$searchCalls)->toBe(1);
        expect(count($scoutHits->items))->toBe(2);

        // resolveSelected and validateValues ALWAYS enforce Eloquent + eloquentScope().
        $resolved = $provider->resolveSelected([$own->id, $foreign->id], $ctxA);
        expect(array_map(static fn (OptionItem $i): string|int => $i->value, $resolved))->toBe([$own->id]);
        expect($provider->validateValues([$own->id], $ctxA))->toBeTrue();
        expect($provider->validateValues([$foreign->id], $ctxA))->toBeFalse();

        // FormLinter check for missing eloquentScope when query() is set.
        $linter = new FormLinter;
        $missingLint = $linter->lint(new E07T1ScoutMissingScopeForm, 'e07-t1-scout-missing');
        $missingRules = array_column($missingLint['diagnostics'], 'rule');
        expect($missingRules)->toContain('scout_missing_eloquent_scope');

        $scopedLint = $linter->lint(new E07T1ScoutScopedForm, 'e07-t1-scout-scoped');
        $scopedRules = array_column($scopedLint['diagnostics'], 'rule');
        expect($scopedRules)->not->toContain('scout_missing_eloquent_scope');
    });

    // -------------------------------------------------------------------------
    // 4. TreeSelect
    // -------------------------------------------------------------------------

    it('normalizes static cascading TreeSelect submissions for Leaves, Ancestors, and All strategies', function (TreeStoreStrategy $strategy, array $submitted, array $expected): void {
        $field = TreeSelect::make('regions')
            ->multiple()
            ->cascade()
            ->storeStrategy($strategy)
            ->options(e07T1StaticTree());

        $normalized = $field->normalizeWireValueWithContext($submitted, new NormalizationContext('regions'));
        expect($normalized)->toBe($expected);
    })->with([
        'Leaves expands branch' => [TreeStoreStrategy::Leaves, ['uk'], ['ldn', 'man']],
        'Leaves deduplicates overlap' => [TreeStoreStrategy::Leaves, ['uk', 'ldn', 'ldn'], ['ldn', 'man']],
        'Leaves expands root' => [TreeStoreStrategy::Leaves, ['eu'], ['ldn', 'man', 'par']],
        'Ancestors collapses full subtree' => [TreeStoreStrategy::Ancestors, ['ldn', 'man'], ['uk']],
        'Ancestors collapses parent + child' => [TreeStoreStrategy::Ancestors, ['uk', 'ldn'], ['uk']],
        'Ancestors collapses root' => [TreeStoreStrategy::Ancestors, ['ldn', 'man', 'par'], ['eu']],
        'Ancestors keeps partial subtree and collapses single-child branch' => [TreeStoreStrategy::Ancestors, ['ldn', 'par'], ['ldn', 'fr']],
        'All expands branch to descendants' => [TreeStoreStrategy::All, ['uk'], ['uk', 'ldn', 'man']],
        'All includes full ancestor when all leaves picked' => [TreeStoreStrategy::All, ['ldn', 'man'], ['uk', 'ldn', 'man']],
    ]);

    it('enforces TreeSelect compile guards for lazy+cascade, single-select cascade, non-tree lazy provider, and max_static_nodes', function (): void {
        // lazy() + cascade() defaults to Leaves -> compile error.
        $lazyDefault = TreeSelect::make('r1')
            ->multiple()
            ->cascade()
            ->lazy()
            ->remoteOptions(new E07T1RegionTreeProvider);
        expect(static fn () => $lazyDefault->toArray())->toThrow(InvalidFieldConfigurationException::class);

        $lazyLeaves = TreeSelect::make('r2')
            ->multiple()
            ->cascade()
            ->storeStrategy(TreeStoreStrategy::Leaves)
            ->lazy()
            ->remoteOptions(new E07T1RegionTreeProvider);
        expect(static fn () => $lazyLeaves->toArray())->toThrow(InvalidFieldConfigurationException::class);

        $lazyAll = TreeSelect::make('r3')
            ->multiple()
            ->cascade()
            ->storeStrategy(TreeStoreStrategy::All)
            ->lazy()
            ->remoteOptions(new E07T1RegionTreeProvider);
        expect(static fn () => $lazyAll->toArray())->toThrow(InvalidFieldConfigurationException::class);

        // lazy() + cascade() + Ancestors compiles cleanly.
        $lazyAncestors = TreeSelect::make('r4')
            ->multiple()
            ->cascade()
            ->storeStrategy(TreeStoreStrategy::Ancestors)
            ->lazy()
            ->remoteOptions(new E07T1RegionTreeProvider);
        expect($lazyAncestors->toArray()['tree']['storeStrategy'])->toBe('ancestors');

        // cascade() requires multiple().
        $singleCascade = TreeSelect::make('r5')->cascade()->options(e07T1StaticTree());
        expect(static fn () => $singleCascade->toArray())->toThrow(InvalidFieldConfigurationException::class);

        // lazy() requires TreeOptionProviderContract.
        $nonTreeLazy = TreeSelect::make('r6')->lazy()->remoteOptions(new E07T1FlatOptionProvider);
        expect(static fn () => $nonTreeLazy->toArray())->toThrow(InvalidFieldConfigurationException::class);

        // max_static_nodes limit.
        config()->set('form-builder.tree_select.max_static_nodes', 3);
        expect(static fn () => TreeSelect::make('r7')->options(e07T1StaticTree()))
            ->toThrow(InvalidFieldConfigurationException::class);
    });

    it('serves TreeSelect mode=children and mode=search via OptionsController with top-level tree keys and tenant scoping', function (): void {
        $user = TestUser::query()->create(['name' => 'Tree User', 'email' => 'tree@test.local']);
        FormBuilder::resolveTenantUsing(static fn (?Request $request = null): string => 'tenant-a');

        $token = E07T1TreeForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        // mode=children exposes hasChildren, selectable, and children at top level of each item.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-tree-form/fields/regions/options', [
                'mode' => 'children',
                'parent' => 'eu',
            ])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.value', 'uk')
            ->assertJsonPath('data.0.hasChildren', true)
            ->assertJsonPath('data.0.selectable', true)
            ->assertJsonPath('data.0.children.0.value', 'ldn')
            ->assertJsonPath('data.1.value', 'fr')
            ->assertJsonPath('data.1.hasChildren', false);

        // mode=search exposes top-level path array.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-tree-form/fields/regions/options', [
                'mode' => 'search',
                'search' => 'lon',
            ])
            ->assertOk()
            ->assertJsonPath('data.0.value', 'ldn')
            ->assertJsonPath('data.0.hasChildren', false)
            ->assertJsonPath('data.0.selectable', true)
            ->assertJsonPath('data.0.path', [
                ['value' => 'eu', 'label' => 'Europe'],
                ['value' => 'uk', 'label' => 'United Kingdom'],
            ]);

        // Tenant B receives empty children list (no cross-tenant leakage).
        FormBuilder::resolveTenantUsing(static fn (?Request $request = null): string => 'tenant-b');
        $tokenB = E07T1TreeForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $tokenB)
            ->postJson('/_form-builder/e07-t1-tree-form/fields/regions/options', [
                'mode' => 'children',
                'parent' => 'eu',
            ])
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // mode=children on a non-tree provider returns 422.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $tokenB)
            ->postJson('/_form-builder/e07-t1-tree-form/fields/flat/options', [
                'mode' => 'children',
                'parent' => 'eu',
            ])
            ->assertStatus(422);
    });

    it('rejects branch nodes on LeafOnly TreeSelect and unselectable nodes on Any TreeSelect', function (): void {
        $leafOnly = TreeSelect::make('region')
            ->selectable(TreeSelectable::LeafOnly)
            ->options(e07T1StaticTree());

        $validator = new FormValidator;
        $branchResult = $validator->validate([$leafOnly], ['region' => 'uk'], 'tree-leaf-test');
        expect($branchResult['valid'])->toBeFalse();
        expect($branchResult['errors'])->toHaveKey('region');
        expect($branchResult['errors']['region'][0])->toBe('This option cannot be selected.');

        $leafResult = $validator->validate([$leafOnly], ['region' => 'ldn'], 'tree-leaf-test');
        expect($leafResult['valid'])->toBeTrue();

        $withDisabledNode = TreeSelect::make('cat')
            ->selectable(TreeSelectable::Any)
            ->options([
                ['value' => 'header', 'label' => 'Header', 'selectable' => false, 'children' => [
                    ['value' => 'item', 'label' => 'Item'],
                ]],
            ]);
        $unselectableResult = $validator->validate([$withDisabledNode], ['cat' => 'header'], 'tree-unselectable-test');
        expect($unselectableResult['valid'])->toBeFalse();
        expect($unselectableResult['errors'])->toHaveKey('cat');
    });

    // -------------------------------------------------------------------------
    // 5. Calendar-Unit Fields
    // -------------------------------------------------------------------------

    it('enforces DurationInput compile guard when years or months are combined with Seconds storage', function (): void {
        $withMonths = DurationInput::make('d1')
            ->units(['months', 'days'])
            ->storeAs(DurationStorage::Seconds);
        expect(static fn () => $withMonths->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);

        $withYears = DurationInput::make('d2')
            ->units(['years', 'days'])
            ->storeAs(DurationStorage::Seconds);
        expect(static fn () => $withYears->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);

        $iso = DurationInput::make('d3')
            ->units(['years', 'months'])
            ->storeAs(DurationStorage::Iso8601)
            ->min('P1Y')
            ->max('P2Y');
        $iso->assertValidConfiguration();

        $inverted = DurationInput::make('d4')->min('P2D')->max('P1D');
        expect(static fn () => $inverted->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);
    });

    it('normalizes DurationInput wire values, respects Iso8601 normalizeOnBlur, enforces min/max bounds, and rejects invalid inputs', function (): void {
        $ctx = new NormalizationContext('estimated_effort');

        $secondsField = DurationInput::make('estimated_effort')
            ->units(['days', 'hours', 'minutes'])
            ->storeAs(DurationStorage::Seconds)
            ->min('PT15M')
            ->max('P30D');

        expect($secondsField->normalizeWireValueWithContext(['hours' => 1, 'minutes' => 30], $ctx))->toBe(5400);
        expect($secondsField->normalizeWireValueWithContext(['days' => 1, 'hours' => 2, 'minutes' => 30], $ctx))->toBe(95400);
        expect($secondsField->normalizeWireValueWithContext(null, $ctx))->toBeNull();
        expect($secondsField->normalizeWireValueWithContext(['hours' => -1], $ctx))->toBeInstanceOf(WireNormalizationFailure::class);
        expect($secondsField->normalizeWireValueWithContext(['hours' => 1_000_001], $ctx))->toBeInstanceOf(WireNormalizationFailure::class);
        expect($secondsField->normalizeWireValueWithContext(['fortnights' => 1], $ctx))->toBeInstanceOf(WireNormalizationFailure::class);
        expect($secondsField->toWireValue(5400, $ctx))->toBe(['days' => 0, 'hours' => 1, 'minutes' => 30]);

        $validator = new FormValidator;
        expect($validator->validate([$secondsField], ['estimated_effort' => ['minutes' => 10]], 'dur-test')['valid'])->toBeFalse();
        expect($validator->validate([$secondsField], ['estimated_effort' => ['days' => 31]], 'dur-test')['valid'])->toBeFalse();
        expect($validator->validate([$secondsField], ['estimated_effort' => ['hours' => 1, 'minutes' => 30]], 'dur-test')['valid'])->toBeTrue();

        $isoRaw = DurationInput::make('span')
            ->units(['hours', 'minutes'])
            ->storeAs(DurationStorage::Iso8601);
        expect($isoRaw->normalizeWireValueWithContext(['hours' => 1, 'minutes' => 90], $ctx))->toBe('PT1H90M');

        $isoNormalized = $isoRaw->normalizeOnBlur();
        expect($isoNormalized->normalizeWireValueWithContext(['hours' => 1, 'minutes' => 90], $ctx))->toBe('PT2H30M');

        $isoYearsMonths = DurationInput::make('term')
            ->units(['years', 'months'])
            ->storeAs(DurationStorage::Iso8601)
            ->min('P1Y')
            ->max('P2Y');
        expect($validator->validate([$isoYearsMonths], ['term' => ['years' => 1, 'months' => 6]], 'dur-ym')['valid'])->toBeTrue();
        expect($validator->validate([$isoYearsMonths], ['term' => ['months' => 6]], 'dur-ym')['valid'])->toBeFalse();
        expect($validator->validate([$isoYearsMonths], ['term' => ['years' => 3]], 'dur-ym')['valid'])->toBeFalse();
    });

    it('validates MonthPicker format, bounds, and invalid configuration', function (): void {
        $field = MonthPicker::make('start_month')
            ->minMonth('2024-01')
            ->maxMonth('2026-12');

        $validator = new FormValidator;
        expect($validator->validate([$field], ['start_month' => '2025-06'], 'month-test')['valid'])->toBeTrue();
        expect($validator->validate([$field], ['start_month' => '2023-12'], 'month-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['start_month' => '2027-01'], 'month-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['start_month' => '2025-13'], 'month-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['start_month' => '2025-6'], 'month-test')['valid'])->toBeFalse();

        expect(static fn () => MonthPicker::make('bad')->minMonth('2025-13'))->toThrow(InvalidFieldConfigurationException::class);
        $inverted = MonthPicker::make('inv')->minMonth('2026-01')->maxMonth('2025-01');
        expect(static fn () => $inverted->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);
    });

    it('validates YearPicker bounds, dynamic yearsBack/yearsForward, and invalid configuration', function (): void {
        $field = YearPicker::make('graduation_year')
            ->minYear(1950)
            ->maxYear(2030)
            ->descending();

        $validator = new FormValidator;
        expect($validator->validate([$field], ['graduation_year' => 2026], 'year-test')['valid'])->toBeTrue();
        expect($validator->validate([$field], ['graduation_year' => 1949], 'year-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['graduation_year' => 2031], 'year-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['graduation_year' => 'abc'], 'year-test')['valid'])->toBeFalse();
        expect($field->isDescending())->toBeTrue();

        $currentYear = (int) gmdate('Y');
        $dynamic = YearPicker::make('cohort')->yearsBack(10)->yearsForward(2);
        expect($dynamic->getMinYear())->toBe($currentYear - 10);
        expect($dynamic->getMaxYear())->toBe($currentYear + 2);

        $inverted = YearPicker::make('bad')->minYear(2030)->maxYear(2020);
        expect(static fn () => $inverted->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);
    });

    it('validates WeekPicker and IsoWeek including 2026-W53 valid and 2027-W53 invalid', function (): void {
        $rule = new IsoWeek;

        expect(Validator::make(['week' => '2026-W53'], ['week' => [$rule]])->passes())->toBeTrue();
        expect(Validator::make(['week' => '2027-W53'], ['week' => [$rule]])->fails())->toBeTrue();
        expect(Validator::make(['week' => '2027-W00'], ['week' => [$rule]])->fails())->toBeTrue();
        expect(Validator::make(['week' => '2027-W54'], ['week' => [$rule]])->fails())->toBeTrue();
        expect(Validator::make(['week' => '2027-5'], ['week' => [$rule]])->fails())->toBeTrue();

        $field = WeekPicker::make('rota_week')
            ->minWeek('2026-W50')
            ->maxWeek('2027-W10')
            ->showDateRange();

        $validator = new FormValidator;
        expect($validator->validate([$field], ['rota_week' => '2026-W53'], 'week-test')['valid'])->toBeTrue();
        expect($validator->validate([$field], ['rota_week' => '2027-W53'], 'week-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['rota_week' => '2026-W49'], 'week-test')['valid'])->toBeFalse();
        expect($validator->validate([$field], ['rota_week' => '2027-W11'], 'week-test')['valid'])->toBeFalse();

        $inverted = WeekPicker::make('inv')->minWeek('2027-W10')->maxWeek('2026-W50');
        expect(static fn () => $inverted->assertValidConfiguration())->toThrow(InvalidFieldConfigurationException::class);
        expect(static fn () => WeekPicker::make('bad_day')->firstDayOfWeek(7))->toThrow(InvalidFieldConfigurationException::class);
    });

    // -------------------------------------------------------------------------
    // 6. UnitNumberInput
    // -------------------------------------------------------------------------

    it('converts round-trip accurately across all 8 built-in unit dimensions', function (string $dimension, string $from, string $to, float $input, float $expected): void {
        $converted = UnitConverter::convert($input, $from, $to, $dimension);
        expect(abs($converted - $expected))->toBeLessThan(1e-9);

        $roundTrip = UnitConverter::convert($converted, $to, $from, $dimension);
        expect(abs($roundTrip - $input))->toBeLessThan(1e-9);
    })->with([
        'length' => ['length', 'in', 'mm', 12.0, 304.8],
        'mass' => ['mass', 'lb', 'kg', 10.0, 4.5359237],
        'volume' => ['volume', 'gal', 'l', 1.0, 3.785411784],
        'temperature' => ['temperature', 'C', 'F', 100.0, 212.0],
        'area' => ['area', 'ha', 'm2', 2.5, 25000.0],
        'speed' => ['speed', 'km/h', 'm/s', 36.0, 10.0],
        'data' => ['data', 'KiB', 'B', 4.0, 4096.0],
        'time' => ['time', 'h', 's', 1.5, 5400.0],
    ]);

    it('handles temperature offsets accurately including 0 C to 273.15 K, 212 F to 100 C, and -459.67 F valid', function (): void {
        expect(abs(UnitConverter::convert(0.0, 'C', 'K', 'temperature') - 273.15))->toBeLessThan(1e-9);
        expect(abs(UnitConverter::convert(212.0, 'F', 'C', 'temperature') - 100.0))->toBeLessThan(1e-9);
        expect(UnitConverter::isBelowAbsoluteZero(-459.67, 'F'))->toBeFalse();

        $field = UnitNumberInput::make('temp')
            ->dimension('temperature')
            ->units(['K', 'C', 'F'])
            ->storageUnit('K')
            ->storagePrecision(2);

        $ctx = new NormalizationContext('temp');
        expect($field->normalizeWireValueWithContext(['value' => '0', 'unit' => 'C'], $ctx))->toBe(273.15);
        expect($field->normalizeWireValueWithContext(['value' => '-459.67', 'unit' => 'F'], $ctx))->toBe(0.0);
    });

    it('rejects temperatures below 0 K with validation.unit.below_absolute_zero', function (string $value, string $unit): void {
        $field = UnitNumberInput::make('temp')
            ->dimension('temperature')
            ->units(['K', 'C', 'F'])
            ->storageUnit('K')
            ->storagePrecision(2);

        $failure = $field->normalizeWireValueWithContext(['value' => $value, 'unit' => $unit], new NormalizationContext('temp'));
        expect($failure)->toBeInstanceOf(WireNormalizationFailure::class);
        expect($failure->messageKey)->toBe('form-builder::validation.unit.below_absolute_zero');

        $result = (new FormValidator)->validate([$field], ['temp' => ['value' => $value, 'unit' => $unit]], 'temp-test');
        expect($result['valid'])->toBeFalse();
        expect($result['errors']['temp'][0])->toBe('Temperature cannot be below absolute zero.');
    })->with([
        'below zero K' => ['-0.01', 'K'],
        'below absolute zero C' => ['-273.16', 'C'],
        'below absolute zero F' => ['-459.68', 'F'],
    ]);

    it('formats UnitBounds validation errors in the submitted unit and supports UnitBounds::withSubmittedUnit', function (): void {
        $field = UnitNumberInput::make('parcel_length')
            ->dimension('length')
            ->units(['mm', 'cm', 'm', 'in'])
            ->storageUnit('mm')
            ->storagePrecision(0)
            ->min(1, 'cm')
            ->max(2, 'm');

        $validator = new FormValidator;

        $belowMinCm = $validator->validate([$field], ['parcel_length' => ['value' => '0.5', 'unit' => 'cm']], 'unit-bounds');
        expect($belowMinCm['valid'])->toBeFalse();
        expect($belowMinCm['errors']['parcel_length'][0])->toBe('Must be at least 1 cm.');

        $belowMinM = $validator->validate([$field], ['parcel_length' => ['value' => '0.005', 'unit' => 'm']], 'unit-bounds');
        expect($belowMinM['valid'])->toBeFalse();
        expect($belowMinM['errors']['parcel_length'][0])->toBe('Must be at least 0.01 m.');

        $aboveMaxM = $validator->validate([$field], ['parcel_length' => ['value' => '3', 'unit' => 'm']], 'unit-bounds');
        expect($aboveMaxM['valid'])->toBeFalse();
        expect($aboveMaxM['errors']['parcel_length'][0])->toBe('Must be at most 2 m.');

        $directRule = new UnitBounds(
            dimension: 'length',
            storageUnit: 'mm',
            allowedUnits: ['mm', 'cm', 'm'],
            minCanonical: 10,
            originalMinValue: 1,
            originalMinUnit: 'cm',
        );
        $withCm = $directRule->withSubmittedUnit('cm');
        expect($directRule->submittedUnit)->toBeNull();
        expect($withCm->submittedUnit)->toBe('cm');
        expect(Validator::make(['len' => 5], ['len' => [$withCm]])->errors()->first('len'))->toBe('Must be at least 1 cm.');
    });

    it('treats data units b and B case-sensitively and distinguishes SI KB from binary KiB', function (): void {
        expect(UnitConverter::convert(8.0, 'b', 'B', 'data'))->toBe(1.0);
        expect(UnitConverter::convert(1.0, 'B', 'b', 'data'))->toBe(8.0);
        expect(UnitConverter::convert(1.0, 'KB', 'B', 'data'))->toBe(1000.0);
        expect(UnitConverter::convert(1.0, 'KiB', 'B', 'data'))->toBe(1024.0);
        expect(UnitConverter::convert(1.0, 'KiB', 'b', 'data'))->toBe(8192.0);
    });

    it('rejects comma decimals, unoffered units, cross-dimension conversions, and applies storagePrecision rounding before bounds', function (): void {
        $field = UnitNumberInput::make('length')
            ->dimension('length')
            ->units(['mm', 'cm', 'in'])
            ->storageUnit('mm')
            ->storagePrecision(0)
            ->min(1, 'mm');

        $ctx = new NormalizationContext('length');

        // Comma decimal rejected server-side (must be dot-decimal).
        expect($field->normalizeWireValueWithContext(['value' => '12,5', 'unit' => 'cm'], $ctx))
            ->toBeInstanceOf(WireNormalizationFailure::class);

        // Unoffered unit rejected.
        expect($field->normalizeWireValueWithContext(['value' => '1', 'unit' => 'yd'], $ctx))
            ->toBeInstanceOf(WireNormalizationFailure::class);

        // 0.4 mm rounds to 0 under storagePrecision(0), which fails min(1, 'mm').
        expect($field->normalizeWireValueWithContext(['value' => '0.4', 'unit' => 'mm'], $ctx))->toBe(0);
        $roundedResult = (new FormValidator)->validate([$field], ['length' => ['value' => '0.4', 'unit' => 'mm']], 'unit-round');
        expect($roundedResult['valid'])->toBeFalse();

        // Cross-dimension conversion fails loudly.
        expect(static fn () => UnitConverter::convert(1.0, 'm', 'kg'))
            ->toThrow(InvalidFieldConfigurationException::class);
    });

    it('converts canonical values back to wire format respecting displayUnitFrom', function (): void {
        $field = UnitNumberInput::make('length')
            ->dimension('length')
            ->units(['mm', 'cm', 'in'])
            ->storageUnit('mm')
            ->displayUnit('cm')
            ->displayUnitFrom('system', ['metric' => 'cm', 'imperial' => 'in'])
            ->precision(['in' => 2, 'cm' => 1]);

        $imperialCtx = new NormalizationContext('length', ['system' => 'imperial']);
        expect($field->toWireValue(304.8, $imperialCtx))->toBe(['value' => 12.0, 'unit' => 'in']);

        $metricCtx = new NormalizationContext('length', []);
        expect($field->toWireValue(305, $metricCtx))->toBe(['value' => 30.5, 'unit' => 'cm']);
    });

    // -------------------------------------------------------------------------
    // 7. MorphToSelect
    // -------------------------------------------------------------------------

    it('returns 422 morph_type_invalid for missing, hidden, and undeclared types in OptionsController and omits hidden types from schema', function (): void {
        e07T1CreateTables();
        Relation::morphMap([
            'post' => E07T1Post::class,
            'video' => E07T1Video::class,
            'user' => TestUser::class,
        ], false);

        $post = E07T1Post::query()->create(['tenant_id' => 'tenant-a', 'title' => 'Hello Post']);
        $video = E07T1Video::query()->create(['tenant_id' => 'tenant-a', 'name' => 'Hello Video']);
        $regular = TestUser::query()->create(['name' => 'Member', 'email' => 'member@test.local', 'role' => 'user']);
        $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin@test.local', 'role' => 'admin']);

        FormBuilder::resolveTenantUsing(static fn (?Request $request = null): string => 'tenant-a');

        $regularProps = E07T1MorphForm::make()->toInertiaProps(e07T1RequestFor($regular));
        $regularSchema = $regularProps['schema'][0];
        expect(array_column($regularSchema['morph']['types'], 'key'))->toBe(['post']);

        $regularToken = $regularProps['contextToken'];

        // Missing type -> 422 morph_type_invalid
        $this->actingAs($regular)
            ->withHeader('X-Form-Context-Token', $regularToken)
            ->postJson('/_form-builder/e07-t1-morph-form/fields/commentable/options', [])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::MorphTypeInvalid->value);

        // Hidden type (canSee = false) -> 422 morph_type_invalid
        $this->actingAs($regular)
            ->withHeader('X-Form-Context-Token', $regularToken)
            ->postJson('/_form-builder/e07-t1-morph-form/fields/commentable/options', [
                'type' => 'video',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::MorphTypeInvalid->value);

        // Undeclared type (even though valid in Relation::morphMap) -> 422 morph_type_invalid
        $this->actingAs($regular)
            ->withHeader('X-Form-Context-Token', $regularToken)
            ->postJson('/_form-builder/e07-t1-morph-form/fields/commentable/options', [
                'type' => 'user',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::MorphTypeInvalid->value);

        // Visible type returns matching records.
        $this->actingAs($regular)
            ->withHeader('X-Form-Context-Token', $regularToken)
            ->postJson('/_form-builder/e07-t1-morph-form/fields/commentable/options', [
                'type' => 'post',
                'search' => 'Hello',
            ])
            ->assertOk()
            ->assertJsonPath('data.0.value', $post->id)
            ->assertJsonPath('data.0.label', 'Hello Post');

        // Admin can see and query video type.
        $adminProps = E07T1MorphForm::make()->toInertiaProps(e07T1RequestFor($admin));
        expect(array_column($adminProps['schema'][0]['morph']['types'], 'key'))->toBe(['post', 'video']);

        $this->actingAs($admin)
            ->withHeader('X-Form-Context-Token', $adminProps['contextToken'])
            ->postJson('/_form-builder/e07-t1-morph-form/fields/commentable/options', [
                'type' => 'video',
                'search' => 'Hello',
            ])
            ->assertOk()
            ->assertJsonPath('data.0.value', $video->id)
            ->assertJsonPath('data.0.label', 'Hello Video');
    });

    it('rejects undeclared morph types and out-of-scope tenant records during validation and flags missing morph map in FormLinter', function (): void {
        e07T1CreateTables();

        // Warn when morph keys are missing from Relation::morphMap().
        Relation::morphMap([], false);
        $lint = (new FormLinter)->lint(new E07T1MorphForm, 'e07-t1-morph-form');
        expect(array_column($lint['diagnostics'], 'rule'))->toContain('morph_map_missing');

        Relation::morphMap([
            'post' => E07T1Post::class,
            'video' => E07T1Video::class,
            'user' => TestUser::class,
        ], false);

        $ownPost = E07T1Post::query()->create(['tenant_id' => 'tenant-a', 'title' => 'Own Post']);
        $foreignPost = E07T1Post::query()->create(['tenant_id' => 'tenant-b', 'title' => 'Foreign Post']);
        $user = TestUser::query()->create(['name' => 'Submitter', 'email' => 'morph-sub@test.local', 'role' => 'user']);
        FormBuilder::resolveTenantUsing(static fn (?Request $request = null): string => 'tenant-a');

        $token = E07T1MorphForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        // Own-tenant post passes validation (guards against tenantId missing from authContext).
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-morph-form/validate', [
                'commentable' => ['type' => 'post', 'id' => $ownPost->id],
            ])
            ->assertNoContent();

        // Undeclared morph alias rejected.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-morph-form/validate', [
                'commentable' => ['type' => 'user', 'id' => $user->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commentable']);

        // Hidden type rejected.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-morph-form/validate', [
                'commentable' => ['type' => 'video', 'id' => 1],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commentable']);

        // Foreign-tenant post rejected via type provider scope.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/e07-t1-morph-form/validate', [
                'commentable' => ['type' => 'post', 'id' => $foreignPost->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commentable']);
    });

    it('maps legacy morph types via typeAliases and lazily resolves MorphReference', function (): void {
        e07T1CreateTables();
        Relation::morphMap([
            'post' => E07T1Post::class,
            'video' => E07T1Video::class,
        ], false);

        $post = E07T1Post::query()->create(['tenant_id' => 'tenant-a', 'title' => 'Aliased Post']);

        $field = MorphToSelect::make('commentable')
            ->types([
                Type::make(E07T1Post::class)->label('Post')->titleAttribute('title'),
            ])
            ->typeAliases(['App\\Models\\LegacyPost' => 'post']);

        expect($field->canonicalizeType('App\\Models\\LegacyPost'))->toBe('post');
        expect($field->resolveType('App\\Models\\LegacyPost')?->getMorphKey())->toBe('post');

        $reference = $field->toMorphReference(['type' => 'App\\Models\\LegacyPost', 'id' => $post->id]);
        expect($reference)->toBeInstanceOf(MorphReference::class);
        expect($reference->type)->toBe('post');
        expect($reference->id)->toBe($post->id);
        expect($reference->isLoaded())->toBeFalse();

        $resolved = $reference->model();
        expect($reference->isLoaded())->toBeTrue();
        expect($resolved)->toBeInstanceOf(E07T1Post::class);
        expect($resolved?->getKey())->toBe($post->id);

        $result = (new FormValidator)->validate(
            [$field],
            ['commentable' => ['type' => 'App\\Models\\LegacyPost', 'id' => $post->id]],
            'morph-alias-test',
        );
        expect($result['valid'])->toBeTrue();
    });

    it('associates the selected target via MorphToSelect::relationship during EloquentPersister persistence', function (): void {
        e07T1CreateTables();
        Relation::morphMap([
            'post' => E07T1Post::class,
            'video' => E07T1Video::class,
        ], false);

        $post = E07T1Post::query()->create(['tenant_id' => 'tenant-a', 'title' => 'Target Post']);
        $comment = new E07T1Comment(['body' => 'Great read']);
        $form = new E07T1MorphForm;

        $persisted = app(EloquentPersister::class)->persist(
            record: $comment,
            data: ['commentable' => ['type' => 'post', 'id' => $post->id]],
            schema: $form->resolvedSchema(),
            state: ['commentable' => ['type' => 'post', 'id' => $post->id]],
            context: ['tenantId' => 'tenant-a'],
        );

        $fresh = $persisted->fresh();
        expect($fresh?->getAttribute('commentable_type'))->toBe('post');
        expect($fresh?->getAttribute('commentable_id'))->toBe($post->id);
    });

    // -------------------------------------------------------------------------
    // 8. ContextualNormalizesWireValue & Precognition Response
    // -------------------------------------------------------------------------

    it('returns HTTP 200 with normalized map and Precognition-Success header when ContextualNormalizesWireValue changes a value and 204 otherwise', function (): void {
        $user = TestUser::query()->create(['name' => 'Precog User', 'email' => 'precog@test.local']);
        $token = E07T1NormForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'code' => '  hello  ',
            ])
            ->assertOk()
            ->assertHeader('Precognition', 'true')
            ->assertHeader('Precognition-Success', 'true')
            ->assertJson(['normalized' => ['code' => 'HELLO']]);

        $unchangedResponse = $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'code' => 'HELLO',
            ]);
        $unchangedResponse->assertNoContent();
        $unchangedResponse->assertHeader('Precognition', 'true');
        $unchangedResponse->assertHeader('Precognition-Success', 'true');

        // Direct PrecognitionResponse contract check.
        $direct200 = PrecognitionResponse::make(Request::create('/validate', 'POST'), [
            'data' => ['code' => 'ABC'],
            'errors' => [],
            'valid' => true,
            'normalized' => ['code' => 'ABC'],
        ]);
        expect($direct200->getStatusCode())->toBe(200);
        expect($direct200->headers->get('Precognition-Success'))->toBe('true');

        $direct204 = PrecognitionResponse::make(Request::create('/validate', 'POST'), [
            'data' => ['code' => 'ABC'],
            'errors' => [],
            'valid' => true,
        ]);
        expect($direct204->getStatusCode())->toBe(204);
        expect($direct204->headers->get('Precognition-Success'))->toBe('true');
    });

    it('returns 422 when ContextualNormalizesWireValue returns WireNormalizationFailure and propagates NormalizationContext metadata', function (): void {
        $user = TestUser::query()->create(['name' => 'Fail User', 'email' => 'fail-norm@test.local']);
        $token = E07T1NormForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];
        app()->setLocale('de');

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'code' => 'INVALID',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        expect(E07T1ContextualField::$lastContext)->toBeInstanceOf(NormalizationContext::class);
        expect(E07T1ContextualField::$lastContext?->fieldPath)->toBe('code');
        expect(E07T1ContextualField::$lastContext?->locale)->toBe('de');
    });

    it('keeps Wave 4A NormalizesWireValue backwards-compatible without emitting normalized response key', function (): void {
        $user = TestUser::query()->create(['name' => 'BC User', 'email' => 'bc-norm@test.local']);
        $token = E07T1NormForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        $response = $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'legacy' => '  LEGACY  ',
            ]);
        $response->assertNoContent();
        $response->assertHeader('Precognition-Success', 'true');

        $result = (new FormValidator)->validate(
            [E07T1LegacyNormalizerField::make('legacy')->label('Legacy')],
            ['legacy' => '  LEGACY  '],
            'legacy-norm-test',
        );
        expect($result['valid'])->toBeTrue();
        expect($result['data']['legacy'])->toBe('legacy');
        expect(array_key_exists('normalized', $result))->toBeFalse();
    });

    it('normalizes UnitNumberInput through Precognition validate endpoint returning 200 normalized and rejects below 0 K with 422', function (): void {
        $user = TestUser::query()->create(['name' => 'Unit User', 'email' => 'unit-precog@test.local']);
        $token = E07T1NormForm::make()->toInertiaProps(e07T1RequestFor($user))['contextToken'];

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'parcel_length' => ['value' => '12', 'unit' => 'in'],
            ])
            ->assertOk()
            ->assertHeader('Precognition-Success', 'true')
            ->assertJson(['normalized' => ['parcel_length' => 305]]);

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->withHeader('Precognition', 'true')
            ->postJson('/_form-builder/e07-t1-norm-form/validate', [
                'temp' => ['value' => '-5', 'unit' => 'K'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['temp']);
    });
}
