<?php

declare(strict_types=1);

namespace Eidos\Forms\Database\Factories;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\RandomReferenceGenerator;
use Eidos\Forms\Submissions\ReferenceContext;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FormSubmission>
 */
final class FormSubmissionFactory extends Factory
{
    protected $model = FormSubmission::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $now = CarbonImmutable::now('UTC');
        $reference = (new RandomReferenceGenerator)->generate(
            new ReferenceContext(
                formKey: 'example-form',
                tenantId: null,
                prefix: 'FB',
                attempt: 0,
            ),
        );

        return [
            'tenant_id' => null,
            'reference' => $reference,
            'form_key' => 'example-form',
            'form_class' => null,
            'form_version' => 1,
            'schema_hash' => hash('sha256', 'example-form:v1'),
            'status' => 'submitted',
            'processing_status' => 'completed',
            'workflow' => null,
            'workflow_stage' => null,
            'workflow_round' => 1,
            'workflow_state' => null,
            'stage_entered_at' => null,
            'stage_due_at' => null,
            'sla_breached_at' => null,
            'closed_at' => null,
            'submitter_type' => null,
            'submitter_id' => null,
            'guest_email' => null,
            'guest_email_hash' => null,
            'subject_type' => null,
            'subject_id' => null,
            'payload' => [],
            'display_snapshot' => null,
            'index_data' => null,
            'search_text' => null,
            'locale' => 'en',
            'idempotency_key' => null,
            'meta' => ['source' => 'web'],
            'release_at' => null,
            'submitted_at' => $now,
            'processed_at' => $now,
            'editable_until' => null,
            'edit_token_version' => 1,
            'edit_count' => 0,
            'last_edited_at' => null,
            'lock_version' => 0,
            'transient' => false,
            'anonymised_at' => null,
            'retention_due_at' => null,
            'privacy_purged_fields' => null,
        ];
    }

    public function completed(): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'completed',
            'processed_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    public function processing(): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'processing',
            'processed_at' => null,
        ]);
    }

    public function pending(?CarbonImmutable $releaseAt = null): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'pending',
            'release_at' => $releaseAt ?? CarbonImmutable::now('UTC')->addSeconds(10),
            'processed_at' => null,
        ]);
    }

    public function queued(): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'queued',
            'processed_at' => null,
        ]);
    }

    public function failed(): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'failed',
            'processed_at' => null,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(static fn (): array => [
            'processing_status' => 'cancelled',
            'idempotency_key' => null,
            'payload' => null,
            'processed_at' => null,
        ]);
    }

    public function transient(): static
    {
        return $this->state(static fn (): array => [
            'transient' => true,
        ]);
    }

    public function forForm(string $formKey, ?string $formClass = null, int $version = 1): static
    {
        return $this->state(static fn (): array => [
            'form_key' => $formKey,
            'form_class' => $formClass,
            'form_version' => $version,
        ]);
    }

    public function forTenant(int|string|null $tenantId): static
    {
        $normalized = TenantContext::normalize($tenantId);

        return $this->state(static fn (): array => [
            'tenant_id' => $normalized,
        ]);
    }

    public function withReference(string $reference): static
    {
        return $this->state(static fn (): array => [
            'reference' => strtoupper(trim($reference)),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function withPayload(?array $payload): static
    {
        return $this->state(static fn (): array => [
            'payload' => $payload,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $indexData
     */
    public function withIndexData(?array $indexData, ?string $searchText = null): static
    {
        return $this->state(static fn (): array => [
            'index_data' => $indexData,
            'search_text' => $searchText,
        ]);
    }

    public function withStatus(string $status): static
    {
        return $this->state(static fn (): array => [
            'status' => $status,
        ]);
    }

    public function withGuestEmail(string $email): static
    {
        $normalized = trim($email);
        $blindIndexKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
        $hash = hash_hmac('sha256', 'type:guest_email:'.Str::lower($normalized), $blindIndexKey);

        return $this->state(static fn (): array => [
            'guest_email' => $normalized,
            'guest_email_hash' => $hash,
        ]);
    }

    public function anonymised(): static
    {
        return $this->state(static fn (): array => [
            'payload' => null,
            'display_snapshot' => null,
            'guest_email' => null,
            'guest_email_hash' => null,
            'index_data' => null,
            'search_text' => null,
            'anonymised_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
