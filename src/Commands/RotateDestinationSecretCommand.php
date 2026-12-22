<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Events\DestinationSecretRotated;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;

final class RotateDestinationSecretCommand extends Command
{
    protected $signature = 'form-builder:destinations:rotate-secret
        {key : Endpoint key to rotate}
        {--overlap=24 : Overlap window in hours (1-168)}
        {--tenant= : Optional tenant identifier}';

    protected $description = 'Rotate a database-managed destination endpoint signing secret with a dual-signature overlap window';

    public function handle(): int
    {
        $rawKey = $this->argument('key');
        if (! is_string($rawKey) || trim($rawKey) === '') {
            $this->error('Endpoint key is required.');

            return self::FAILURE;
        }

        $key = trim($rawKey);
        $rawOverlap = $this->option('overlap');
        $overlap = is_numeric($rawOverlap) ? (int) $rawOverlap : 24;
        if ($overlap < 1 || $overlap > 168) {
            $this->error('The --overlap option must be between 1 and 168 hours.');

            return self::FAILURE;
        }

        $rawTenant = $this->option('tenant');
        $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? TenantContext::normalize($rawTenant) : null;
        $scopeHash = ScopeHash::make($tenantId, 'endpoint', $key, null);

        /** @var FormDestinationEndpoint|null $endpoint */
        $endpoint = FormDestinationEndpoint::query()->where('scope_hash', $scopeHash)->first();
        if ($endpoint === null) {
            $this->error("Endpoint [{$key}] was not found.");

            return self::FAILURE;
        }

        if ($endpoint->source !== 'database') {
            $this->error("Endpoint [{$key}] is config-managed. Rotate its secret via environment variables.");

            return self::FAILURE;
        }

        $newSecret = 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $previousExpiresAt = CarbonImmutable::now('UTC')->addHours($overlap);

        $endpoint->previous_secret = $endpoint->secret;
        $endpoint->previous_secret_expires_at = $previousExpiresAt;
        $endpoint->secret = $newSecret;
        $endpoint->save();

        Event::dispatch(new DestinationSecretRotated($endpoint, $previousExpiresAt));

        $this->line("New signing secret (shown once — store it securely): {$newSecret}");
        $this->info("Previous secret remains valid until {$previousExpiresAt->toIso8601ZuluString()}.");

        return self::SUCCESS;
    }
}
