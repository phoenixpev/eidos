<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;

final class VerifyEnvelopeCommand extends Command
{
    protected $signature = 'form-builder:verify-envelope
        {id : Signing envelope ULID to verify}
        {--tenant= : Optional tenant scope filter}';

    protected $description = 'Verify the HKDF-HMAC-SHA256 hash chain integrity of a signing envelope audit trail';

    public function handle(SigningAuditLog $auditLog): int
    {
        $rawId = $this->argument('id');
        $envelopeId = is_string($rawId) ? trim($rawId) : '';
        if ($envelopeId === '') {
            $this->error('A signing envelope ID is required.');

            return self::FAILURE;
        }

        $query = FormSigningEnvelope::query()->withoutTenantScope()->whereKey($envelopeId);

        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenantId = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException) {
                $this->error("Invalid --tenant identifier [{$rawTenant}].");

                return self::FAILURE;
            }

            $tenantId === null ? $query->whereNull('tenant_id') : $query->where('tenant_id', $tenantId);
        }

        $envelope = $query->first();
        if (! $envelope instanceof FormSigningEnvelope) {
            $this->error("Signing envelope [{$envelopeId}] was not found.");

            return self::FAILURE;
        }

        $result = $auditLog->verify($envelope);
        if (! $result['valid']) {
            $broken = $result['brokenEventId'] !== null ? " at event #{$result['brokenEventId']}" : '';
            $reason = $result['reason'] ?? 'unknown_error';
            $this->error("Envelope [{$envelope->id}] audit chain verification FAILED{$broken} ({$reason}).");

            return self::FAILURE;
        }

        $this->info("Envelope [{$envelope->id}] audit chain verified ({$result['eventCount']} event(s)).");

        return self::SUCCESS;
    }
}
