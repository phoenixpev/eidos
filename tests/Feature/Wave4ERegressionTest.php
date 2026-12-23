<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Capacity\CapacityManager;
use Eidos\Forms\Capacity\ClaimantRef;
use Eidos\Forms\Capacity\DatabaseCapacityStore;
use Eidos\Forms\Capacity\FullBehavior;
use Eidos\Forms\Capacity\Models\FormCapacityClaim;
use Eidos\Forms\Capacity\Models\FormCapacityPool;
use Eidos\Forms\Capacity\PoolKey;
use Eidos\Forms\Contracts\AnnotationRendererContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\S3MultipartClientContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Enums\AmountMismatch;
use Eidos\Forms\Enums\AnnotationTool;
use Eidos\Forms\Enums\DurationStorage;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Enums\ResumableTransport;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\PaymentAmountMismatched;
use Eidos\Forms\Events\PaymentConsumed;
use Eidos\Forms\Events\PaymentOrphaned;
use Eidos\Forms\Events\PaymentRefunded;
use Eidos\Forms\Events\QuizAttemptGraded;
use Eidos\Forms\Events\QuizAttemptSubmitted;
use Eidos\Forms\Events\QuizFailed;
use Eidos\Forms\Events\QuizPassed;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\MissingFieldDependencyException;
use Eidos\Forms\Exceptions\QuizAttemptException;
use Eidos\Forms\Exceptions\ResumableUploadException;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Payments;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\DurationInput;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Fields\MorphToSelect\Type;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Options\Option;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Http\Middleware\EnforceFormTimers;
use Eidos\Forms\Jobs\FinalizeResumableUploadJob;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Media\AnnotationRenderer;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Payments\GatewayIntent;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Quiz\QuizConfig;
use Eidos\Forms\Quiz\QuizService;
use Eidos\Forms\Schemas\AddressAutocomplete;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\Tag;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\StepTimerConfig;
use Eidos\Forms\Timers\TimerConfig;
use Eidos\Forms\Timers\TimerExpiry;
use Eidos\Forms\Timers\TimerExtension;
use Eidos\Forms\Timers\TimerPause;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Timers\TimerStart;
use Eidos\Forms\Timers\TimerStatus;
use Eidos\Forms\Uploads\CompleteUploadRequest;
use Eidos\Forms\Uploads\FinalizeResumableUpload;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Uploads\S3MultipartUploadDriver;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\TusUploadDriver;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use Eidos\Forms\Validation\Rules\ValidXml;
use Eidos\Forms\Validation\Rules\ValidYaml;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

// ---------------------------------------------------------------------------
// Local fixture classes (W4E-prefixed to avoid global class collisions)
// ---------------------------------------------------------------------------

