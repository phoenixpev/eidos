<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\SubjectIndexer;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\PrivacyMap;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Eidos\Forms\Privacy\Sensitivity;
use Illuminate\Support\Facades\Facade;

/**
 * @method static PrivacyManager registerCategories(string $enumClass)
 * @method static PiiCategoryContract resolveCategory(string $key)
 * @method static array<string, PiiCategoryContract> categories()
 * @method static PrivacyManager registerResource(RetainableResourceContract|SubjectDataResourceContract $resource)
 * @method static array<string, RetainableResourceContract> retainableResources()
 * @method static RetainableResourceContract|null retainableResource(string $name)
 * @method static array<string, SubjectDataResourceContract> subjectResources()
 * @method static SubjectDataResourceContract|null subjectResource(string $name)
 * @method static PrivacyManager anonymiseUsing(PiiCategoryContract $category, Closure $callback)
 * @method static Closure|null getAnonymiserForCategory(PiiCategoryContract|string $category)
 * @method static PrivacyManager resolveDefaultsUsing((Closure(FieldContract, Sensitivity, list<PiiCategoryContract>): array<string, mixed>)|null $callback)
 * @method static PrivacyManager normaliseIdentifierUsing(string $type, Closure $callback)
 * @method static PrivacyManager authorizeRevealUsing((Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null $callback)
 * @method static PrivacyMap map()
 * @method static PrivacyDefaultsResolver defaultsResolver()
 * @method static LegalHoldService legalHolds()
 * @method static RetentionRunner retention()
 * @method static DsrService requests()
 * @method static SubjectIndexer indexer()
 * @method static SubjectNormalizer normalizer()
 * @method static RevealService reveal()
 *
 * @see PrivacyManager
 */
final class Privacy extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PrivacyManager::class;
    }
}
