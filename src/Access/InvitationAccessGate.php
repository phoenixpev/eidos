<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use DateTimeInterface;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Contracts\FormAccessGateContract;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use JsonException;

final class InvitationAccessGate implements FormAccessGateContract
{
    public const GATE_KEY = 'invitation';

    private ?string $landingRouteName = null;

    /**
     * @var array<string, mixed>
     */
    private array $landingRouteParams = [];

    private ?int $maxSubmissions = null;

    private ?int $expiresAfterDays = null;

    /**
     * @var array<string, string>
     */
    private array $prefillMap = [];

    private bool $lockPrefilled = false;

    private bool $allowSelfServiceResend = false;

    private ?string $lockedTitle = null;

    private ?string $lockedMessage = null;

    public function key(): string
    {
        return self::GATE_KEY;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function landingRoute(string $routeName, array $params = []): self
    {
        if (trim($routeName) === '') {
            throw new InvalidArgumentException('Invitation landing route name must not be empty.');
        }

        $this->landingRouteName = trim($routeName);
        $this->landingRouteParams = $params;

        return $this;
    }

    public function maxSubmissionsPerInvite(int $max): self
    {
        if ($max < 1) {
            throw new InvalidArgumentException('maxSubmissionsPerInvite must be at least 1.');
        }

        $this->maxSubmissions = $max;

        return $this;
    }

    public function expiresAfterDays(int $days): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('expiresAfterDays must be at least 1.');
        }

        $this->expiresAfterDays = $days;

        return $this;
    }

    /**
     * Map invitation sources ('email', 'name', 'attributes.<key>') to form field paths.
     *
     * @param  array<string, string>  $map
     */
    public function prefill(array $map): self
    {
        $this->prefillMap = $map;

        return $this;
    }

    public function lockPrefilled(bool $lock = true): self
    {
        $this->lockPrefilled = $lock;

        return $this;
    }

    public function allowSelfServiceResend(bool $allow = true): self
    {
        $this->allowSelfServiceResend = $allow;

        return $this;
    }

    public function lockedView(?string $title = null, ?string $message = null): self
    {
        $this->lockedTitle = $title;
        $this->lockedMessage = $message;

        return $this;
    }

    public function getLandingRoute(): ?string
    {
        return $this->landingRouteName;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLandingRouteParams(): array
    {
        return $this->landingRouteParams;
    }

    public function getMaxSubmissionsPerInvite(): ?int
    {
        return $this->maxSubmissions;
    }

    public function getExpiresAfterDays(): ?int
    {
        return $this->expiresAfterDays;
    }

    /**
     * @return array<string, string>
     */
    public function getPrefillMap(): array
    {
        return $this->prefillMap;
    }

    public function shouldLockPrefilled(): bool
    {
        return $this->lockPrefilled;
    }

    public function allowsSelfServiceResend(): bool
    {
        return $this->allowSelfServiceResend;
    }

    public function resolve(FormAccessContext $context): FormAccessState
    {
        $invitationId = $this->resolveInvitationId($context);
        if ($invitationId === null) {
            $landingReason = $this->readLandingErrorReason($context);

            return FormAccessState::locked(self::GATE_KEY, $landingReason ?? 'invitation_required');
        }

        $invitation = $this->loadInvitation($context, $invitationId);
        if ($invitation === null) {
            return FormAccessState::locked(self::GATE_KEY, 'invitation_invalid');
        }

        $unavailableReason = $invitation->unavailableReason();
        if ($unavailableReason !== null) {
            return FormAccessState::locked(self::GATE_KEY, $unavailableReason);
        }

        return FormAccessState::granted(self::GATE_KEY, ['invitation_id' => $invitation->id]);
    }

    public function resolveInvitation(FormAccessContext $context): ?FormInvitation
    {
        $invitationId = $this->resolveInvitationId($context);
        if ($invitationId === null) {
            return null;
        }

        return $this->loadInvitation($context, $invitationId);
    }

    /**
     * @return array<string, mixed>
     */
    public function lockedDescriptor(FormAccessContext $context): array
    {
        $state = $this->resolve($context);

        return [
            'state' => $state->status->value,
            'gate' => self::GATE_KEY,
            'reason' => $state->reason,
            'title' => $this->lockedTitle,
            'message' => $this->lockedMessage,
            'lockedUntil' => $state->lockedUntil?->format(DateTimeInterface::ATOM),
            'allowSelfServiceResend' => $this->allowSelfServiceResend,
        ];
    }

    private function resolveInvitationId(FormAccessContext $context): ?string
    {
        if ($context->contextPayload?->invitationId !== null && trim($context->contextPayload->invitationId) !== '') {
            return trim($context->contextPayload->invitationId);
        }

        $session = $context->session();
        if ($session !== null) {
            $grant = $session->get(FormAccess::sessionGrantKey($context->formKey, self::GATE_KEY, $context->normalizedTenantId()));
            if (is_array($grant) && isset($grant['invitation_id']) && is_string($grant['invitation_id']) && trim($grant['invitation_id']) !== '') {
                return trim($grant['invitation_id']);
            }
        }

        $header = $context->accessGrant();
        if ($header !== null) {
            try {
                $decoded = json_decode(Crypt::decryptString($header), true, 16, JSON_THROW_ON_ERROR);
                if (
                    is_array($decoded)
                    && ($decoded['gate'] ?? null) === self::GATE_KEY
                    && ($decoded['formKey'] ?? null) === $context->formKey
                    && ($decoded['tenant'] ?? null) === $context->normalizedTenantId()
                    && isset($decoded['invitation_id'])
                    && is_string($decoded['invitation_id'])
                    && trim($decoded['invitation_id']) !== ''
                ) {
                    return trim($decoded['invitation_id']);
                }
            } catch (DecryptException|JsonException) {
                return null;
            }
        }

        return null;
    }

    private function loadInvitation(FormAccessContext $context, string $invitationId): ?FormInvitation
    {
        $attrKey = 'form_builder_invitation_cache:'.$invitationId;
        if ($context->request !== null && $context->request->attributes->has($attrKey)) {
            $cached = $context->request->attributes->get($attrKey);

            return $cached instanceof FormInvitation ? $cached : null;
        }

        $invitation = FormInvitation::query()
            ->where('id', $invitationId)
            ->where('form_key', $context->formKey)
            ->forTenant($context->normalizedTenantId())
            ->first();

        $context->request?->attributes->set($attrKey, $invitation);

        return $invitation;
    }

    private function readLandingErrorReason(FormAccessContext $context): ?string
    {
        $attr = $context->request?->attributes->get('form_builder_invitation_error');
        if (is_string($attr) && $attr !== '') {
            return $attr;
        }

        $session = $context->session();
        if ($session === null) {
            return null;
        }

        $flashed = $session->get(FormAccess::invitationErrorKey($context->formKey, $context->normalizedTenantId()));

        return is_string($flashed) && $flashed !== '' ? $flashed : null;
    }
}