final class W4EBotAddressForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-bot-address';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-bot-address', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_w4e');
            });
    }

    public function schema(): array
    {
        return [
            AddressAutocomplete::make('billing')
                ->prefix('billing')
                ->provider('fake')
                ->countries(['GB']),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EBotPaymentForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-bot-payment';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-bot-payment', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_w4e');
            });
    }

    public function schema(): array
    {
        return [
            NumberInput::make('qty')->label('Qty')->required()->min(1),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('qty * 10')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EBotUploadAndAutosaveForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-bot-upload-autosave';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-bot-upload-autosave', 'POST')
            ->autosave(enabled: true, driver: 'database')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_w4e');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            FileUpload::make('doc')
                ->label('Doc')
                ->accept(['text/plain'])
                ->maxFileSize(10_240)
                ->resumable(ResumableTransport::Tus)
                ->chunkSize(1_024),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EBotCapacityForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-bot-capacity';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-bot-capacity', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_w4e');
            });
    }

    public function schema(): array
    {
        return [
            RadioGroup::make('slot')
                ->label('Slot')
                ->options([Option::make('one', 'One')->capacity(5)])
                ->holdOnSelect(minutes: 10),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EBotQuizForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-bot-quiz';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-bot-quiz', 'POST')
            ->quiz(passMark: 50, attempts: 3)
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_w4e');
            });
    }

    public function schema(): array
    {
        return [
            RadioGroup::make('q1')
                ->label('Q1')
                ->options(['a' => 'A', 'b' => 'B'])
                ->correct('a')
                ->points(1.0),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EMorphTenantProvider implements OptionProviderContract
{
    /** @var array<string, list<int>> */
    public static array $allowedProjectIdsByTenant = [];

    /** @var list<string|null> */
    public static array $seenTenantIds = [];

    public function search(OptionQuery $query): OptionCollection
    {
        $tenantId = $query->context->tenantId !== null ? (string) $query->context->tenantId : '';
        $ids = self::$allowedProjectIdsByTenant[$tenantId] ?? [];

        return new OptionCollection(array_map(
            static fn (int $id): OptionItem => OptionItem::make($id, "Record {$id}"),
            $ids,
        ));
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return array_map(
            static fn (int|string $value): OptionItem => OptionItem::make($value, "Record {$value}"),
            array_values($values),
        );
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        $tenant = $context->tenantId !== null ? (string) $context->tenantId : null;
        self::$seenTenantIds[] = $tenant;

        if ($tenant === null) {
            return false;
        }

        $allowed = self::$allowedProjectIdsByTenant[$tenant] ?? [];
        foreach ($values as $value) {
            if (! in_array((int) $value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}

final class W4EMorphTenantForm extends AbstractForm
{
    /** @var list<string|null> */
    public static array $canSeeTenantIds = [];

    public function id(): string
    {
        return 'w4e-morph-tenant';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4e-morph-tenant', 'POST');
    }

    public function schema(): array
    {
        return [
            MorphToSelect::make('target')
                ->label('Target')
                ->types([
                    Type::make(Project::class)
                        ->label('Project')
                        ->provider(W4EMorphTenantProvider::class)
                        ->canSee(static function (array $context): bool {
                            $tenant = isset($context['tenantId']) && is_string($context['tenantId']) ? $context['tenantId'] : null;
                            self::$canSeeTenantIds[] = $tenant;

                            return in_array($tenant, ['tenant-a', 'tenant-b'], true);
                        }),
                    Type::make(Tag::class)
                        ->label('Tag')
                        ->provider(W4EMorphTenantProvider::class)
                        ->canSee(static function (array $context): bool {
                            $tenant = isset($context['tenantId']) && is_string($context['tenantId']) ? $context['tenantId'] : null;
                            self::$canSeeTenantIds[] = $tenant;

                            return $tenant === 'tenant-a';
                        }),
                ])
                ->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4ETimedForm extends AbstractForm
{
    public static TimerStart $startOn = TimerStart::StartButton;

    public static TimerExpiry $expiryMode = TimerExpiry::AutoSubmit;

    public static int $formGrace = 5;

    public static int $stepGrace = 120;

    public static ?CarbonImmutable $closesAt = null;

    public function id(): string
    {
        return 'w4e-timed';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-timed', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4T')
            ->timeLimit(
                minutes: 10,
                startOn: self::$startOn,
                onExpire: self::$expiryMode,
                grace: self::$formGrace,
                warnAt: [300, 60],
                essential: false,
                extendable: TimerExtension::by(minutes: 5, times: 10, promptSeconds: 25),
                pausable: TimerPause::manual(maxPauses: 1, maxTotalMinutes: 5),
            );

        if (self::$closesAt !== null) {
            $config->availableBetween(null, self::$closesAt);
        }
    }

    public function schema(): array
    {
        return [
            Step::make('part1', 'Part 1')
                ->timeLimit(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60], grace: self::$stepGrace)
                ->schema([
                    TextInput::make('reading')->label('Reading'),
                ]),
            Step::make('part2', 'Part 2')
                ->schema([
                    TextInput::make('essay')->label('Essay'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'Submitted.');
    }
}

final class W4ETimedUnextendableStepForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-timed-unextendable';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-timed-unextendable', 'POST')
            ->timeLimit(minutes: 10, startOn: TimerStart::StartButton, onExpire: TimerExpiry::AutoSubmit, essential: true);
    }

    public function schema(): array
    {
        return [
            Step::make('part1', 'Part 1')
                ->timeLimit(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60], grace: 15)
                ->schema([
                    TextInput::make('reading')->label('Reading'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EQuizForm extends AbstractForm
{
    /** @var array<string, mixed>|null */
    public static ?array $lastHandledData = null;

    public function id(): string
    {
        return 'w4e-quiz';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-quiz', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4Q')
            ->quiz(passMark: 50.0, attempts: 3);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->correct('Locked Title')
                ->points(1.0),
            CheckboxGroup::make('checks')
                ->label('Checks')
                ->options([
                    Option::make('a', 'Alpha')->correct(),
                    Option::make('b', 'Beta'),
                    Option::make('c', 'Gamma')->correct(),
                ])
                ->points(2.0)
                ->saveWhen(false),
            MultiSelect::make('multi')
                ->label('Multi')
                ->options([
                    Option::make('x', 'X')->correct(),
                    Option::make('y', 'Y')->correct(),
                    Option::make('z', 'Z'),
                ])
                ->points(2.0)
                ->saveWhen(false),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$lastHandledData = is_array($data) ? $data : null;

        if ($this->record instanceof Project && is_array($data) && isset($data['title']) && is_string($data['title'])) {
            $this->record->title = $data['title'];
            $this->record->save();
        }

        return FormSubmissionResult::stayAndRehydrate(message: 'Graded.');
    }
}

final class W4EStubAnnotationRenderer implements AnnotationRendererContract
{
    public function render(
        string $sourcePath,
        array $layer,
        string $format = 'image/webp',
        float $quality = 0.9,
        ?string $fontPath = null,
    ): array {
        unset($quality, $fontPath);
        $out = tempnam(sys_get_temp_dir(), 'w4eann_');
        if ($out === false) {
            throw AnnotationRenderFailedException::renderError('temp_allocation_failed', 'Unable to allocate temp output.');
        }

        $bytes = @file_get_contents($sourcePath);
        file_put_contents($out, is_string($bytes) ? $bytes : 'stub');
        $info = @getimagesize($sourcePath);

        return [
            'path' => $out,
            'width' => is_array($info) && $info[0] > 0 ? $info[0] : 1,
            'height' => is_array($info) && $info[1] > 0 ? $info[1] : 1,
            'mime' => $format,
            'size' => (int) (filesize($out) ?: 0),
            'extension' => $format === 'image/png' ? 'png' : ($format === 'image/jpeg' ? 'jpg' : 'webp'),
            'shapeCounts' => ValidAnnotationLayer::shapeCounts($layer),
            'redacted' => ValidAnnotationLayer::hasDestructiveShapes($layer),
        ];
    }
}

final class W4EAnnotatedForm extends AbstractForm
{
    public static bool $throwInHandle = false;

    public function id(): string
    {
        return 'w4e-annotated';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-annotated', 'POST')
            ->fileScanning(enabled: false);
    }

    public function schema(): array
    {
        return [
            ImageUpload::make('photo')
                ->label('Photo')
                ->accept(['image/png'])
                ->annotatable(tools: [AnnotationTool::Redact])
                ->redactOriginal(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated rollback after annotation rendering.');
        }

        return $data;
    }
}

final class W4EFakeS3Client implements S3MultipartClientContract
{
    public string $objectContent = '';

    /** @var list<array{partNumber: int, size: int, etag: string}> */
    public array $remoteParts = [];

    /** @var array{size: int, etag: ?string, contentType: ?string}|null */
    public ?array $headOverride = null;

    public ?Throwable $listPartsException = null;

    public ?Throwable $headObjectException = null;

    public int $listPartsCalls = 0;

    public int $headObjectCalls = 0;

    public int $completeCalls = 0;

    public function createMultipartUpload(
        string $bucket,
        string $key,
        ?string $contentType = null,
        ?string $checksumAlgorithm = null,
    ): array {
        unset($bucket, $key, $contentType, $checksumAlgorithm);

        return ['uploadId' => 'w4e-mpu-1'];
    }

    public function presignUploadPart(
        string $bucket,
        string $key,
        string $uploadId,
        int $partNumber,
        int $contentLength,
        int $ttlSeconds,
        ?string $checksumAlgorithm = null,
        ?string $checksumValue = null,
    ): array {
        unset($bucket, $key, $uploadId, $partNumber, $contentLength, $checksumAlgorithm, $checksumValue);

        return [
            'url' => 'https://example.test/part',
            'headers' => [],
            'expiresAt' => CarbonImmutable::now('UTC')->addSeconds($ttlSeconds)->toIso8601String(),
        ];
    }

    public function listParts(string $bucket, string $key, string $uploadId): array
    {
        unset($bucket, $key, $uploadId);
        $this->listPartsCalls++;

        if ($this->listPartsException !== null) {
            throw $this->listPartsException;
        }

        return $this->remoteParts;
    }

    public function completeMultipartUpload(
        string $bucket,
        string $key,
        string $uploadId,
        array $parts,
    ): array {
        unset($bucket, $key, $uploadId, $parts);
        $this->completeCalls++;

        return ['etag' => '"w4e-etag"'];
    }

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void
    {
        unset($bucket, $key, $uploadId);
    }

    public function headObject(string $bucket, string $key): ?array
    {
        unset($bucket, $key);
        $this->headObjectCalls++;

        if ($this->headObjectException !== null) {
            throw $this->headObjectException;
        }

        if ($this->headOverride !== null) {
            return $this->headOverride;
        }

        return [
            'size' => strlen($this->objectContent),
            'etag' => '"w4e-etag"',
            'contentType' => 'text/plain',
        ];
    }

    public function getObjectRange(string $bucket, string $key, int $start, int $end): string
    {
        unset($bucket, $key);

        return substr($this->objectContent, $start, max(0, ($end - $start) + 1));
    }

    public function readObjectStream(string $bucket, string $key): mixed
    {
        unset($bucket, $key);
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open temp stream.');
        }

        fwrite($stream, $this->objectContent);
        rewind($stream);

        return $stream;
    }

    public function deleteObject(string $bucket, string $key): void
    {
        unset($bucket, $key);
    }
}

final class W4ECapacityForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-capacity';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-capacity', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4C');
    }

    public function schema(): array
    {
        return [
            NumberInput::make('seats')->label('Seats')->required()->min(1)->max(5),
            RadioGroup::make('session')
                ->label('Session')
                ->options([
                    Option::make('am', 'Morning')->capacity(2),
                    Option::make('pm', 'Afternoon')->capacity(10),
                ])
                ->capacityPool('w4e-cap-pool')
                ->whenFull(FullBehavior::Waitlist, maxWaitlist: 5)
                ->holdOnSelect(minutes: 10)
                ->quantityFrom('seats', max: 5)
                ->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'Booked.');
    }
}

final class W4EPaymentV2Form extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-payment-v2';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4e-payment-v2', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('note')->label('Note')->required(),
            NumberInput::make('qty')->label('Qty')->required()->min(1),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('qty * 10 + len(trim(note))')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EQueuedPaymentForm extends AbstractForm
{
    public static ?Closure $onBeforeSave = null;

    public function id(): string
    {
        return 'w4e-queued-payment';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-queued-payment', 'POST')
            ->queued(enabled: true, queue: 'w4e-payments');
    }

    public function schema(): array
    {
        return [
            NumberInput::make('qty')->label('Qty')->required()->min(1),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('qty * 15')
                ->currency('gbp'),
        ];
    }

    public function beforeSave(array $data): array
    {
        if (self::$onBeforeSave instanceof Closure) {
            (self::$onBeforeSave)();
        }

        return $data;
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EPaymentGuestLintForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-payment-guest-lint';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4e-payment-guest-lint', 'POST')
            ->allowGuestLinks(true);
    }

    public function schema(): array
    {
        return [
            NumberInput::make('qty')->label('Qty')->required()->min(1),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('qty * 10')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EComboboxCompanionForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-combobox-companion';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4e-combobox-companion', 'POST');
    }

    public function schema(): array
    {
        return [
            Combobox::make('tags')
                ->label('Tags')
                ->multiple()
                ->options(['a' => 'Alpha', 'b' => 'Beta'])
                ->allowOther(value: '__other__', path: 'tags_other', inputLabel: 'Specify tag'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4EDurationForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4e-duration';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4e-duration', 'POST');
    }

    public function schema(): array
    {
        return [
            DurationInput::make('duration')
                ->label('Duration')
                ->units(['hours', 'minutes'])
                ->storeAs(DurationStorage::Seconds),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

// ---------------------------------------------------------------------------
// Local helpers
// ---------------------------------------------------------------------------

/**
 * @param  array<string, mixed>  $overrides
 */
function w4eIssueToken(
    string $formClass,
    string $formKey,
    string $ownerKey,
    array $overrides = [],
): string {
    $now = CarbonImmutable::now('UTC')->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: is_string($overrides['purpose'] ?? null) ? $overrides['purpose'] : 'form',
        formClass: $formClass,
        formId: $formKey,
        version: is_int($overrides['version'] ?? null) ? $overrides['version'] : 1,
        subjectType: is_string($overrides['subjectType'] ?? null) ? $overrides['subjectType'] : null,
        subjectId: isset($overrides['subjectId']) && (is_int($overrides['subjectId']) || is_string($overrides['subjectId'])) ? $overrides['subjectId'] : null,
        tenantId: isset($overrides['tenantId']) && (is_int($overrides['tenantId']) || is_string($overrides['tenantId'])) ? (string) $overrides['tenantId'] : null,
        ownerKey: $ownerKey,
        idempotencyKey: is_string($overrides['idempotencyKey'] ?? null) ? $overrides['idempotencyKey'] : (string) Str::ulid(),
        optimisticLockHash: null,
        allowedProviders: is_array($overrides['allowedProviders'] ?? null) ? $overrides['allowedProviders'] : [],
        allowedUploads: is_array($overrides['allowedUploads'] ?? null) ? $overrides['allowedUploads'] : [],
        issuedAt: $now,
        expiresAt: $now + 3600,
        meta: is_array($overrides['meta'] ?? null) ? $overrides['meta'] : [],
        seed: is_string($overrides['seed'] ?? null) ? $overrides['seed'] : null,
        attemptId: is_string($overrides['attemptId'] ?? null) ? $overrides['attemptId'] : null,
    ));
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function w4eMakeRequest(
    TestUser $user,
    string $token,
    array $payload = [],
    array $headers = [],
    ?string $tenantId = null,
): Request {
    $request = Request::create(
        '/w4e-submit',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode($payload, JSON_THROW_ON_ERROR),
    );
    $session = new Store('test', new ArraySessionHandler(120), 'sess_w4e_'.$user->id.'_'.Str::random(8));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);
    $request->headers->set('X-Form-Context-Token', $token);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-Id', $tenantId);
    }

    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    return $request;
}

/**
 * @param  array<string, string>  $pairs
 */
function w4eEncodeTusMetadata(array $pairs): string
{
    $parts = [];
    foreach ($pairs as $key => $value) {
        $parts[] = $key.' '.base64_encode($value);
    }

    return implode(',', $parts);
}

function w4eMinimalPng(int $width = 32, int $height = 32): string
{
    $signature = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $scanlines = str_repeat("\x00".str_repeat("\xff\xff\xff", $width), $height);
    $idatData = (string) gzcompress($scanlines);
    $idat = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $signature.$ihdr.$idat.$iend;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{payment: FormPayment, intentId: string}
 */
function w4eSeedPayment(
    string $formKey,
    string $formClass,
    string $fieldPath,
    string $idempotencyKey,
    int $amount,
    array $overrides = [],
): array {
    $fake = Payments::fake();
    $paymentId = isset($overrides['id']) && is_string($overrides['id']) ? $overrides['id'] : (string) Str::ulid();
    $intentId = isset($overrides['gateway_intent_id']) && is_string($overrides['gateway_intent_id'])
        ? $overrides['gateway_intent_id']
        : 'pi_w4e_'.strtolower(Str::random(16));
    $tenantId = isset($overrides['tenant_id']) && is_string($overrides['tenant_id']) ? $overrides['tenant_id'] : null;
    $currency = isset($overrides['currency']) && is_string($overrides['currency']) ? $overrides['currency'] : 'gbp';
    $status = isset($overrides['status']) && $overrides['status'] instanceof PaymentStatus
        ? $overrides['status']
        : PaymentStatus::Succeeded;

    $payment = FormPayment::query()->create([
        'id' => $paymentId,
        'tenant_id' => $tenantId,
        'form_key' => $formKey,
        'form_class' => $formClass,
        'field_path' => $fieldPath,
        'gateway' => 'fake',
        'gateway_intent_id' => $intentId,
        'status' => $status,
        'amount' => $amount,
        'currency' => $currency,
        'context_hash' => PaymentService::contextHash($idempotencyKey, $fieldPath),
        'consumed_at' => $overrides['consumed_at'] ?? null,
        'livemode' => false,
        'metadata' => isset($overrides['metadata']) && is_array($overrides['metadata']) ? $overrides['metadata'] : [],
    ]);

    $metadata = [
        'fb_payment_id' => $payment->id,
        'fb_form_key' => $formKey,
        'fb_field_path' => $fieldPath,
    ];
    if ($tenantId !== null) {
        $metadata['fb_tenant_id'] = $tenantId;
    }

    $fake->intents[$intentId] = new GatewayIntent(
        id: $intentId,
        status: $status->value,
        amount: $amount,
        currency: $currency,
        clientSecret: $intentId.'_secret',
        livemode: false,
        metadata: $metadata,
    );

    return ['payment' => $payment, 'intentId' => $intentId];
}

function w4eTimeoutLock(): Lock
{
    return new class implements Lock
    {
        public function get($callback = null)
        {
            return false;
        }

        public function block($seconds, $callback = null)
        {
            throw new LockTimeoutException('Simulated lock contention.');
        }

        public function release(): bool
        {
            return true;
        }

        public function owner(): string
        {
            return 'other-worker';
        }

        public function forceRelease(): void {}
    };
}

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    Cache::store('array')->flush();
    FormBuilder::resolveTenantUsing(null);
    Payments::clearFake();
    app(CapacityManager::class)->clearFake();
    EnforceFormTimers::flushTableExistsCache();

    W4EMorphTenantProvider::$allowedProjectIdsByTenant = [];
    W4EMorphTenantProvider::$seenTenantIds = [];
    W4EMorphTenantForm::$canSeeTenantIds = [];

    W4ETimedForm::$startOn = TimerStart::StartButton;
    W4ETimedForm::$expiryMode = TimerExpiry::AutoSubmit;
    W4ETimedForm::$formGrace = 5;
    W4ETimedForm::$stepGrace = 120;
    W4ETimedForm::$closesAt = null;

    W4EQuizForm::$lastHandledData = null;
    W4EAnnotatedForm::$throwInHandle = false;
    W4EQueuedPaymentForm::$onBeforeSave = null;
});

// ---------------------------------------------------------------------------
// 1. Bot detection: Precognition header must NOT bypass non-submit routes
// ---------------------------------------------------------------------------

it('does not bypass VerifyBotDetection via Precognition header on non-submit routes', function (): void {
    config()->set('form-builder.bot_detection.enabled', true);
    config()->set('form-builder.bot_detection.detectors.fake_w4e', ['driver' => 'fake']);
    config()->set('form-builder.autosave.driver', 'database');
    $this->app->forgetScopedInstances();

    FormBuilder::register(W4EBotPaymentForm::class);
    FormBuilder::register(W4EBotAddressForm::class);
    FormBuilder::register(W4EBotUploadAndAutosaveForm::class);
    FormBuilder::register(W4EBotCapacityForm::class);
    FormBuilder::register(W4EBotQuizForm::class);

    $user = TestUser::query()->create(['name' => 'Bot User', 'email' => 'bot-precog@test.local']);
    $ownerKey = 'user:'.$user->id;
    $precog = ['Precognition' => 'true'];

    $payToken = w4eIssueToken(W4EBotPaymentForm::class, 'w4e-bot-payment', $ownerKey);
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $payToken, ...$precog])
        ->postJson(route('form-builder.payments.intent', ['formKey' => 'w4e-bot-payment', 'field' => 'payment']), [
            'values' => ['qty' => 2],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);

    $addrToken = w4eIssueToken(W4EBotAddressForm::class, 'w4e-bot-address', $ownerKey);
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $addrToken, ...$precog])
        ->postJson(route('form-builder.address.suggest', ['formKey' => 'w4e-bot-address', 'field' => 'billing.search']), [
            'query' => 'Downing',
            'sessionToken' => (string) Str::uuid(),
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $uploadToken = w4eIssueToken(W4EBotUploadAndAutosaveForm::class, 'w4e-bot-upload-autosave', $ownerKey, [
        'allowedUploads' => ['doc'],
    ]);
    $this->actingAs($user)
        ->withHeaders([
            'X-Form-Context-Token' => $uploadToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '5',
            'Upload-Metadata' => w4eEncodeTusMetadata(['filename' => 'doc.txt', 'filetype' => 'text/plain', 'field' => 'doc']),
            ...$precog,
        ])
        ->post(route('form-builder.uploads.tus.store', ['formKey' => 'w4e-bot-upload-autosave']))
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $uploadToken, ...$precog])
        ->postJson(route('form-builder.autosave.store', ['formKey' => 'w4e-bot-upload-autosave']), [
            'values' => ['title' => 'Draft'],
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $capToken = w4eIssueToken(W4EBotCapacityForm::class, 'w4e-bot-capacity', $ownerKey);
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $capToken, ...$precog])
        ->postJson(route('form-builder.capacity.holds.store', ['formKey' => 'w4e-bot-capacity']), [
            'field' => 'slot',
            'value' => 'one',
            'quantity' => 1,
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $quizToken = w4eIssueToken(W4EBotQuizForm::class, 'w4e-bot-quiz', $ownerKey);
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $quizToken, ...$precog])
        ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'w4e-bot-quiz']), [])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);
});

// ---------------------------------------------------------------------------
// 2. MorphToSelect tenant isolation via AbstractForm::submit()
// ---------------------------------------------------------------------------

it('propagates tenantId into MorphToSelect OptionContext and Type::canSee during submit', function (): void {
    FormBuilder::register(W4EMorphTenantForm::class);
    $user = TestUser::query()->create(['name' => 'Morph User', 'email' => 'morph-w4e@test.local']);
    $tenantAProject = Project::query()->create(['title' => 'Tenant A Project']);
    $tenantBProject = Project::query()->create(['title' => 'Tenant B Project']);
    $tag = Tag::query()->create(['name' => 'Tenant A Tag', 'slug' => 'tenant-a-tag']);

    W4EMorphTenantProvider::$allowedProjectIdsByTenant = [
        'tenant-a' => [$tenantAProject->id, $tag->id],
        'tenant-b' => [$tenantBProject->id],
    ];

    $activeTenant = 'tenant-a';
    FormBuilder::resolveTenantUsing(static function () use (&$activeTenant): string {
        return $activeTenant;
    });

    // Foreign-tenant Project rejected via OptionContext->tenantId in provider::validateValues().
    $tokenA = w4eIssueToken(W4EMorphTenantForm::class, 'w4e-morph-tenant', 'user:'.$user->id, ['tenantId' => 'tenant-a']);
    try {
        W4EMorphTenantForm::make()->submit(w4eMakeRequest($user, $tokenA, [
            'target' => ['type' => $tenantBProject->getMorphClass(), 'id' => $tenantBProject->id],
        ], tenantId: 'tenant-a'));
        test()->fail('Expected FormValidationException for foreign-tenant MorphToSelect record.');
    } catch (FormValidationException $exception) {
        expect($exception->errors())->toHaveKey('target');
    }

    expect(W4EMorphTenantProvider::$seenTenantIds)->toContain('tenant-a')
        ->and(W4EMorphTenantForm::$canSeeTenantIds)->toContain('tenant-a');

    // Type::canSee hides Tag for tenant-b while receiving tenantId in context.
    $activeTenant = 'tenant-b';
    $tokenB = w4eIssueToken(W4EMorphTenantForm::class, 'w4e-morph-tenant', 'user:'.$user->id, ['tenantId' => 'tenant-b']);
    try {
        W4EMorphTenantForm::make()->submit(w4eMakeRequest($user, $tokenB, [
            'target' => ['type' => $tag->getMorphClass(), 'id' => $tag->id],
        ], tenantId: 'tenant-b'));
        test()->fail('Expected FormValidationException for tenant-hidden MorphToSelect type.');
    } catch (FormValidationException $exception) {
        expect($exception->errors())->toHaveKey('target');
    }

    expect(W4EMorphTenantForm::$canSeeTenantIds)->toContain('tenant-b');

    // Own-tenant record succeeds.
    $result = W4EMorphTenantForm::make()->submit(w4eMakeRequest($user, $tokenB, [
        'target' => ['type' => $tenantBProject->getMorphClass(), 'id' => $tenantBProject->id],
    ], tenantId: 'tenant-b'));

    expect($result['target'])->toBe([
        'type' => $tenantBProject->getMorphClass(),
        'id' => $tenantBProject->id,
    ]);
});

// ---------------------------------------------------------------------------
// 3. Timers & WCAG 2.2.1 step extendability
// ---------------------------------------------------------------------------

it('enforces submit timer guards for expired headers, unstarted StartButton timers, locked/overdue steps, and raw X-Form-Timer-Start', function (): void {
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(W4ETimedForm::class);
    $user = TestUser::query()->create(['name' => 'Timer Submit User', 'email' => 'timer-submit-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $sessionRef = TimerService::sessionRefFromOwnerKey($ownerKey);
    $timers = app(TimerService::class);

    // Unstarted StartButton timer rejects submit (409 timer_expired for AutoSubmit, 423 timer_locked for Lock).
    W4ETimedForm::$expiryMode = TimerExpiry::AutoSubmit;
    $unstartedToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-unstarted-auto']);
    try {
        W4ETimedForm::make()->submit(w4eMakeRequest($user, $unstartedToken, ['reading' => 'A', 'essay' => 'B']));
        test()->fail('Expected FormBuilderException timer_expired for unstarted StartButton AutoSubmit timer.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }

    W4ETimedForm::$expiryMode = TimerExpiry::Lock;
    $unstartedLockToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-unstarted-lock']);
    try {
        W4ETimedForm::make()->submit(w4eMakeRequest($user, $unstartedLockToken, ['reading' => 'A', 'essay' => 'B']));
        test()->fail('Expected FormBuilderException timer_locked for unstarted StartButton Lock timer.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(423)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerLocked->value);
    }

    // X-Form-Timer-Expired past deadline + grace returns 409 timer_expired.
    W4ETimedForm::$expiryMode = TimerExpiry::AutoSubmit;
    W4ETimedForm::$formGrace = 30;
    $formCfg = (new W4ETimedForm)->getConfig()->getTimerConfig();
    expect($formCfg)->not->toBeNull();
    $expSession = $timers->start('w4e-timed', 1, $sessionRef, 'run-expired-hdr', 'form', 600, $formCfg);
    Carbon::setTestNow($now->addSeconds(631));
    CarbonImmutable::setTestNow($now->addSeconds(631));
    $expToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-expired-hdr']);
    try {
        W4ETimedForm::make()->submit(w4eMakeRequest(
            $user,
            $expToken,
            ['reading' => 'A', 'essay' => 'B'],
            headers: [EnforceFormTimers::TIMER_EXPIRED_HEADER => $expSession->id],
        ));
        test()->fail('Expected FormBuilderException timer_expired past deadline + grace.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }

    // Locks committed step value AND overdue running step value on submit.
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    W4ETimedForm::$stepGrace = 10;
    $stepCfg = new StepTimerConfig(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60], grace: 10);

    $timers->start('w4e-timed', 1, $sessionRef, 'run-committed-step', 'form', 600, $formCfg);
    $committedStep = $timers->start('w4e-timed', 1, $sessionRef, 'run-committed-step', 'step:part1', 300, $stepCfg);
    $timers->commitStep($committedStep, ['reading' => 'Committed Original'], ['reading'], $stepCfg);
    $committedToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-committed-step']);
    W4ETimedForm::make()->submit(w4eMakeRequest($user, $committedToken, ['reading' => 'Tampered', 'essay' => 'OK']));
    $committedStored = FormSubmission::query()->where('idempotency_key', 'run-committed-step')->firstOrFail();
    expect($committedStored->payload['reading'] ?? null)->toBe('Committed Original');

    $timers->start('w4e-timed', 1, $sessionRef, 'run-overdue-step', 'form', 600, $formCfg);
    $overdueStep = $timers->start('w4e-timed', 1, $sessionRef, 'run-overdue-step', 'step:part1', 300, $stepCfg);
    Carbon::setTestNow($now->addSeconds(311));
    CarbonImmutable::setTestNow($now->addSeconds(311));
    $overdueToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-overdue-step']);
    W4ETimedForm::make()->submit(w4eMakeRequest($user, $overdueToken, ['reading' => 'Late Tamper', 'essay' => 'OK']));
    $overdueStored = FormSubmission::query()->where('idempotency_key', 'run-overdue-step')->firstOrFail();
    expect($overdueStored->payload['reading'] ?? null)->toBeNull()
        ->and($overdueStep->fresh()?->status)->toBe(TimerStatus::Expired->value);

    // Accepts X-Form-Timer-Start header directly when EnforceFormTimers middleware attribute is absent.
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    W4ETimedForm::$startOn = TimerStart::FirstInteraction;
    $fiToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-fi-header']);
    $fiRequest = w4eMakeRequest(
        $user,
        $fiToken,
        ['reading' => 'Started', 'essay' => 'Done'],
        headers: [EnforceFormTimers::TIMER_START_HEADER => 'form'],
    );
    expect($fiRequest->attributes->has(EnforceFormTimers::TIMER_START_ATTRIBUTE))->toBeFalse();
    W4ETimedForm::make()->submit($fiRequest);
    $fiSession = FormTimedSession::query()->where('run_key', 'run-fi-header')->where('scope', 'form')->firstOrFail();
    expect($fiSession->status)->toBe(TimerStatus::Submitted->value);
});

it('exposes step timer extension metadata from own or inherited extendable config using extend_prompt_seconds', function (): void {
    config()->set('form-builder.timers.extend_prompt_seconds', 45);
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $timers = app(TimerService::class);
    $parentCfg = new TimerConfig(
        minutes: 10,
        essential: false,
        extendable: TimerExtension::by(minutes: 4, times: 10),
    );
    $stepOwnCfg = new StepTimerConfig(
        minutes: 3,
        onExpire: TimerExpiry::LockAndAdvance,
        extendable: TimerExtension::by(minutes: 2, times: 10),
    );
    $stepInheritCfg = new StepTimerConfig(
        minutes: 3,
        onExpire: TimerExpiry::LockAndAdvance,
    );

    $ownSession = $timers->start('w4e-state', 1, 'sess-1', 'run-own', 'step:part1', 180, $stepOwnCfg);
    $ownState = $timers->toState($ownSession, $stepOwnCfg, $parentCfg);
    expect($ownState->extension)->toBe([
        'seconds' => 120,
        'remaining' => 10,
        'promptSeconds' => 45,
    ]);

    $inheritSession = $timers->start('w4e-state', 1, 'sess-1', 'run-inherit', 'step:part1', 180, $stepInheritCfg, parentConfig: $parentCfg);
    $inheritState = $timers->toState($inheritSession, $stepInheritCfg, $parentCfg);
    expect($inheritState->extension)->toBe([
        'seconds' => 240,
        'remaining' => 10,
        'promptSeconds' => 45,
    ]);
});

it('handles POST /timer/extend on step timers with clamping, not_running, and extensions_exhausted', function (): void {
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(W4ETimedForm::class);
    FormBuilder::register(W4ETimedUnextendableStepForm::class);

    $user = TestUser::query()->create(['name' => 'Extend User', 'email' => 'extend-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $sessionRef = TimerService::sessionRefFromOwnerKey($ownerKey);
    $timers = app(TimerService::class);
    $formCfg = (new W4ETimedForm)->getConfig()->getTimerConfig();
    $stepCfg = new StepTimerConfig(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60], grace: 120);
    expect($formCfg)->not->toBeNull();

    // Clamp against running parent form deadline_at.
    $token = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-ext-clamp-running']);
    $parentRunning = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-clamp-running', 'form', 600, $formCfg);
    $parentRunning->deadline_at = $now->addMinutes(7);
    $parentRunning->save();
    $stepRunning = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-clamp-running', 'step:part1', 300, $stepCfg);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed']), ['timerId' => $stepRunning->id])
        ->assertOk()
        ->assertJsonPath('deadlineAt', $now->addMinutes(7)->toIso8601String())
        ->assertJsonPath('extension.remaining', 9);

    // Clamp against paused parent form deadline_at.
    $pausedToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-ext-clamp-paused']);
    $parentPaused = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-clamp-paused', 'form', 600, $formCfg);
    $parentPaused->deadline_at = $now->addMinutes(6);
    $parentPaused->save();
    $timers->pause($parentPaused, $formCfg);
    $stepPaused = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-clamp-paused', 'step:part1', 300, $stepCfg);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $pausedToken)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed']), ['timerId' => $stepPaused->id])
        ->assertOk()
        ->assertJsonPath('deadlineAt', $now->addMinutes(6)->toIso8601String());

    // Clamp against availableUntil.
    W4ETimedForm::$closesAt = $now->addMinutes(6)->addSeconds(30);
    $availToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-ext-avail']);
    $stepAvail = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-avail', 'step:part1', 300, $stepCfg);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $availToken)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed']), ['timerId' => $stepAvail->id])
        ->assertOk()
        ->assertJsonPath('deadlineAt', W4ETimedForm::$closesAt->toIso8601String());
    W4ETimedForm::$closesAt = null;

    // Exhausted extensions return 409 extensions_exhausted.
    $stepAvail->extensions_used = 10;
    $stepAvail->save();
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $availToken)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed']), ['timerId' => $stepAvail->id])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ExtensionsExhausted->value);

    // Committed step returns 409 not_running.
    $committedToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-ext-committed']);
    $stepCommitted = $timers->start('w4e-timed', 1, $sessionRef, 'run-ext-committed', 'step:part1', 300, $stepCfg);
    $timers->commitStep($stepCommitted, ['reading' => 'Done'], ['reading'], $stepCfg);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $committedToken)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed']), ['timerId' => $stepCommitted->id])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::NotRunning->value);

    // Unextendable step returns 409 extensions_exhausted.
    $unextToken = w4eIssueToken(W4ETimedUnextendableStepForm::class, 'w4e-timed-unextendable', $ownerKey, ['idempotencyKey' => 'run-unext']);
    $unextStep = $timers->start('w4e-timed-unextendable', 1, $sessionRef, 'run-unext', 'step:part1', 300, $stepCfg);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $unextToken)
        ->postJson(route('form-builder.timer.extend', ['formKey' => 'w4e-timed-unextendable']), ['timerId' => $unextStep->id])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ExtensionsExhausted->value);
});

