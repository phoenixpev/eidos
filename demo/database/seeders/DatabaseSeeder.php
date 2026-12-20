<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\DemoCity;
use App\Models\DemoCountry;
use App\Models\DemoLineItem;
use App\Models\DemoProject;
use App\Models\DemoRegion;
use App\Models\DemoTag;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $demoUser = User::query()->updateOrCreate(
            ['email' => 'alex@eidos.dev'],
            [
                'name' => 'Alex Rivera',
                'password' => Hash::make('demo-password-not-for-prod'),
                'email_verified_at' => now(),
            ],
        );

        $geo = [
            'GB' => [
                'name' => 'United Kingdom',
                'currency' => 'GBP',
                'regions' => [
                    'ENG' => ['name' => 'England', 'cities' => [['London', 'SW1A 1AA', 8982000], ['Manchester', 'M1 1AE', 553230], ['Bristol', 'BS1 4TR', 467099]]],
                    'SCT' => ['name' => 'Scotland', 'cities' => [['Edinburgh', 'EH1 1YZ', 524930], ['Glasgow', 'G1 1XQ', 635640]]],
                    'WLS' => ['name' => 'Wales', 'cities' => [['Cardiff', 'CF10 1EP', 366903], ['Swansea', 'SA1 3SN', 246563]]],
                ],
            ],
            'US' => [
                'name' => 'United States',
                'currency' => 'USD',
                'regions' => [
                    'CA' => ['name' => 'California', 'cities' => [['San Francisco', '94102', 873965], ['Los Angeles', '90012', 3898747], ['San Diego', '92101', 1386932]]],
                    'NY' => ['name' => 'New York', 'cities' => [['New York City', '10007', 8804190], ['Buffalo', '14202', 278349]]],
                    'TX' => ['name' => 'Texas', 'cities' => [['Austin', '78701', 961855], ['Houston', '77002', 2304580]]],
                ],
            ],
            'DE' => [
                'name' => 'Germany',
                'currency' => 'EUR',
                'regions' => [
                    'BE' => ['name' => 'Berlin', 'cities' => [['Berlin', '10117', 3677472]]],
                    'BY' => ['name' => 'Bavaria', 'cities' => [['Munich', '80331', 1488202], ['Nuremberg', '90403', 518370]]],
                    'HH' => ['name' => 'Hamburg', 'cities' => [['Hamburg', '20095', 1853935]]],
                ],
            ],
        ];

        $countryModels = [];
        $regionModels = [];
        $cityModels = [];

        foreach ($geo as $code => $countryData) {
            $country = DemoCountry::query()->updateOrCreate(
                ['id' => $code],
                [
                    'code' => $code,
                    'name' => $countryData['name'],
                    'currency' => $countryData['currency'],
                ],
            );
            $countryModels[$code] = $country;

            foreach ($countryData['regions'] as $regionCode => $regionData) {
                $region = DemoRegion::query()->updateOrCreate(
                    ['country_id' => $country->id, 'code' => $regionCode],
                    ['name' => $regionData['name']],
                );
                $regionModels["{$code}.{$regionCode}"] = $region;

                foreach ($regionData['cities'] as [$cityName, $postalCode, $population]) {
                    $city = DemoCity::query()->updateOrCreate(
                        ['region_id' => $region->id, 'name' => $cityName],
                        ['postal_code' => $postalCode, 'population' => $population],
                    );
                    $cityModels["{$code}.{$regionCode}.{$cityName}"] = $city;
                }
            }
        }

        $tagSeeds = [
            ['name' => 'Design System', 'slug' => 'design-system', 'color' => 'indigo', 'description' => 'Reusable tokens, typography, and component primitives.'],
            ['name' => 'Accessibility', 'slug' => 'accessibility', 'color' => 'emerald', 'description' => 'WCAG 2.2 AA contrast, focus, and ARIA support.'],
            ['name' => 'Laravel 12', 'slug' => 'laravel-12', 'color' => 'rose', 'description' => 'Schema-driven server validation and Eloquent persistence.'],
            ['name' => 'Inertia v2', 'slug' => 'inertia-v2', 'color' => 'violet', 'description' => 'Native Precognition and scoped error bags.'],
            ['name' => 'Vue 3', 'slug' => 'vue-3', 'color' => 'teal', 'description' => 'Composition API, TypeScript, and SSR-safe IDs.'],
            ['name' => 'Tailwind v4', 'slug' => 'tailwind-v4', 'color' => 'sky', 'description' => 'OKLCH semantic variables and static class maps.'],
            ['name' => 'Remote Data', 'slug' => 'remote-data', 'color' => 'amber', 'description' => 'Abortable paginated option providers with pinning.'],
            ['name' => 'Security', 'slug' => 'security', 'color' => 'slate', 'description' => 'Encrypted context tokens and server-side pruning.'],
        ];

        $tagIds = [];
        foreach ($tagSeeds as $tagData) {
            $tag = DemoTag::query()->updateOrCreate(
                ['slug' => $tagData['slug']],
                [
                    'name' => $tagData['name'],
                    'color' => $tagData['color'],
                    'description' => $tagData['description'],
                ],
            );
            $tagIds[] = $tag->id;
        }

        $project = DemoProject::query()->updateOrCreate(
            ['code' => 'EID-2026-01'],
            [
                'user_id' => $demoUser->id,
                'name' => 'Eidos Form Platform Rollout',
                'status' => 'active',
                'description' => 'Phase 1 launch covering schema serialization, Precognition validation, drafts, autosave, and accessible Reka UI components.',
                'country_id' => $countryModels['GB']->id,
                'region_id' => $regionModels['GB.ENG']->id,
                'city_id' => $cityModels['GB.ENG.London']->id,
                'budget_cents' => 4500000,
                'start_date' => '2026-12-01',
                'end_date' => '2027-03-31',
                'priority' => 'high',
                'is_featured' => true,
                'metadata' => ['sponsor' => 'Platform Engineering', 'quarter' => 'Q1-2027'],
                'version' => 1,
            ],
        );

        $project->tags()->sync(array_slice($tagIds, 0, 3));

        if ($project->lineItems()->count() === 0) {
            $items = [
                ['title' => 'Core Schema Engine', 'category' => 'engineering', 'quantity' => 1, 'unit_price_cents' => 2000000, 'allocation_percent' => 45, 'notes' => 'PHP AST evaluator and serializer.', 'sort_order' => 0],
                ['title' => 'Accessible Vue Kit', 'category' => 'design', 'quantity' => 1, 'unit_price_cents' => 1500000, 'allocation_percent' => 35, 'notes' => '26 Tier 1 fields on Reka UI v2.', 'sort_order' => 1],
                ['title' => 'QA & Security Audit', 'category' => 'qa', 'quantity' => 1, 'unit_price_cents' => 1000000, 'allocation_percent' => 20, 'notes' => 'Precognition, uploads, and context tokens.', 'sort_order' => 2],
            ];

            foreach ($items as $item) {
                DemoLineItem::query()->create([
                    'project_id' => $project->id,
                    ...$item,
                ]);
            }
        }
    }
}
