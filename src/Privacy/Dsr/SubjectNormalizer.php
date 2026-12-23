<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Closure;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;

final class SubjectNormalizer
{
    private readonly Container $container;

    /** @var array<string, Closure(string): string> */
    private array $customNormalisers = [];

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @param  Closure(string): string  $callback
     */
    public function registerNormaliser(string $type, Closure $callback): void
    {
        $this->customNormalisers[strtolower(trim($type))] = $callback;
    }

    public function normalise(string $type, string $value): string
    {
        $typeKey = strtolower(trim($type));

        if (isset($this->customNormalisers[$typeKey])) {
            return trim(($this->customNormalisers[$typeKey])($value));
        }

        return match ($typeKey) {
            SubjectIdentifierType::Email->value => mb_strtolower(trim($value), 'UTF-8'),
            SubjectIdentifierType::Phone->value => $this->normalisePhone($value),
            SubjectIdentifierType::GovernmentId->value => strtoupper(preg_replace('/[\s-]+/', '', trim($value)) ?? trim($value)),
            default => mb_strtolower(trim($value), 'UTF-8'),
        };
    }

    /**
     * Derive the blind-index HMAC-SHA256 using HKDF-SHA256 (`fb-blind-index-v1`)
     * with `type:` prefix domain separation.
     *
     * Throws `MissingBlindIndexKeyException` in production when
     * `FORM_BUILDER_BLIND_INDEX_KEY` is unset.
     */
    public function hash(string $type, string $value): string
    {
        $typeKey = strtolower(trim($type));
        $normalised = $this->normalise($typeKey, $value);
        $masterKey = $this->resolveMasterKey();
        $derivedKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, $masterKey);

        return hash_hmac('sha256', $typeKey.':'.$normalised, $derivedKey);
    }

    /**
     * @return list<array{type: string, hash: string}>
     */
    public function hashesForIdentity(SubjectIdentity $identity): array
    {
        $seen = [];
        $hashes = [];

        foreach ($identity->identifiers() as $entry) {
            $type = $entry['type'];
            $hash = $this->hash($type, $entry['value']);
            $key = $type.'|'.$hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $type, 'hash' => $hash];
            }
        }

        if ($identity->userId() !== null) {
            $hash = $this->hash(SubjectIdentifierType::UserId->value, $identity->userId());
            $key = SubjectIdentifierType::UserId->value.'|'.$hash;
            if (! isset($seen[$key])) {
                $hashes[] = ['type' => SubjectIdentifierType::UserId->value, 'hash' => $hash];
            }
        }

        return $hashes;
    }

    private function normalisePhone(string $value): string
    {
        $trimmed = trim($value);
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '') {
            return '';
        }

        return '+'.$digits;
    }

    private function resolveMasterKey(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');
        $key = $config->get('form-builder.security.blind_index_key');
        if (! is_string($key) || trim($key) === '') {
            $key = $config->get('form-builder.privacy.blind_index.key');
        }

        return is_string($key) && trim($key) !== '' ? $key : null;
    }
}