it('rejects pause inside grace without expiring, marks expired past grace, and rejects expired/committed commitStep', function (): void {
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $timers = app(TimerService::class);
    $cfg = new TimerConfig(
        minutes: 5,
        grace: 30,
        essential: true,
        pausable: TimerPause::manual(maxPauses: 1, maxTotalMinutes: 5),
    );
    $session = $timers->start('w4e-pause', 1, 'sess-p', 'run-p', 'form', 300, $cfg);

    // Inside [deadline_at, deadline_at + grace] -> 409 timer_expired, status stays running.
    Carbon::setTestNow($now->addSeconds(315));
    CarbonImmutable::setTestNow($now->addSeconds(315));
    try {
        $timers->pause($session, $cfg);
        test()->fail('Expected FormBuilderException timer_expired inside grace.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }
    expect($session->fresh()?->status)->toBe(TimerStatus::Running->value);

    // Past deadline_at + grace -> 409 timer_expired, status transitions to expired.
    Carbon::setTestNow($now->addSeconds(331));
    CarbonImmutable::setTestNow($now->addSeconds(331));
    try {
        $timers->pause($session, $cfg);
        test()->fail('Expected FormBuilderException timer_expired past grace.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }
    expect($session->fresh()?->status)->toBe(TimerStatus::Expired->value);

    // commitStep rejects already-expired (409 timer_expired) and already-committed (409 not_running).
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    $stepCfg = new StepTimerConfig(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, grace: 10);
    $expiredStep = $timers->start('w4e-pause', 1, 'sess-p', 'run-step-exp', 'step:part1', 300, $stepCfg);
    $expiredStep->status = TimerStatus::Expired->value;
    $expiredStep->save();

    try {
        $timers->commitStep($expiredStep, ['reading' => 'Late'], ['reading'], $stepCfg);
        test()->fail('Expected timer_expired on already-expired step.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }

    $committedStep = $timers->start('w4e-pause', 1, 'sess-p', 'run-step-com', 'step:part1', 300, $stepCfg);
    $timers->commitStep($committedStep, ['reading' => 'First'], ['reading'], $stepCfg);

    try {
        $timers->commitStep($committedStep, ['reading' => 'Second'], ['reading'], $stepCfg);
        test()->fail('Expected not_running on already-committed step.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::NotRunning->value);
    }
});

it('scopes EnforceFormTimers null-tenant expiry strictly to NULL tenant rows with per-step grace while ExpireTimersCommand sweeps all tenants', function (): void {
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    W4ETimedForm::$formGrace = 5;
    W4ETimedForm::$stepGrace = 120;
    FormBuilder::register(W4ETimedForm::class);
    config()->set('form-builder.autosave.driver', 'database');

    $user = TestUser::query()->create(['name' => 'Tenant Timer User', 'email' => 'tenant-timer-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $sessionRef = TimerService::sessionRefFromOwnerKey($ownerKey);
    $timers = app(TimerService::class);
    $formCfg = (new W4ETimedForm)->getConfig()->getTimerConfig();
    $stepCfg = new StepTimerConfig(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60], grace: 120);
    expect($formCfg)->not->toBeNull();

    // Null-tenant form (grace 5s), null-tenant step (grace 120s), and tenant-a form (grace 5s).
    $nullForm = $timers->start('w4e-timed', 1, $sessionRef, 'run-null', 'form', 60, $formCfg, tenantId: null);
    $nullStep = $timers->start('w4e-timed', 1, $sessionRef, 'run-null', 'step:part1', 60, $stepCfg, tenantId: null);
    $tenantAForm = $timers->start('w4e-timed', 1, $sessionRef, 'run-ta', 'form', 60, $formCfg, tenantId: 'tenant-a');
    $tenantBForm = $timers->start('w4e-timed', 1, $sessionRef, 'run-tb', 'form', 60, $formCfg, tenantId: 'tenant-b');

    // Advance 60s past deadline (120s elapsed): exceeds form grace (5s), inside step grace (120s).
    Carbon::setTestNow($now->addSeconds(120));
    CarbonImmutable::setTestNow($now->addSeconds(120));

    $nullToken = w4eIssueToken(W4ETimedForm::class, 'w4e-timed', $ownerKey, ['idempotencyKey' => 'run-null', 'tenantId' => null]);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $nullToken)
        ->postJson(route('form-builder.autosave.store', ['formKey' => 'w4e-timed']), [
            'values' => ['reading' => 'Still going'],
        ])
        ->assertStatus(423)
        ->assertJsonPath('code', FormErrorCode::TimerLocked->value);

    // Null-tenant form expired, null-tenant step stayed running (per-step grace 120s), tenant-a/b untouched.
    expect($nullForm->fresh()?->status)->toBe(TimerStatus::Expired->value)
        ->and($nullStep->fresh()?->status)->toBe(TimerStatus::Running->value)
        ->and($tenantAForm->fresh()?->status)->toBe(TimerStatus::Running->value)
        ->and($tenantBForm->fresh()?->status)->toBe(TimerStatus::Running->value);

    // Advance past step grace as well and verify ExpireTimersCommand without --tenant sweeps ALL tenants.
    Carbon::setTestNow($now->addSeconds(200));
    CarbonImmutable::setTestNow($now->addSeconds(200));

    expect(Artisan::call('form-builder:expire-timers'))->toBe(Command::SUCCESS);
    expect($nullStep->fresh()?->status)->toBe(TimerStatus::Expired->value)
        ->and($tenantAForm->fresh()?->status)->toBe(TimerStatus::Expired->value)
        ->and($tenantBForm->fresh()?->status)->toBe(TimerStatus::Expired->value);
});

// ---------------------------------------------------------------------------
// 4. Quiz grading & locked_answers enforcement
// ---------------------------------------------------------------------------

it('grades CheckboxGroup and MultiSelect via Option::correct(), applies locked_answers to validated/payload/model, and rejects re-submitting closed attempts with 423 attempt_closed', function (): void {
    Event::fake([QuizAttemptSubmitted::class, QuizAttemptGraded::class, QuizPassed::class, QuizFailed::class]);
    FormBuilder::register(W4EQuizForm::class);

    $user = TestUser::query()->create(['name' => 'Quiz User', 'email' => 'quiz-w4e@test.local']);
    $project = Project::query()->create(['title' => 'Initial Title']);
    $quizService = app(QuizService::class);
    $quizConfig = (new W4EQuizForm)->getConfig()->getQuizConfig();
    expect($quizConfig)->not->toBeNull();

    $attempt = $quizService->startOrResumeAttempt(
        config: $quizConfig,
        formKey: 'w4e-quiz',
        formClass: W4EQuizForm::class,
        formVersion: 1,
        schemaHash: 'hash-w4e-quiz',
        respondentKey: 'user:'.$user->id,
        drawnQuestions: ['title', 'checks', 'multi'],
    );

    // Seed locked immediate-check answer for title.
    $attempt->locked_answers = [
        'title' => ['answer' => 'Locked Title', 'result' => ['outcome' => 'correct', 'awarded' => 1.0, 'max' => 1.0]],
    ];
    $attempt->save();

    $token = w4eIssueToken(W4EQuizForm::class, 'w4e-quiz', 'user:'.$user->id, [
        'idempotencyKey' => 'quiz-run-1',
        'attemptId' => $attempt->id,
        'subjectType' => Project::class,
        'subjectId' => $project->id,
    ]);

    $firstRequest = w4eMakeRequest($user, $token, [
        'title' => 'Tampered Title',
        'checks' => ['a', 'c'],
        'multi' => ['x', 'y'],
    ], headers: ['Accept' => 'application/json']);

    $firstResponse = W4EQuizForm::make()->forRecord($project)->submit($firstRequest);
    expect($firstResponse)->toBeInstanceOf(JsonResponse::class);
    /** @var array<string, mixed> $firstBody */
    $firstBody = $firstResponse->getData(true);
    expect($firstBody['contextToken'] ?? null)->toBeString();
    $rotated = ContextSigner::verify((string) $firstBody['contextToken'], $firstRequest, 'w4e-quiz');
    expect($rotated->attemptId)->toBeNull();

    $stored = FormSubmission::query()->where('idempotency_key', 'quiz-run-1')->firstOrFail();
    $attempt->refresh();
    $project->refresh();

    expect($attempt->status)->toBe('graded')
        ->and($attempt->score_raw)->toBe(5.0)
        ->and($attempt->score_max)->toBe(5.0)
        ->and($attempt->score_percent)->toBe(100.0)
        ->and($attempt->passed)->toBeTrue()
        ->and(W4EQuizForm::$lastHandledData['title'] ?? null)->toBe('Locked Title')
        ->and($stored->payload['title'] ?? null)->toBe('Locked Title')
        ->and($project->title)->toBe('Locked Title');

    Event::assertDispatchedTimes(QuizAttemptSubmitted::class, 1);
    Event::assertDispatchedTimes(QuizAttemptGraded::class, 1);

    // Re-submitting against an already-submitted attempt fails closed with 423 attempt_closed and ZERO duplicate events.
    $replayToken = w4eIssueToken(W4EQuizForm::class, 'w4e-quiz', 'user:'.$user->id, [
        'idempotencyKey' => 'quiz-run-2',
        'attemptId' => $attempt->id,
    ]);
    $replayResponse = W4EQuizForm::make()->submit(w4eMakeRequest($user, $replayToken, [
        'title' => 'Another Try',
        'checks' => ['b'],
        'multi' => ['z'],
    ], headers: ['Accept' => 'application/json']));

    expect($replayResponse)->toBeInstanceOf(JsonResponse::class)
        ->and($replayResponse->getStatusCode())->toBe(423)
        ->and($replayResponse->getData(true)['code'] ?? null)->toBe(FormErrorCode::AttemptClosed->value)
        ->and(FormSubmission::query()->where('idempotency_key', 'quiz-run-2')->exists())->toBeFalse();

    Event::assertDispatchedTimes(QuizAttemptSubmitted::class, 1);
    Event::assertDispatchedTimes(QuizAttemptGraded::class, 1);
});

it('throws 423 attempt_closed from QuizService::gradeAttempt() on non-in_progress attempts without emitting events', function (): void {
    Event::fake([QuizAttemptSubmitted::class, QuizAttemptGraded::class, QuizPassed::class, QuizFailed::class]);
    $quizService = app(QuizService::class);
    $config = new QuizConfig(passMark: 50.0);

    $attempt = $quizService->startOrResumeAttempt(
        config: $config,
        formKey: 'w4e-closed-quiz',
        formClass: W4EQuizForm::class,
        formVersion: 1,
        schemaHash: 'hash-closed',
        respondentKey: 'user:99',
        drawnQuestions: ['title'],
    );
    $attempt->status = 'submitted';
    $attempt->save();

    try {
        $quizService->gradeAttempt($attempt, $config, ['title' => 'Late'], [], []);
        test()->fail('Expected QuizAttemptException attempt_closed.');
    } catch (QuizAttemptException $exception) {
        expect($exception->statusCode)->toBe(423)
            ->and($exception->errorCode)->toBe(FormErrorCode::AttemptClosed->value);
    }

    Event::assertNotDispatched(QuizAttemptSubmitted::class);
    Event::assertNotDispatched(QuizAttemptGraded::class);
    Event::assertNotDispatched(QuizPassed::class);
    Event::assertNotDispatched(QuizFailed::class);
});

// ---------------------------------------------------------------------------
// 5. Annotations, tus lock timeouts, async finalization & S3 multipart
// ---------------------------------------------------------------------------

it('preserves original image on rollback when redactOriginal() is enabled and rejects unready uploads', function (): void {
    Storage::fake('local');
    FormBuilder::register(W4EAnnotatedForm::class);
    $this->app->instance(AnnotationRenderer::class, new AnnotationRenderer($this->app, new W4EStubAnnotationRenderer));

    $user = TestUser::query()->create(['name' => 'Annot User', 'email' => 'annot-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $png = w4eMinimalPng(32, 32);
    $sha256 = hash('sha256', $png);
    $ledger = app(TempUploadLedger::class);

    $cleanToken = 'tmp_'.strtolower((string) Str::uuid());
    $cleanPath = 'form-builder/tmp/'.substr($cleanToken, 4).'.png';
    Storage::disk('local')->put($cleanPath, $png);
    $cleanUpload = $ledger->create(new TempUploadData(
        token: $cleanToken,
        formKey: 'w4e-annotated',
        fieldPath: 'photo',
        ownerKey: $ownerKey,
        disk: 'local',
        path: $cleanPath,
        originalName: 'orig.png',
        size: strlen($png),
        expiresAt: CarbonImmutable::now('UTC')->addHours(24),
        status: TempUploadStatus::Clean,
        clientMime: 'image/png',
        detectedMime: 'image/png',
        extension: 'png',
        checksumSha256: $sha256,
        scanStatus: 'clean',
        meta: ['width' => 32, 'height' => 32],
    ));

    $layer = [
        'version' => 1,
        'image' => ['width' => 32, 'height' => 32, 'sha256' => $sha256],
        'shapes' => [
            ['id' => 'r1', 'type' => 'redact', 'rect' => [2, 2, 10, 10], 'color' => '#000000'],
        ],
    ];

    W4EAnnotatedForm::$throwInHandle = true;
    $token = w4eIssueToken(W4EAnnotatedForm::class, 'w4e-annotated', $ownerKey, [
        'allowedUploads' => ['photo'],
    ]);

    expect(static fn () => W4EAnnotatedForm::make()->submit(w4eMakeRequest($user, $token, [
        'photo' => ['token' => $cleanToken, 'annotation' => $layer],
    ])))->toThrow(RuntimeException::class, 'Simulated rollback after annotation rendering.');

    expect(Storage::disk('local')->exists($cleanPath))->toBeTrue()
        ->and($cleanUpload->fresh()?->status)->toBe(TempUploadStatus::Clean);

    // Pending scan upload is blocked fail-closed by ScanCoordinator before annotation rendering.
    W4EAnnotatedForm::$throwInHandle = false;
    $pendingToken = 'tmp_'.strtolower((string) Str::uuid());
    $pendingPath = 'form-builder/tmp/'.substr($pendingToken, 4).'.png';
    Storage::disk('local')->put($pendingPath, $png);
    $pendingUpload = $ledger->create(new TempUploadData(
        token: $pendingToken,
        formKey: 'w4e-annotated',
        fieldPath: 'photo',
        ownerKey: $ownerKey,
        disk: 'local',
        path: $pendingPath,
        originalName: 'pending.png',
        size: strlen($png),
        expiresAt: CarbonImmutable::now('UTC')->addHours(24),
        status: TempUploadStatus::Uploaded,
        clientMime: 'image/png',
        detectedMime: 'image/png',
        extension: 'png',
        checksumSha256: $sha256,
        scanStatus: 'pending',
        meta: ['width' => 32, 'height' => 32],
    ));

    $pendingReqToken = w4eIssueToken(W4EAnnotatedForm::class, 'w4e-annotated', $ownerKey, [
        'allowedUploads' => ['photo'],
    ]);

    try {
        W4EAnnotatedForm::make()->submit(w4eMakeRequest($user, $pendingReqToken, [
            'photo' => ['token' => $pendingToken, 'annotation' => $layer],
        ]));
        test()->fail('Expected UploadScanBlockedException for pending scan upload.');
    } catch (UploadScanBlockedException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->errorCode)->toBe(UploadScanBlockedException::ERROR_CODE)
            ->and($exception->translationKey)->toBe('upload.scan_pending');
    }
    expect(Storage::disk('local')->exists($pendingPath))->toBeTrue()
        ->and($pendingUpload->fresh()?->status)->toBe(TempUploadStatus::Uploaded);

    // Unready non-pending upload (uploaded + failed scan_status while form scanning is disabled) is rejected by annotation guard.
    $unreadyToken = 'tmp_'.strtolower((string) Str::uuid());
    $unreadyPath = 'form-builder/tmp/'.substr($unreadyToken, 4).'.png';
    Storage::disk('local')->put($unreadyPath, $png);
    $ledger->create(new TempUploadData(
        token: $unreadyToken,
        formKey: 'w4e-annotated',
        fieldPath: 'photo',
        ownerKey: $ownerKey,
        disk: 'local',
        path: $unreadyPath,
        originalName: 'unready.png',
        size: strlen($png),
        expiresAt: CarbonImmutable::now('UTC')->addHours(24),
        status: TempUploadStatus::Uploaded,
        clientMime: 'image/png',
        detectedMime: 'image/png',
        extension: 'png',
        checksumSha256: $sha256,
        scanStatus: 'failed',
        meta: ['width' => 32, 'height' => 32],
    ));

    $unreadyReqToken = w4eIssueToken(W4EAnnotatedForm::class, 'w4e-annotated', $ownerKey, [
        'allowedUploads' => ['photo'],
    ]);

    try {
        W4EAnnotatedForm::make()->submit(w4eMakeRequest($user, $unreadyReqToken, [
            'photo' => ['token' => $unreadyToken, 'annotation' => $layer],
        ]));
        test()->fail('Expected AnnotationRenderFailedException for unready upload.');
    } catch (AnnotationRenderFailedException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->errorCode)->toBe(FormErrorCode::AnnotationRenderFailed->value);
    }
});

it('maps LockTimeoutException to 409 in TusUploadDriver::appendChunk/abort and TusUploadController::destroy without Accept JSON header', function (): void {
    Storage::fake('local');
    FormBuilder::register(W4EBotUploadAndAutosaveForm::class);
    $user = TestUser::query()->create(['name' => 'Tus Lock User', 'email' => 'tus-lock-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $session = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'w4e-bot-upload-autosave',
        'field_path' => 'doc',
        'owner_key_hash' => hash('sha256', $ownerKey),
        'context_idempotency_hash' => hash('sha256', 'idem-tus-lock'),
        'status' => UploadSessionStatus::Active,
        'disk' => 'local',
        'path' => 'form-builder/tus/lock-test.bin',
        'upload_length' => 10,
        'upload_offset' => 0,
        'metadata' => [],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ]);

    $targetLockKey = "fb:tus:{$session->id}";
    Cache::extend('w4e_timeout', fn () => Cache::repository(new class($targetLockKey) extends ArrayStore
    {
        public function __construct(private readonly string $targetLockKey) {}

        public function lock($name, $seconds = 0, $owner = null)
        {
            if ($name === $this->targetLockKey) {
                return w4eTimeoutLock();
            }

            return parent::lock($name, $seconds, $owner);
        }
    }));
    config()->set('cache.stores.w4e_timeout', ['driver' => 'w4e_timeout']);
    config()->set('cache.default', 'w4e_timeout');

    $driver = app(TusUploadDriver::class);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'hello');
    rewind($stream);

    try {
        $driver->appendChunk($session, 0, $stream);
        test()->fail('Expected 409 ResumableUploadException on appendChunk lock timeout.');
    } catch (ResumableUploadException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::SessionNotActive->value);
    } finally {
        fclose($stream);
    }

    try {
        $driver->abort($session);
        test()->fail('Expected 409 ResumableUploadException on abort lock timeout.');
    } catch (ResumableUploadException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::SessionNotActive->value);
    }

    $token = w4eIssueToken(W4EBotUploadAndAutosaveForm::class, 'w4e-bot-upload-autosave', $ownerKey, [
        'idempotencyKey' => 'idem-tus-lock',
        'allowedUploads' => ['doc'],
    ]);

    $this->actingAs($user)
        ->withHeaders([
            'X-Form-Context-Token' => $token,
            'Tus-Resumable' => '1.0.0',
            'Accept' => 'text/html',
        ])
        ->delete(route('form-builder.uploads.tus.destroy', [
            'formKey' => 'w4e-bot-upload-autosave',
            'id' => $session->id,
        ]))
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::SessionNotActive->value);
});

it('preserves per-form FileScanningConfig overrides on async finalization and does not markFailed on ledger failure when alreadyClaimed', function (): void {
    Queue::fake();
    Storage::fake('local');
    config()->set('form-builder.resumable_uploads.finalize_sync_max_bytes', 100);

    $asyncSession = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'w4e-async-scan',
        'field_path' => 'video',
        'owner_key_hash' => hash('sha256', 'user:1'),
        'context_idempotency_hash' => hash('sha256', 'idem-async-1'),
        'status' => UploadSessionStatus::Active,
        'disk' => 'local',
        'path' => 'form-builder/tus/async.bin',
        'upload_length' => 500,
        'upload_offset' => 500,
        'metadata' => [],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ]);

    $scanConfig = FileScanningConfig::make(
        enabled: true,
        driver: 'fake',
        mode: ScanMode::Async,
        syncMaxBytes: 256,
        timeoutSeconds: 45,
        queue: 'custom-scans',
        maxAttempts: 5,
        onError: 'allow',
    );

    app(FinalizeResumableUpload::class)->finalize(
        session: $asyncSession,
        request: new CompleteUploadRequest(acceptedTypes: ['text/plain']),
        ownerKey: 'user:1',
        scanConfig: $scanConfig,
    );

    Queue::assertPushed(FinalizeResumableUploadJob::class, static function (FinalizeResumableUploadJob $job) use ($asyncSession): bool {
        return $job->sessionId === $asyncSession->id
            && ($job->scanOverrides['driver'] ?? null) === 'fake'
            && ($job->scanOverrides['mode'] ?? null) === ScanMode::Async->value
            && ($job->scanOverrides['sync_max_bytes'] ?? null) === 256
            && ($job->scanOverrides['timeout_seconds'] ?? null) === 45
            && ($job->scanOverrides['queue'] ?? null) === 'custom-scans'
            && ($job->scanOverrides['max_attempts'] ?? null) === 5
            && ($job->scanOverrides['on_error'] ?? null) === 'allow';
    });

    // When alreadyClaimed is true and createLedgerRecord() throws, status stays completing (not failed).
    $stagingPath = 'form-builder/tus/claimed-ledger-fail.txt';
    Storage::disk('local')->put($stagingPath, 'hello');
    $claimedSession = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'w4e-async-scan',
        'field_path' => 'video',
        'owner_key_hash' => hash('sha256', 'user:1'),
        'context_idempotency_hash' => hash('sha256', 'idem-claimed-fail'),
        'status' => UploadSessionStatus::Completing,
        'disk' => 'local',
        'path' => $stagingPath,
        'upload_length' => 5,
        'upload_offset' => 5,
        'metadata' => ['filename' => 'hello.txt', 'mime' => 'text/plain'],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ]);

    $failingLedger = Mockery::mock(TempUploadRepositoryContract::class);
    $failingLedger->shouldReceive('create')->once()->andThrow(new RuntimeException('Simulated ledger write failure'));

    $finalizer = new FinalizeResumableUpload(
        manager: app(ResumableUploadManager::class),
        ledger: $failingLedger,
        container: $this->app,
    );

    expect(static fn () => $finalizer->runFinalization(
        session: $claimedSession,
        request: new CompleteUploadRequest(acceptedTypes: ['text/plain']),
        ownerKey: 'user:1',
        alreadyClaimed: true,
    ))->toThrow(RuntimeException::class, 'Simulated ledger write failure');

    expect($claimedSession->fresh()?->status)->toBe(UploadSessionStatus::Completing);
});

