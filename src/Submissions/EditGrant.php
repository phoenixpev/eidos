<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Eidos\Forms\Events\Submissions\SubmissionEditLinksRevoked;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use SensitiveParameter;

final readonly class EditGrant
{
    public function __construct(
        public string $submissionId,
        public int $tokenVersion,
        public int $expiresAt,
        public bool $guest = true,
        public ?string $viewerType = null,
        public ?string $viewerId = null,
    ) {}

    public static function fromSubmission(
        FormSubmission $submission,
        bool $guest = true,
        ?Authenticatable $viewer = null,
        ?CarbonImmutable $expiresAt = null,
    ): self {
        $viewerType = null;
        $viewerId = null;

        if ($viewer !== null) {
            $identity = AbilityApproverResolver::actorIdentity($viewer);
            $viewerType = $identity['type'];
            $viewerId = $identity['id'] !== '' ? $identity['id'] : null;
        }

        $expiry = $expiresAt ?? $submission->editable_until ?? CarbonImmutable::now('UTC')->addHour();

        return new self(
            submissionId: $submission->id,
            tokenVersion: $submission->edit_token_version,
            expiresAt: $expiry->setTimezone('UTC')->getTimestamp(),
            guest: $guest,
            viewerType: $viewerType,
            viewerId: $viewerId,
        );
    }

    /**
     * Hydrate and strictly validate an EditGrant from a verified context token.
     *
     * @throws FormBuilderException
     */
    public static function fromContextToken(
        ContextTokenPayload $payload,
        FormSubmission $submission,
        ?Authenticatable $viewer = null,
    ): self {
        if ($payload->submissionId === null || ! hash_equals($submission->id, $payload->submissionId)) {
            throw new FormBuilderException(
                message: 'The edit grant does not match this submission.',
                errorCode: FormErrorCode::EditGrantInvalid->value,
                statusCode: 403,
            );
        }

        if ($payload->editGrant === null || $payload->editGrant !== $submission->edit_token_version) {
            throw new FormBuilderException(
                message: 'The edit grant is no longer valid.',
                errorCode: FormErrorCode::EditGrantInvalid->value,
                statusCode: 403,
            );
        }

        if ($payload->expiresAt < CarbonImmutable::now('UTC')->getTimestamp()) {
            throw new FormBuilderException(
                message: 'The edit grant has expired.',
                errorCode: FormErrorCode::EditGrantInvalid->value,
                statusCode: 403,
            );
        }

        $viewerType = null;
        $viewerId = null;
        if ($viewer !== null) {
            $identity = AbilityApproverResolver::actorIdentity($viewer);
            $viewerType = $identity['type'];
            $viewerId = $identity['id'] !== '' ? $identity['id'] : null;
        }

        return new self(
            submissionId: $submission->id,
            tokenVersion: $payload->editGrant,
            expiresAt: $payload->expiresAt,
            guest: $viewer === null,
            viewerType: $viewerType,
            viewerId: $viewerId,
        );
    }

    public function isValidFor(FormSubmission $submission, ?CarbonImmutable $now = null): bool
    {
        $current = $now ?? CarbonImmutable::now('UTC');

        return hash_equals($submission->id, $this->submissionId)
            && $this->tokenVersion === $submission->edit_token_version
            && $this->expiresAt >= $current->getTimestamp();
    }

    /**
     * Assert that the submission is currently editable under this grant.
     *
     * @param  list<string>  $allowedStatuses
     *
     * @throws FormBuilderException
     */
    public function assertValidFor(
        FormSubmission $submission,
        array $allowedStatuses = ['submitted', 'changes_requested'],
        bool $hasActiveEnvelope = false,
        ?CarbonImmutable $now = null,
    ): void {
        $current = $now ?? CarbonImmutable::now('UTC');

        if ($submission->processing_status !== 'completed') {
            throw new FormBuilderException(
                message: 'This submission has not finished processing.',
                errorCode: FormErrorCode::SubmissionNotProcessed->value,
                statusCode: 422,
            );
        }

        if (! hash_equals($submission->id, $this->submissionId) || $this->tokenVersion !== $submission->edit_token_version) {
            throw new FormBuilderException(
                message: 'This link has expired.',
                errorCode: FormErrorCode::EditLinkInvalid->value,
                statusCode: 403,
            );
        }

        if ($submission->editable_until === null || $current->greaterThanOrEqualTo($submission->editable_until) || $current->getTimestamp() > $this->expiresAt) {
            throw new FormBuilderException(
                message: 'The edit window for this submission has closed.',
                errorCode: FormErrorCode::EditWindowClosed->value,
                statusCode: 410,
            );
        }

        if ($hasActiveEnvelope) {
            throw new FormBuilderException(
                message: 'This submission is locked while signing is in progress.',
                errorCode: FormErrorCode::SubmissionLocked->value,
                statusCode: 409,
                details: ['reason' => FormErrorCode::SigningInProgress->value],
            );
        }

        if (! in_array($submission->status, $allowedStatuses, true)) {
            throw new FormBuilderException(
                message: 'This submission can no longer be edited in its current state.',
                errorCode: FormErrorCode::SubmissionLocked->value,
                statusCode: 409,
                details: ['status' => $submission->status],
            );
        }
    }

    public static function issueSignedEditUrl(
        FormSubmission $submission,
        CarbonInterface $expires,
        string $routeName = 'form-builder.submissions.edit',
    ): string {
        return URL::temporarySignedRoute($routeName, $expires, [
            'formKey' => $submission->form_key,
            'submission' => $submission->id,
            'v' => $submission->edit_token_version,
        ]);
    }

    public static function issueSignedViewUrl(
        FormSubmission $submission,
        CarbonInterface $expires,
        string $routeName = 'form-builder.submissions.view',
    ): string {
        return URL::temporarySignedRoute($routeName, $expires, [
            'formKey' => $submission->form_key,
            'submission' => $submission->id,
            'v' => $submission->edit_token_version,
        ]);
    }

    public static function verifySignature(
        Request $request,
        FormSubmission $submission,
        #[SensitiveParameter] ?string $providedVersion = null,
    ): bool {
        if (! URL::hasValidSignature($request)) {
            return false;
        }

        $rawVersion = $providedVersion ?? $request->query('v');
        if (! is_string($rawVersion) && ! is_int($rawVersion)) {
            return false;
        }

        $version = (string) $rawVersion;

        return hash_equals((string) $submission->edit_token_version, $version);
    }

    public static function isAuthenticatedOwner(FormSubmission $submission, ?Authenticatable $user): bool
    {
        if ($user === null || $submission->submitter_type === null || $submission->submitter_id === null || $submission->submitter_id === '') {
            return false;
        }

        $identity = AbilityApproverResolver::actorIdentity($user);

        return $identity['id'] !== ''
            && hash_equals($submission->submitter_type, $identity['type'])
            && hash_equals($submission->submitter_id, $identity['id']);
    }

    /**
     * Atomically revoke all outstanding edit and version-bound view links.
     */
    public static function revokeAll(FormSubmission $submission): FormSubmission
    {
        /** @var FormSubmission $updated */
        $updated = DB::transaction(static function () use ($submission): FormSubmission {
            $locked = FormSubmission::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($submission->id)
                ->lockForUpdate()
                ->firstOrFail();

            $newVersion = $locked->edit_token_version + 1;
            $locked->edit_token_version = $newVersion;
            $locked->editable_until = null;
            $locked->save();

            return $locked;
        });

        $container = IlluminateContainer::getInstance();
        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(
                new SubmissionEditLinksRevoked($updated, $updated->edit_token_version),
            );
        }

        return $updated;
    }

    /**
     * @return array{submissionId: string, editGrant: int}
     */
    public function toClaims(): array
    {
        return [
            'submissionId' => $this->submissionId,
            'editGrant' => $this->tokenVersion,
        ];
    }
}
