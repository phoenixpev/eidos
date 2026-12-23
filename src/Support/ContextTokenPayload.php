<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;

final readonly class ContextTokenPayload
{
    /**
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     * @param  list<string>  $allowedUploads
     * @param  array<string, mixed>  $meta
     * @param  array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>  $allowedLookups
     * @param  array<string, class-string<AbstractForm>>  $allowedCreateForms
     * @param  array<string, mixed>|null  $vars
     * @param  array<string, string>|null  $experiments
     */
    public function __construct(
        public int $v,
        public string $purpose,
        public string $formClass,
        public string $formId,
        public int $version,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public int|string|null $tenantId,
        public string $ownerKey,
        public string $idempotencyKey,
        public ?string $optimisticLockHash,
        public array $allowedProviders,
        public array $allowedUploads,
        public int $issuedAt,
        public int $expiresAt,
        public array $meta = [],
        public array $allowedLookups = [],
        public array $allowedCreateForms = [],
        public ?string $tokenId = null,
        public ?string $schemaHash = null,
        public ?string $tz = null,
        public ?string $submissionId = null,
        public ?int $editGrant = null,
        public ?int $offlineUntil = null,
        public bool $offlineMulti = false,
        public ?string $authHash = null,
        public ?string $invitationId = null,
        public bool $locked = false,
        public ?string $seed = null,
        public ?string $attemptId = null,
        public ?array $vars = null,
        public ?string $varsHash = null,
        public ?string $envelopeId = null,
        public ?string $signerId = null,
        public ?string $contentHash = null,
        public ?array $experiments = null,
    ) {}

    /**
     * @return array{
     *     v: int,
     *     purpose: string,
     *     formClass: string,
     *     formId: string,
     *     version: int,
     *     subjectType: string|null,
     *     subjectId: int|string|null,
     *     tenantId: int|string|null,
     *     ownerKey: string,
     *     idempotencyKey: string,
     *     optimisticLockHash: string|null,
     *     allowedProviders: array<string, class-string<OptionProviderContract>>,
     *     allowedUploads: list<string>,
     *     issuedAt: int,
     *     expiresAt: int,
     *     meta: array<string, mixed>,
     *     allowedLookups: array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>,
     *     allowedCreateForms: array<string, class-string<AbstractForm>>,
     *     tokenId?: string,
     *     schemaHash?: string,
     *     tz?: string,
     *     submissionId?: string,
     *     editGrant?: int,
     *     offlineUntil?: int,
     *     offlineMulti?: true,
     *     authHash?: string,
     *     invitationId?: string,
     *     locked?: true,
     *     seed?: string,
     *     attemptId?: string,
     *     vars?: array<string, mixed>,
     *     varsHash?: string,
     *     envelopeId?: string,
     *     signerId?: string,
     *     contentHash?: string,
     *     experiments?: array<string, string>,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'v' => $this->v,
            'purpose' => $this->purpose,
            'formClass' => $this->formClass,
            'formId' => $this->formId,
            'version' => $this->version,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'tenantId' => $this->tenantId,
            'ownerKey' => $this->ownerKey,
            'idempotencyKey' => $this->idempotencyKey,
            'optimisticLockHash' => $this->optimisticLockHash,
            'allowedProviders' => $this->allowedProviders,
            'allowedUploads' => $this->allowedUploads,
            'issuedAt' => $this->issuedAt,
            'expiresAt' => $this->expiresAt,
            'meta' => $this->meta,
            'allowedLookups' => $this->allowedLookups,
            'allowedCreateForms' => $this->allowedCreateForms,
        ];

        // Omit unset optional §3.3 claims so v0.3.0 token snapshots stay unchanged.
        if ($this->tokenId !== null) {
            $payload['tokenId'] = $this->tokenId;
        }
        if ($this->schemaHash !== null) {
            $payload['schemaHash'] = $this->schemaHash;
        }
        if ($this->tz !== null) {
            $payload['tz'] = $this->tz;
        }
        if ($this->submissionId !== null) {
            $payload['submissionId'] = $this->submissionId;
        }
        if ($this->editGrant !== null) {
            $payload['editGrant'] = $this->editGrant;
        }
        if ($this->offlineUntil !== null) {
            $payload['offlineUntil'] = $this->offlineUntil;
        }
        if ($this->offlineMulti) {
            $payload['offlineMulti'] = true;
        }
        if ($this->authHash !== null) {
            $payload['authHash'] = $this->authHash;
        }
        if ($this->invitationId !== null) {
            $payload['invitationId'] = $this->invitationId;
        }
        if ($this->locked) {
            $payload['locked'] = true;
        }
        if ($this->seed !== null) {
            $payload['seed'] = $this->seed;
        }
        if ($this->attemptId !== null) {
            $payload['attemptId'] = $this->attemptId;
        }
        if ($this->vars !== null) {
            $payload['vars'] = $this->vars;
        }
        if ($this->varsHash !== null) {
            $payload['varsHash'] = $this->varsHash;
        }
        if ($this->envelopeId !== null) {
            $payload['envelopeId'] = $this->envelopeId;
        }
        if ($this->signerId !== null) {
            $payload['signerId'] = $this->signerId;
        }
        if ($this->contentHash !== null) {
            $payload['contentHash'] = $this->contentHash;
        }
        if ($this->experiments !== null) {
            $payload['experiments'] = $this->experiments;
        }

        return $payload;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['v'] ?? null) !== 1) {
            throw new InvalidContextTokenException('Unsupported form context token version.');
        }

        $purpose = self::requireString($data, 'purpose');
        $formClass = self::requireString($data, 'formClass');
        $formId = self::requireString($data, 'formId');
        $version = self::requireInt($data, 'version');
        $ownerKey = self::requireString($data, 'ownerKey');
        $idempotencyKey = self::requireString($data, 'idempotencyKey');
        $issuedAt = self::requireInt($data, 'issuedAt');
        $expiresAt = self::requireInt($data, 'expiresAt');

        $subjectType = self::optionalString($data, 'subjectType');
        $subjectId = self::optionalIntOrString($data, 'subjectId');
        $tenantId = self::optionalIntOrString($data, 'tenantId');
        $optimisticLockHash = self::optionalString($data, 'optimisticLockHash');

        $allowedProviders = [];
        $rawProviders = $data['allowedProviders'] ?? null;
        if (! is_array($rawProviders)) {
            throw new InvalidContextTokenException('Malformed allowedProviders claim in form context token.');
        }

        foreach ($rawProviders as $fieldPath => $providerClass) {
            if (! is_string($fieldPath) || ! is_string($providerClass) || ! class_exists($providerClass) || ! is_a($providerClass, OptionProviderContract::class, true)) {
                throw new InvalidContextTokenException('Invalid option provider claim in form context token.');
            }
            $allowedProviders[$fieldPath] = $providerClass;
        }

        $allowedUploads = [];
        $rawUploads = $data['allowedUploads'] ?? null;
        if (! is_array($rawUploads)) {
            throw new InvalidContextTokenException('Malformed allowedUploads claim in form context token.');
        }

        foreach ($rawUploads as $uploadField) {
            if (! is_string($uploadField)) {
                throw new InvalidContextTokenException('Invalid upload field claim in form context token.');
            }
            $allowedUploads[] = $uploadField;
        }

        $meta = [];
        $rawMeta = $data['meta'] ?? [];
        if (! is_array($rawMeta)) {
            throw new InvalidContextTokenException('Malformed meta claim in form context token.');
        }

        foreach ($rawMeta as $metaKey => $metaValue) {
            if (! is_string($metaKey)) {
                throw new InvalidContextTokenException('Invalid meta claim in form context token.');
            }
            $meta[$metaKey] = $metaValue;
        }

        $allowedLookups = [];
        $rawLookups = array_key_exists('allowedLookups', $data) ? $data['allowedLookups'] : [];
        if (! is_array($rawLookups)) {
            throw new InvalidContextTokenException('Malformed allowedLookups claim in form context token.');
        }

        foreach ($rawLookups as $fieldPath => $entry) {
            if (! is_string($fieldPath) || $fieldPath === '' || ! is_array($entry)) {
                throw new InvalidContextTokenException('Invalid lookup claim in form context token.');
            }

            $providerClass = $entry['provider'] ?? null;
            if (! is_string($providerClass) || ! class_exists($providerClass) || ! is_a($providerClass, LookupProviderContract::class, true)) {
                throw new InvalidContextTokenException('Invalid lookup provider claim in form context token.');
            }

            $rawMapsTo = $entry['mapsTo'] ?? null;
            if (! is_array($rawMapsTo) || ! array_is_list($rawMapsTo)) {
                throw new InvalidContextTokenException('Invalid lookup mapsTo claim in form context token.');
            }

            $mapsTo = [];
            foreach ($rawMapsTo as $targetPath) {
                if (! is_string($targetPath) || $targetPath === '') {
                    throw new InvalidContextTokenException('Invalid lookup mapsTo target in form context token.');
                }
                $mapsTo[] = $targetPath;
            }

            $allowedLookups[$fieldPath] = [
                'provider' => $providerClass,
                'mapsTo' => $mapsTo,
            ];
        }

        $allowedCreateForms = [];
        $rawCreateForms = array_key_exists('allowedCreateForms', $data) ? $data['allowedCreateForms'] : [];
        if (! is_array($rawCreateForms)) {
            throw new InvalidContextTokenException('Malformed allowedCreateForms claim in form context token.');
        }

        foreach ($rawCreateForms as $fieldPath => $formClassClaim) {
            if (! is_string($fieldPath) || $fieldPath === '' || ! is_string($formClassClaim) || ! class_exists($formClassClaim) || ! is_subclass_of($formClassClaim, AbstractForm::class)) {
                throw new InvalidContextTokenException('Invalid create option form claim in form context token.');
            }
            $allowedCreateForms[$fieldPath] = $formClassClaim;
        }

        $tokenId = self::optionalString($data, 'tokenId');
        $schemaHash = self::optionalString($data, 'schemaHash');
        $tz = self::optionalString($data, 'tz');
        $submissionId = self::optionalString($data, 'submissionId');
        $editGrant = self::optionalInt($data, 'editGrant');
        $offlineUntil = self::optionalInt($data, 'offlineUntil');
        $offlineMulti = self::optionalBool($data, 'offlineMulti');
        $authHash = self::optionalString($data, 'authHash');
        $invitationId = self::optionalString($data, 'invitationId');
        $locked = self::optionalBool($data, 'locked');
        $seed = self::optionalString($data, 'seed');
        $attemptId = self::optionalString($data, 'attemptId');
        $varsHash = self::optionalString($data, 'varsHash');
        $envelopeId = self::optionalString($data, 'envelopeId');
        $signerId = self::optionalString($data, 'signerId');
        $contentHash = self::optionalString($data, 'contentHash');

        $vars = null;
        if (array_key_exists('vars', $data) && $data['vars'] !== null) {
            if (! is_array($data['vars'])) {
                throw new InvalidContextTokenException('Malformed vars claim in form context token.');
            }

            $vars = [];
            foreach ($data['vars'] as $varKey => $varValue) {
                if (! is_string($varKey)) {
                    throw new InvalidContextTokenException('Invalid vars claim in form context token.');
                }
                $vars[$varKey] = $varValue;
            }
        }

        $experiments = null;
        if (array_key_exists('experiments', $data) && $data['experiments'] !== null) {
            if (! is_array($data['experiments'])) {
                throw new InvalidContextTokenException('Malformed experiments claim in form context token.');
            }

            $experiments = [];
            foreach ($data['experiments'] as $experimentKey => $variant) {
                if (! is_string($experimentKey) || $experimentKey === '' || ! is_string($variant)) {
                    throw new InvalidContextTokenException('Invalid experiments claim in form context token.');
                }
                $experiments[$experimentKey] = $variant;
            }
        }

        return new self(
            v: 1,
            purpose: $purpose,
            formClass: $formClass,
            formId: $formId,
            version: $version,
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: $idempotencyKey,
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            meta: $meta,
            allowedLookups: $allowedLookups,
            allowedCreateForms: $allowedCreateForms,
            tokenId: $tokenId,
            schemaHash: $schemaHash,
            tz: $tz,
            submissionId: $submissionId,
            editGrant: $editGrant,
            offlineUntil: $offlineUntil,
            offlineMulti: $offlineMulti,
            authHash: $authHash,
            invitationId: $invitationId,
            locked: $locked,
            seed: $seed,
            attemptId: $attemptId,
            vars: $vars,
            varsHash: $varsHash,
            envelopeId: $envelopeId,
            signerId: $signerId,
            contentHash: $contentHash,
            experiments: $experiments,
        );
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidContextTokenException("Missing or invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function requireInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw new InvalidContextTokenException("Missing or invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_int($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalBool(array $data, string $key): bool
    {
        if (! array_key_exists($key, $data)) {
            return false;
        }

        $value = $data[$key];
        if (! is_bool($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalIntOrString(array $data, string $key): int|string|null
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_int($value) && ! is_string($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }
}