it('verifies S3MultipartUploadDriver s3_completed headObject shortcut, NoSuchUpload fallback, and FinalizeResumableUpload revert/fail behavior', function (): void {
    Storage::fake('local');
    $fakeS3 = new W4EFakeS3Client;
    $fakeS3->objectContent = 'hello';
    $this->app->instance(S3MultipartClientContract::class, $fakeS3);

    $driver = app(S3MultipartUploadDriver::class);
    $baseAttrs = [
        'protocol' => S3MultipartUploadDriver::PROTOCOL,
        'form_key' => 'w4e-s3',
        'field_path' => 'video',
        'owner_key_hash' => hash('sha256', 'user:1'),
        'disk' => 's3',
        'path' => 'uploads/video.txt',
        'upload_length' => 5,
        'part_size' => S3MultipartUploadDriver::MIN_PART_SIZE_BYTES,
        'part_count' => 1,
        's3_upload_id' => 'mpu-w4e',
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ];

    // s3_completed === true skips listParts() and verifies via headObject().
    $completedSession = FormUploadSession::query()->create([
        ...$baseAttrs,
        'context_idempotency_hash' => hash('sha256', 'idem-s3-done'),
        'status' => UploadSessionStatus::Completing,
        'metadata' => ['s3_completed' => true],
    ]);
    $completedObj = $driver->completeAlreadyClaimed($completedSession, new CompleteUploadRequest);
    expect($completedObj->size)->toBe(5)
        ->and($fakeS3->listPartsCalls)->toBe(0)
        ->and($fakeS3->headObjectCalls)->toBe(1);

    // NoSuchUpload from listParts() falls back to headObject() and marks s3_completed = true.
    $fakeS3->listPartsException = new RuntimeException('NoSuchUpload: The specified upload does not exist.');
    $fallbackSession = FormUploadSession::query()->create([
        ...$baseAttrs,
        'context_idempotency_hash' => hash('sha256', 'idem-s3-fallback'),
        'status' => UploadSessionStatus::Completing,
        'metadata' => [],
    ]);
    $fallbackObj = $driver->completeAlreadyClaimed($fallbackSession, new CompleteUploadRequest);
    expect($fallbackObj->size)->toBe(5)
        ->and($fakeS3->listPartsCalls)->toBe(1)
        ->and($fakeS3->headObjectCalls)->toBe(2)
        ->and($fallbackSession->fresh()?->metadata['s3_completed'] ?? false)->toBeTrue();

    // Sync runFinalization() reverts completing -> active before s3_completed on unexpected Throwable.
    $fakeS3->listPartsException = new RuntimeException('Transient S3 outage');
    $revertSession = FormUploadSession::query()->create([
        ...$baseAttrs,
        'context_idempotency_hash' => hash('sha256', 'idem-s3-revert'),
        'status' => UploadSessionStatus::Active,
        'metadata' => [],
    ]);
    try {
        app(FinalizeResumableUpload::class)->runFinalization(
            session: $revertSession,
            request: new CompleteUploadRequest(acceptedTypes: ['text/plain']),
            ownerKey: 'user:1',
            alreadyClaimed: false,
        );
        test()->fail('Expected RuntimeException on transient S3 outage.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Failed to complete S3 multipart upload.')
            ->and($exception->getPrevious()?->getMessage())->toBe('Transient S3 outage');
    }
    expect($revertSession->fresh()?->status)->toBe(UploadSessionStatus::Active);

    // Sync runFinalization() marks failed after s3_completed === true on unexpected Throwable.
    $fakeS3->listPartsException = null;
    $fakeS3->headObjectException = new RuntimeException('HeadObject outage after complete');
    $failAfterComplete = FormUploadSession::query()->create([
        ...$baseAttrs,
        'context_idempotency_hash' => hash('sha256', 'idem-s3-fail'),
        'status' => UploadSessionStatus::Active,
        'metadata' => ['s3_completed' => true],
    ]);
    try {
        app(FinalizeResumableUpload::class)->runFinalization(
            session: $failAfterComplete,
            request: new CompleteUploadRequest(acceptedTypes: ['text/plain']),
            ownerKey: 'user:1',
            alreadyClaimed: false,
        );
        test()->fail('Expected RuntimeException on HeadObject outage after complete.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Failed to complete S3 multipart upload.')
            ->and($exception->getPrevious()?->getMessage())->toBe('HeadObject outage after complete');
    }
    expect($failAfterComplete->fresh()?->status)->toBe(UploadSessionStatus::Failed)
        ->and($failAfterComplete->fresh()?->error)->toBe('finalize_failed');
});

