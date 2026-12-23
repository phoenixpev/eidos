<?php

declare(strict_types=1);

namespace Eidos\Forms\Offline;

use Illuminate\Container\Container as IlluminateContainer;

final readonly class OfflineSchemaConfig
{
    public const string DEFAULT_BACKGROUND_SYNC_TAG = 'form-builder-outbox';

    public const int DEFAULT_WINDOW_HOURS = 72;

    public const int DEFAULT_MAX_WINDOW_HOURS = 168;

    public const int DEFAULT_MAX_QUEUED = 50;

    public const int DEFAULT_MAX_UPLOAD_BYTES = 52_428_800;

    public function __construct(
        public bool $enabled,
        public string $endpoint,
        public string $sessionEndpoint,
        public ?string $offlineUntil = null,
        public ?int $multiSubmitMax = null,
        public int $maxQueued = self::DEFAULT_MAX_QUEUED,
        public int $maxUploadBytes = self::DEFAULT_MAX_UPLOAD_BYTES,
        public bool $encryptAtRest = true,
        public string $backgroundSyncTag = self::DEFAULT_BACKGROUND_SYNC_TAG,
        public OfflineReplayTarget $replayTo = OfflineReplayTarget::Package,
        public bool $requireAuth = true,
        public bool $allowSensitive = false,
        public int $windowHours = self::DEFAULT_WINDOW_HOURS,
        public string $availability = OfflineSubmissionService::AVAILABILITY_RECEIVED_WITHIN_WINDOW,
    ) {}

    /**
     * Build an OfflineSchemaConfig combining form-level options and package configuration defaults.
     *
     * @param  array<string, mixed>  $options
     */
    public static function fromConfig(
        string $formKey,
        array $options = [],
        ?string $offlineUntil = null,
        ?string $routePrefix = null,
        ?string $formEndpointUrl = null,
    ): self {
        $global = self::readGlobalOfflineConfig();
        $prefix = trim($routePrefix ?? self::readString($global, '__prefix', '_form-builder'), '/');
        if ($prefix === '') {
            $prefix = '_form-builder';
        }

        $globalEnabled = ($global['enabled'] ?? false) === true;
        $formEnabled = array_key_exists('enabled', $options) ? ($options['enabled'] === true) : false;
        $enabled = $globalEnabled && $formEnabled;

        $replayToRaw = $options['replay_to'] ?? $options['replayTo'] ?? OfflineReplayTarget::Package;
        $replayTo = $replayToRaw instanceof OfflineReplayTarget
            ? $replayToRaw
            : (is_string($replayToRaw) ? (OfflineReplayTarget::tryFrom($replayToRaw) ?? OfflineReplayTarget::Package) : OfflineReplayTarget::Package);

        $endpoint = ($replayTo === OfflineReplayTarget::FormEndpoint && is_string($formEndpointUrl) && trim($formEndpointUrl) !== '')
            ? trim($formEndpointUrl)
            : '/'.$prefix.'/'.rawurlencode($formKey).'/offline-submissions';

        $sessionEndpoint = '/'.$prefix.'/session';

        $maxWindowHours = max(1, self::readInt($global, 'max_window_hours', self::DEFAULT_MAX_WINDOW_HOURS));
        $defaultWindowHours = max(1, min($maxWindowHours, self::readInt($global, 'default_window_hours', self::DEFAULT_WINDOW_HOURS)));
        $requestedWindowHours = self::readInt($options, 'window_hours', self::readInt($options, 'windowHours', $defaultWindowHours));
        $windowHours = max(1, min($maxWindowHours, $requestedWindowHours));

        $maxQueued = max(1, self::readInt($options, 'max_queued', self::readInt($options, 'maxQueued', self::readInt($global, 'max_queued', self::DEFAULT_MAX_QUEUED))));
        $maxUploadBytes = max(1, self::readInt($options, 'max_upload_bytes', self::readInt($options, 'maxUploadBytes', self::readInt($global, 'max_upload_bytes', self::DEFAULT_MAX_UPLOAD_BYTES))));

        $multiSubmit = ($options['multi_submit'] ?? $options['multiSubmit'] ?? false) === true;
        $multiSubmitMax = $multiSubmit ? $maxQueued : null;

        $encryptAtRest = array_key_exists('encrypt_at_rest', $options)
            ? ($options['encrypt_at_rest'] === true)
            : (($global['encrypt_at_rest'] ?? true) === true);

        $requireAuth = array_key_exists('require_auth', $options)
            ? ($options['require_auth'] === true)
            : (($global['require_auth'] ?? true) === true);

        $allowSensitive = array_key_exists('allow_sensitive', $options)
            ? ($options['allow_sensitive'] === true)
            : (($global['allow_sensitive'] ?? false) === true);

        $backgroundSyncTag = self::readString($global, 'background_sync_tag', self::DEFAULT_BACKGROUND_SYNC_TAG);

        $availabilityRaw = $options['availability'] ?? OfflineSubmissionService::AVAILABILITY_RECEIVED_WITHIN_WINDOW;
        $availability = is_string($availabilityRaw) && in_array(
            $availabilityRaw,
            [
                OfflineSubmissionService::AVAILABILITY_RECEIVED_WITHIN_WINDOW,
                OfflineSubmissionService::AVAILABILITY_TOKEN_ISSUED_WITHIN_WINDOW,
            ],
            true,
        )
            ? $availabilityRaw
            : OfflineSubmissionService::AVAILABILITY_RECEIVED_WITHIN_WINDOW;

        return new self(
            enabled: $enabled,
            endpoint: $endpoint,
            sessionEndpoint: $sessionEndpoint,
            offlineUntil: $offlineUntil,
            multiSubmitMax: $multiSubmitMax,
            maxQueued: $maxQueued,
            maxUploadBytes: $maxUploadBytes,
            encryptAtRest: $encryptAtRest,
            backgroundSyncTag: $backgroundSyncTag,
            replayTo: $replayTo,
            requireAuth: $requireAuth,
            allowSensitive: $allowSensitive,
            windowHours: $windowHours,
            availability: $availability,
        );
    }

    /**
     * Serialize strictly to the frontend `OfflineSchemaConfig` wire shape.
     *
     * @return array{
     *     enabled: bool,
     *     endpoint: string,
     *     sessionEndpoint: string,
     *     offlineUntil: string|null,
     *     multiSubmit: array{max: int}|null,
     *     maxQueued: int,
     *     maxUploadBytes: int,
     *     encryptAtRest: bool,
     *     backgroundSyncTag: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'endpoint' => $this->endpoint,
            'sessionEndpoint' => $this->sessionEndpoint,
            'offlineUntil' => $this->offlineUntil,
            'multiSubmit' => $this->multiSubmitMax !== null ? ['max' => $this->multiSubmitMax] : null,
            'maxQueued' => $this->maxQueued,
            'maxUploadBytes' => $this->maxUploadBytes,
            'encryptAtRest' => $this->encryptAtRest,
            'backgroundSyncTag' => $this->backgroundSyncTag,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readGlobalOfflineConfig(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return ['__prefix' => '_form-builder'];
        }

        $config = $container->make('config');
        $offline = $config->get('form-builder.integrations.offline', []);
        $prefix = $config->get('form-builder.route_prefix', '_form-builder');

        $result = is_array($offline) ? $offline : [];
        $result['__prefix'] = is_string($prefix) && trim($prefix) !== '' ? trim($prefix) : '_form-builder';

        return $result;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function readInt(array $source, string $key, int $default): int
    {
        $value = $source[$key] ?? null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function readString(array $source, string $key, string $default): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