// ---------------------------------------------------------------------------
// 6. Capacity: last-seat hold conversion, quantityFrom, waitlist ack, ordering
// ---------------------------------------------------------------------------

it('converts active last-seat hold, honors quantityFrom, and reads _waitlist_acknowledged during submit', function (): void {
    FormBuilder::register(W4ECapacityForm::class);
    $store = app(DatabaseCapacityStore::class);
    $pool = new PoolKey('w4e-cap-pool', null);
    $store->syncCapacities($pool, ['am' => 2, 'pm' => 10]);

    $user = TestUser::query()->create(['name' => 'Cap User', 'email' => 'cap-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;
    $claimant = ClaimantRef::forSession($ownerKey, 'cap-run-1', 'session');
    $hold = $store->hold($pool, 'am', 2, $claimant, CarbonImmutable::now('UTC')->addMinutes(10));

    $token = w4eIssueToken(W4ECapacityForm::class, 'w4e-capacity', $ownerKey, ['idempotencyKey' => 'cap-run-1']);
    W4ECapacityForm::make()->submit(w4eMakeRequest($user, $token, [
        'seats' => 2,
        'session' => 'am',
        '_capacity_holds' => ['session' => ['am' => $hold->holdToken]],
    ]));

    $amPool = FormCapacityPool::query()->where('pool_key', 'w4e-cap-pool')->where('option_value', 'am')->firstOrFail();
    expect($amPool->confirmed_count)->toBe(2)
        ->and($amPool->held_count)->toBe(0)
        ->and(FormCapacityClaim::query()->whereKey($hold->id)->firstOrFail()->status)->toBe('confirmed');

    // Full pool with _waitlist_acknowledged = true creates a waitlisted claim honoring quantityFrom().
    $waitToken = w4eIssueToken(W4ECapacityForm::class, 'w4e-capacity', $ownerKey, ['idempotencyKey' => 'cap-run-2']);
    W4ECapacityForm::make()->submit(w4eMakeRequest($user, $waitToken, [
        'seats' => 2,
        'session' => 'am',
        '_waitlist_acknowledged' => true,
    ]));

    $amPool->refresh();
    expect($amPool->waitlist_count)->toBe(2);
    $waitClaim = FormCapacityClaim::query()
        ->where('pool_id', $amPool->id)
        ->where('status', 'waitlisted')
        ->firstOrFail();
    expect($waitClaim->quantity)->toBe(2);
});

it('releases expired holds across multiple pools in ascending pool_id order and prevents double-increment on expired hold token', function (): void {
    $now = CarbonImmutable::parse('2026-12-20T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $store = app(DatabaseCapacityStore::class);
    $poolLow = new PoolKey('w4e-order-low', null);
    $poolHigh = new PoolKey('w4e-order-high', null);
    $store->syncCapacities($poolLow, ['opt' => 2]);
    $store->syncCapacities($poolHigh, ['opt' => 2]);

    $lowRow = FormCapacityPool::query()->where('pool_key', 'w4e-order-low')->where('option_value', 'opt')->firstOrFail();
    $highRow = FormCapacityPool::query()->where('pool_key', 'w4e-order-high')->where('option_value', 'opt')->firstOrFail();
    expect($lowRow->id)->toBeLessThan($highRow->id);

    $expiredHoldLow = $store->hold($poolLow, 'opt', 1, ClaimantRef::forSession('u1', 'r1', 'f'), $now->addMinute());
    $expiredHoldHigh = $store->hold($poolHigh, 'opt', 1, ClaimantRef::forSession('u2', 'r2', 'f'), $now->addMinute());

    Carbon::setTestNow($now->addMinutes(2));
    CarbonImmutable::setTestNow($now->addMinutes(2));

    /** @var list<int> $expiredLookupOrder */
    $expiredLookupOrder = [];
    /** @var list<int> $holdLookupOrder */
    $holdLookupOrder = [];
    DB::listen(static function (QueryExecuted $query) use (&$expiredLookupOrder, &$holdLookupOrder, $lowRow, $highRow): void {
        if (
            str_starts_with(strtolower(ltrim($query->sql)), 'select ')
            && str_contains($query->sql, 'expires_at')
            && str_contains($query->sql, 'pool_id')
        ) {
            foreach ($query->bindings as $binding) {
                if (! is_int($binding) || ! in_array($binding, [$lowRow->id, $highRow->id], true)) {
                    continue;
                }

                if (str_contains($query->sql, '<=')) {
                    $expiredLookupOrder[] = $binding;
                } elseif (str_contains($query->sql, ' > ')) {
                    $holdLookupOrder[] = $binding;
                }
            }
        }
    });

    // Pass items intentionally out of order [high, low].
    $claims = $store->confirmMany([
        ['pool' => $poolHigh, 'value' => 'opt', 'quantity' => 1, 'holdToken' => $expiredHoldHigh->holdToken],
        ['pool' => $poolLow, 'value' => 'opt', 'quantity' => 1, 'holdToken' => $expiredHoldLow->holdToken],
    ], ClaimantRef::forSession('u3', 'r3', 'form'));

    expect($claims)->toHaveCount(2)
        ->and($expiredLookupOrder)->toBe([$lowRow->id, $highRow->id])
        ->and($holdLookupOrder)->toBe([$lowRow->id, $highRow->id]);

    // Both expired holds released and confirmed_count incremented by exactly 1 (never double-incremented to 2).
    $lowRow->refresh();
    $highRow->refresh();
    expect($lowRow->held_count)->toBe(0)
        ->and($lowRow->confirmed_count)->toBe(1)
        ->and($highRow->held_count)->toBe(0)
        ->and($highRow->confirmed_count)->toBe(1);
});

// ---------------------------------------------------------------------------
// 7. Payments: V2 formulas, queued consume/replay, status guards, CLI tenant
// ---------------------------------------------------------------------------

it('evaluates V2 formulas in PaymentController::quote() and intent() under engine_version = 2', function (): void {
    config()->set('form-builder.logic.engine_version', 2);
    Payments::fake();
    FormBuilder::register(W4EPaymentV2Form::class);

    $user = TestUser::query()->create(['name' => 'V2 Pay User', 'email' => 'v2pay-w4e@test.local']);
    $token = w4eIssueToken(W4EPaymentV2Form::class, 'w4e-payment-v2', 'user:'.$user->id);

    // qty * 10 + len(trim('  ab  ')) = 20 + 2 = 22 GBP = 2200 minor units (trim() is V2-only).
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson(route('form-builder.payments.quote', ['formKey' => 'w4e-payment-v2', 'field' => 'payment']), [
            'values' => ['qty' => 2, 'note' => '  ab  '],
        ])
        ->assertOk()
        ->assertJson([
            'amount' => 2200,
            'currency' => 'gbp',
            'required' => true,
        ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson(route('form-builder.payments.intent', ['formKey' => 'w4e-payment-v2', 'field' => 'payment']), [
            'values' => ['qty' => 2, 'note' => '  ab  '],
        ])
        ->assertOk()
        ->assertJsonPath('amount', 2200)
        ->assertJsonPath('currency', 'gbp')
        ->assertJsonPath('required', true);
});

it('atomically consumes FormPayment on queued submit and rejects replay with 409', function (): void {
    Queue::fake();
    Event::fake([PaymentConsumed::class]);
    FormBuilder::register(W4EQueuedPaymentForm::class);

    $user = TestUser::query()->create(['name' => 'Queued Pay User', 'email' => 'qpay-w4e@test.local']);
    ['payment' => $payment, 'intentId' => $intentId] = w4eSeedPayment(
        formKey: 'w4e-queued-payment',
        formClass: W4EQueuedPaymentForm::class,
        fieldPath: 'payment',
        idempotencyKey: 'qpay-run-1',
        amount: 3000,
    );

    $token1 = w4eIssueToken(W4EQueuedPaymentForm::class, 'w4e-queued-payment', 'user:'.$user->id, ['idempotencyKey' => 'qpay-run-1']);
    W4EQueuedPaymentForm::make()->submit(w4eMakeRequest($user, $token1, [
        'qty' => 2,
        'payment' => ['paymentId' => $payment->id, 'intentId' => $intentId],
    ]));

    $payment->refresh();
    expect($payment->consumed_at)->not->toBeNull()
        ->and($payment->submission_id)->not->toBeNull();
    Event::assertDispatchedTimes(PaymentConsumed::class, 1);

    // Concurrent race/replay after validation passes throws 409 payment_already_consumed.
    ['payment' => $racedPayment, 'intentId' => $racedIntentId] = w4eSeedPayment(
        formKey: 'w4e-queued-payment',
        formClass: W4EQueuedPaymentForm::class,
        fieldPath: 'payment',
        idempotencyKey: 'qpay-run-race',
        amount: 3000,
    );
    W4EQueuedPaymentForm::$onBeforeSave = static function () use ($racedPayment): void {
        FormPayment::query()->whereKey($racedPayment->id)->update(['consumed_at' => CarbonImmutable::now('UTC')]);
    };

    $tokenRace = w4eIssueToken(W4EQueuedPaymentForm::class, 'w4e-queued-payment', 'user:'.$user->id, ['idempotencyKey' => 'qpay-run-race']);
    try {
        W4EQueuedPaymentForm::make()->submit(w4eMakeRequest($user, $tokenRace, [
            'qty' => 2,
            'payment' => ['paymentId' => $racedPayment->id, 'intentId' => $racedIntentId],
        ]));
        test()->fail('Expected 409 FormBuilderException on queued payment replay.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::PaymentAlreadyConsumed->value);
    }

    expect(DB::table('form_deferred_submissions')->where('idempotency_key', 'qpay-run-race')->exists())->toBeFalse();
});

it('rejects consumeAtomically for orphan_refund_in_progress, Refunded, and PartiallyRefunded payments', function (): void {
    Event::fake([PaymentConsumed::class]);
    $service = app(PaymentService::class);

    ['payment' => $orphanPay] = w4eSeedPayment('w4e-p', W4EQueuedPaymentForm::class, 'payment', 'op-1', 1000, [
        'status' => PaymentStatus::Succeeded,
        'metadata' => ['orphan_refund_in_progress' => true],
    ]);
    ['payment' => $refundedPay] = w4eSeedPayment('w4e-p', W4EQueuedPaymentForm::class, 'payment', 'op-2', 1000, [
        'status' => PaymentStatus::Refunded,
    ]);
    ['payment' => $partialPay] = w4eSeedPayment('w4e-p', W4EQueuedPaymentForm::class, 'payment', 'op-3', 1000, [
        'status' => PaymentStatus::PartiallyRefunded,
    ]);

    expect($service->consumeAtomically($orphanPay, 'sub-1'))->toBeFalse()
        ->and($service->consumeAtomically($refundedPay, 'sub-2'))->toBeFalse()
        ->and($service->consumeAtomically($partialPay, 'sub-3'))->toBeFalse()
        ->and($orphanPay->fresh()?->consumed_at)->toBeNull()
        ->and($refundedPay->fresh()?->consumed_at)->toBeNull()
        ->and($partialPay->fresh()?->consumed_at)->toBeNull();

    Event::assertNotDispatched(PaymentConsumed::class);
});

it('returns FAILURE cleanly from ReconcilePaymentsCommand on malformed --tenant', function (): void {
    $exit = Artisan::call('form-builder:reconcile-payments', ['--tenant' => '../bad']);
    expect($exit)->toBe(Command::FAILURE);
});

// ---------------------------------------------------------------------------
// 8. Validation, linter & multi-select Combobox companion
// ---------------------------------------------------------------------------

it('fails DurationInput storeAs(Seconds) validation with 422 on P1Y and years array input', function (): void {
    FormBuilder::register(W4EDurationForm::class);
    $user = TestUser::query()->create(['name' => 'Duration User', 'email' => 'duration-w4e@test.local']);
    $ownerKey = 'user:'.$user->id;

    $field = DurationInput::make('duration')
        ->label('Duration')
        ->units(['hours', 'minutes'])
        ->storeAs(DurationStorage::Seconds);

    $validator = app(FormValidator::class);
    expect($validator->validate([$field], ['duration' => 'P1Y'], 'w4e-duration')['errors'])->toHaveKey('duration')
        ->and($validator->validate([$field], ['duration' => ['years' => 1]], 'w4e-duration')['errors'])->toHaveKey('duration');

    foreach (['P1Y', ['years' => 1]] as $invalidDuration) {
        $token = w4eIssueToken(W4EDurationForm::class, 'w4e-duration', $ownerKey);
        try {
            W4EDurationForm::make()->submit(w4eMakeRequest($user, $token, ['duration' => $invalidDuration]));
            test()->fail('Expected 422 FormValidationException for invalid DurationInput.');
        } catch (FormValidationException $exception) {
            expect($exception->status)->toBe(422)
                ->and($exception->errors())->toHaveKey('duration');
        }
    }
});

it('rejects UTF-16LE and UTF-16BE DOCTYPE and ENTITY XML payloads in ValidXml', function (): void {
    $rule = new ValidXml(maxBytes: 1024);

    foreach (['UTF-16LE', 'UTF-16BE'] as $encoding) {
        $doctype = mb_convert_encoding('<!DOCTYPE root><root/>', $encoding, 'UTF-8');
        $entity = mb_convert_encoding('<!ENTITY xxe "boom"><root/>', $encoding, 'UTF-8');

        expect(Validator::make(['xml' => $doctype], ['xml' => [$rule]])->fails())->toBeTrue()
            ->and(Validator::make(['xml' => $entity], ['xml' => [$rule]])->fails())->toBeTrue();
    }
});

it('rejects excess anchors and aliases in ValidYaml', function (): void {
    if (! class_exists('Symfony\\Component\\Yaml\\Yaml')) {
        expect(static fn () => ValidYaml::assertDependencyAvailable())
            ->toThrow(MissingFieldDependencyException::class);

        $this->markTestSkipped('symfony/yaml is not installed.');
    }

    $tooManyAnchors = implode("\n", array_map(
        static fn (int $i): string => "k{$i}: &a{$i} val{$i}",
        range(1, 11),
    ));

    $tooManyAliases = "base: &b1 val\n".implode("\n", array_map(
        static fn (int $i): string => "r{$i}: *b1",
        range(1, 21),
    ));

    expect(Validator::make(['yaml' => $tooManyAnchors], ['yaml' => [new ValidYaml]])->fails())->toBeTrue()
        ->and(Validator::make(['yaml' => $tooManyAliases], ['yaml' => [new ValidYaml]])->fails())->toBeTrue();
});

it('does not emit duplicate payment_guest_missing_bot_detection when payment_bot_detection_recommended is already emitted', function (): void {
    $report = app(FormLinter::class)->lint(new W4EPaymentGuestLintForm, 'w4e-payment-guest-lint');
    $rules = array_column($report['diagnostics'], 'rule');

    expect($rules)->toContain('payment_bot_detection_recommended')
        ->and($rules)->not->toContain('payment_guest_missing_bot_detection');
});

it('uses Condition::contains for multi-select Combobox companion other() in both SchemaSerializer and AbstractForm::expandCompanionNodesForServer', function (): void {
    $form = new W4EComboboxCompanionForm;

    // SchemaSerializer intentionally hides implicit companion nodes from UI JSON (WeakMap)
    // and exposes the companion specification under the parent Combobox node's `other` metadata.
    $serializer = app(SchemaSerializer::class);
    $serialized = $serializer->serialize($form);
    expect(collect($serialized['schema'])->firstWhere('name', 'tags_other'))->toBeNull();

    $serializedParent = collect($serialized['schema'])->firstWhere('name', 'tags');
    expect($serializedParent)->not->toBeNull()
        ->and($serializedParent['component'] ?? null)->toBe('combobox')
        ->and($serializedParent['props']['multiple'] ?? null)->toBeTrue()
        ->and($serializedParent['other']['path'] ?? null)->toBe('tags_other')
        ->and($serializedParent['other']['value'] ?? null)->toBe('__other__')
        ->and($serializedParent['other']['inputLabel'] ?? null)->toBe('Specify tag');

    // SchemaSerializer::expandCompanionNodes() builds the implicit companion with Condition::contains.
    $serializerMethod = new ReflectionMethod(SchemaSerializer::class, 'expandCompanionNodes');
    /** @var list<object> $serializerExpanded */
    $serializerExpanded = $serializerMethod->invoke($serializer, $form->schema());
    $serializerCompanion = null;
    foreach ($serializerExpanded as $node) {
        if (method_exists($node, 'getName') && $node->getName() === 'tags_other') {
            $serializerCompanion = $node;
            break;
        }
    }

    expect($serializerCompanion)->not->toBeNull();
    $serializerCondition = $serializerCompanion->getVisibleCondition();
    expect($serializerCondition)->not->toBeNull()
        ->and($serializerCondition->operator)->toBe(Operator::Contains)
        ->and($serializerCondition->field)->toBe('tags')
        ->and($serializerCondition->value)->toBe('__other__');

    // AbstractForm::expandCompanionNodesForServer() output.
    $method = new ReflectionMethod(AbstractForm::class, 'expandCompanionNodesForServer');
    /** @var list<object> $expanded */
    $expanded = $method->invoke($form, $form->schema());
    $serverCompanion = null;
    foreach ($expanded as $node) {
        if (method_exists($node, 'getName') && $node->getName() === 'tags_other') {
            $serverCompanion = $node;
            break;
        }
    }

    expect($serverCompanion)->not->toBeNull();
    $condition = $serverCompanion->getVisibleCondition();
    expect($condition)->not->toBeNull()
        ->and($condition->operator)->toBe(Operator::Contains)
        ->and($condition->field)->toBe('tags')
        ->and($condition->value)->toBe('__other__');
});

// ---------------------------------------------------------------------------
// 6. Gate 4E Cycle 3 security & savepoint regressions
// ---------------------------------------------------------------------------

it('rejects consumeAtomically on refund metadata flags and non-allowlisted statuses and defers PaymentConsumed until commit', function (): void {
    Event::fake([PaymentConsumed::class]);
    $service = app(PaymentService::class);

    $blockedCases = [
        ['mismatch_refund_in_progress', PaymentStatus::Succeeded, ['mismatch_refund_in_progress' => true]],
        ['mismatch_refunded', PaymentStatus::Succeeded, ['mismatch_refunded' => true]],
        ['orphan_refunded', PaymentStatus::Succeeded, ['orphan_refunded' => true]],
        ['orphan_refund_in_progress', PaymentStatus::Succeeded, ['orphan_refund_in_progress' => true]],
        ['disputed', PaymentStatus::Disputed, []],
        ['canceled', PaymentStatus::Canceled, []],
        ['failed', PaymentStatus::Failed, []],
    ];

    foreach ($blockedCases as [$label, $status, $metadata]) {
        ['payment' => $payment] = w4eSeedPayment(
            'w4e-pay-v2',
            W4EPaymentV2Form::class,
            'payment',
            'consume-block-'.$label,
            1500,
            ['status' => $status, 'metadata' => $metadata],
        );

        expect($service->consumeAtomically($payment, 'sub-'.$label))->toBeFalse();
        expect($payment->fresh()?->consumed_at)->toBeNull();
    }

    Event::assertNotDispatched(PaymentConsumed::class);

    // Savepoint rollback inside an outer transaction must NOT emit PaymentConsumed.
    ['payment' => $rollbackPay] = w4eSeedPayment(
        'w4e-pay-v2',
        W4EPaymentV2Form::class,
        'payment',
        'consume-rollback',
        1500,
        ['status' => PaymentStatus::Succeeded],
    );

    try {
        DB::transaction(static function () use ($service, $rollbackPay): void {
            expect($service->consumeAtomically($rollbackPay, 'sub-rollback'))->toBeTrue();
            throw new RuntimeException('Force outer rollback.');
        });
        test()->fail('Expected outer transaction rollback exception.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Force outer rollback.');
    }

    expect($rollbackPay->fresh()?->consumed_at)->toBeNull();
    Event::assertNotDispatched(PaymentConsumed::class);

    // Allowlisted status commits and dispatches PaymentConsumed after commit.
    ['payment' => $okPay] = w4eSeedPayment(
        'w4e-pay-v2',
        W4EPaymentV2Form::class,
        'payment',
        'consume-ok',
        1500,
        ['status' => PaymentStatus::Processing],
    );

    expect($service->consumeAtomically($okPay, 'sub-ok'))->toBeTrue();
    expect($okPay->fresh()?->consumed_at)->not->toBeNull();
    Event::assertDispatchedTimes(PaymentConsumed::class, 1);
});

it('refuses to refund or cancel consumed, orphan-refunding, or non-refundable payments in handleAmountMismatch', function (): void {
    Event::fake([PaymentRefunded::class, PaymentAmountMismatched::class]);
    $fake = Payments::fake();
    $service = app(PaymentService::class);

    $cases = [
        ['consumed', PaymentStatus::Succeeded, ['consumed_at' => CarbonImmutable::now('UTC')]],
        ['orphan_in_progress', PaymentStatus::Succeeded, ['metadata' => ['orphan_refund_in_progress' => true]]],
        ['orphan_refunded', PaymentStatus::Succeeded, ['metadata' => ['orphan_refunded' => true]]],
        ['disputed', PaymentStatus::Disputed, []],
        ['canceled', PaymentStatus::Canceled, []],
    ];

    foreach ($cases as [$label, $status, $overrides]) {
        ['payment' => $payment, 'intentId' => $intentId] = w4eSeedPayment(
            'w4e-pay-v2',
            W4EPaymentV2Form::class,
            'payment',
            'mismatch-guard-'.$label,
            1500,
            ['status' => $status, ...$overrides],
        );

        // Simulate a stale succeeded gateway intent to prove DB status/guards govern the decision.
        $staleIntent = new GatewayIntent(
            id: $intentId,
            status: PaymentStatus::Succeeded->value,
            amount: 1500,
            currency: 'gbp',
            clientSecret: $intentId.'_secret',
            livemode: false,
            metadata: ['fb_payment_id' => $payment->id, 'fb_form_key' => 'w4e-pay-v2'],
        );

        $service->handleAmountMismatch($payment, $staleIntent, 3000, 'gbp', AmountMismatch::RefundAndRetry, $fake);

        $fresh = $payment->fresh();
        expect($fresh?->metadata['mismatch_refund_in_progress'] ?? null)->toBeNull();
    }

    expect($fake->refunds)->toBe([])
        ->and($fake->cancellations)->toBe([]);
    Event::assertNotDispatched(PaymentRefunded::class);
    Event::assertDispatchedTimes(PaymentAmountMismatched::class, count($cases));
});

it('skips mismatch-refunding, mismatch-refunded, disputed, and canceled payments in reconcile', function (): void {
    Event::fake([PaymentRefunded::class, PaymentOrphaned::class]);
    $fake = Payments::fake();
    $service = app(PaymentService::class);
    $staleAt = CarbonImmutable::now('UTC')->subMinutes(90);

    $cases = [
        ['mismatch_in_progress', PaymentStatus::Succeeded, ['mismatch_refund_in_progress' => true]],
        ['mismatch_refunded', PaymentStatus::Succeeded, ['mismatch_refunded' => true]],
        ['disputed', PaymentStatus::Disputed, []],
        ['canceled', PaymentStatus::Canceled, []],
    ];

    foreach ($cases as [$label, $status, $metadata]) {
        ['payment' => $payment] = w4eSeedPayment(
            'w4e-pay-v2',
            W4EPaymentV2Form::class,
            'payment',
            'reconcile-skip-'.$label,
            2000,
            ['status' => $status, 'metadata' => $metadata],
        );
        DB::table('form_payments')->where('id', $payment->id)->update(['updated_at' => $staleAt]);
    }

    $result = $service->reconcile(orphanMinutes: 30, orphanAction: 'refund');

    expect($result['orphans'])->toBe(0)
        ->and($result['refunded'])->toBe(0)
        ->and($result['failed'])->toBe(0)
        ->and($fake->refunds)->toBe([]);
    Event::assertNotDispatched(PaymentRefunded::class);
    Event::assertNotDispatched(PaymentOrphaned::class);
});

it('defers QuizService::gradeAttempt events until outer transaction commit', function (): void {
    Event::fake([QuizAttemptSubmitted::class, QuizAttemptGraded::class, QuizPassed::class, QuizFailed::class]);
    $quizService = app(QuizService::class);
    $config = new QuizConfig(passMark: 50.0);

    $attempt = $quizService->startOrResumeAttempt(
        config: $config,
        formKey: 'w4e-quiz-after-commit',
        formClass: W4EQuizForm::class,
        formVersion: 1,
        schemaHash: 'hash-after-commit',
        respondentKey: 'user:77',
        drawnQuestions: ['title'],
    );

    try {
        DB::transaction(static function () use ($quizService, $attempt, $config): void {
            $quizService->gradeAttempt($attempt, $config, ['title' => 'Locked Title'], [], []);
            throw new RuntimeException('Abort quiz outer tx.');
        });
        test()->fail('Expected outer transaction abort exception.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Abort quiz outer tx.');
    }

    expect($attempt->fresh()?->status)->toBe('in_progress');
    Event::assertNotDispatched(QuizAttemptSubmitted::class);
    Event::assertNotDispatched(QuizAttemptGraded::class);
    Event::assertNotDispatched(QuizPassed::class);
    Event::assertNotDispatched(QuizFailed::class);
});

it('rejects step extend when parent form timer is submitted or non-WarnOnly expired and allows clamped extend under WarnOnly expired parent', function (): void {
    $now = CarbonImmutable::parse('2026-12-23T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $timers = app(TimerService::class);
    $stepCfg = new StepTimerConfig(
        minutes: 5,
        onExpire: TimerExpiry::LockAndAdvance,
        warnAt: [60],
        grace: 30,
        extendable: TimerExtension::by(minutes: 2, times: 2),
    );

    // 1. Submitted parent rejects step extension with 409 timer_expired.
    $submittedParentCfg = new TimerConfig(
        minutes: 10,
        startOn: TimerStart::StartButton,
        onExpire: TimerExpiry::AutoSubmit,
        grace: 30,
        essential: true,
    );
    $submittedParent = $timers->start('w4e-timed', 1, 'sref-sub', 'run-sub', 'form', 600, $submittedParentCfg);
    $submittedStep = $timers->start('w4e-timed', 1, 'sref-sub', 'run-sub', 'step:part1', 300, $stepCfg);
    $timers->markSubmitted($submittedParent);

    try {
        $timers->extend($submittedStep, $stepCfg, parentConfig: $submittedParentCfg);
        test()->fail('Expected 409 timer_expired for submitted parent.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }

    // 2. Non-WarnOnly expired parent rejects step extension with 409 timer_expired.
    $autoParentCfg = new TimerConfig(
        minutes: 10,
        startOn: TimerStart::StartButton,
        onExpire: TimerExpiry::AutoSubmit,
        grace: 30,
        essential: true,
    );
    $autoParent = $timers->start('w4e-timed', 1, 'sref-exp', 'run-exp', 'form', 600, $autoParentCfg);
    $autoStep = $timers->start('w4e-timed', 1, 'sref-exp', 'run-exp', 'step:part1', 300, $stepCfg);
    $autoParent->status = TimerStatus::Expired->value;
    $autoParent->expired_at = $now;
    $autoParent->save();

    try {
        $timers->extend($autoStep, $stepCfg, parentConfig: $autoParentCfg);
        test()->fail('Expected 409 timer_expired for non-WarnOnly expired parent.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
    }

    // 3. WarnOnly expired parent allows step extension clamped to parent deadline_at.
    $warnParentCfg = new TimerConfig(
        minutes: 10,
        startOn: TimerStart::StartButton,
        onExpire: TimerExpiry::WarnOnly,
        grace: 30,
        essential: true,
    );
    $parentDeadline = $now->addSeconds(360);
    $warnParent = $timers->start('w4e-timed', 1, 'sref-warn', 'run-warn', 'form', 600, $warnParentCfg);
    $warnParent->status = TimerStatus::Expired->value;
    $warnParent->expired_at = $now;
    $warnParent->deadline_at = $parentDeadline;
    $warnParent->save();
    $warnStep = $timers->start('w4e-timed', 1, 'sref-warn', 'run-warn', 'step:part1', 300, $stepCfg);

    $extended = $timers->extend($warnStep, $stepCfg, parentConfig: $warnParentCfg);
    expect($extended->extensions_used)->toBe(1)
        ->and($extended->deadline_at?->equalTo($parentDeadline))->toBeTrue();
});

it('inherits parent TimerConfig graceSeconds in TimerService::commitStep when step grace is null', function (): void {
    $now = CarbonImmutable::parse('2026-12-23T12:00:00Z');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.timers.grace_seconds', 5);
    $timers = app(TimerService::class);
    $parentCfg = new TimerConfig(
        minutes: 10,
        startOn: TimerStart::StartButton,
        onExpire: TimerExpiry::AutoSubmit,
        grace: 120,
        essential: true,
    );
    $stepCfg = new StepTimerConfig(
        minutes: 5,
        onExpire: TimerExpiry::LockAndAdvance,
        warnAt: [60],
        grace: null,
    );

    $step = $timers->start('w4e-timed', 1, 'sref-grace', 'run-grace', 'step:part1', 300, $stepCfg, parentConfig: $parentCfg);

    // 60s past deadline exceeds global default grace (5s) but is inside parent grace (120s).
    Carbon::setTestNow($now->addSeconds(360));
    CarbonImmutable::setTestNow($now->addSeconds(360));

    $committed = $timers->commitStep($step, ['reading' => 'Within parent grace'], ['reading'], $stepCfg, $parentCfg);
    expect($committed->status)->toBe(TimerStatus::Committed->value)
        ->and($committed->committed_values)->toBe(['reading' => 'Within parent grace']);
});
