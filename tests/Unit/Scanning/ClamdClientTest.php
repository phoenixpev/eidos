<?php

declare(strict_types=1);

use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Scanning\ClamdClient;
use Eidos\Forms\Scanning\ScannerHealth;

/**
 * Start an isolated mock clamd TCP server on an ephemeral loopback port using a child PHP process.
 *
 * Works identically on Windows and Linux without pcntl_fork or Unix domain socket dependencies.
 *
 * @param  array<string, mixed>  $config
 * @return array{process: resource, pipes: array<int, resource>, uri: string, logPath: string, files: list<string>}
 */
function clamdTestStartMockServer(array $config = []): array
{
    $scriptPath = tempnam(sys_get_temp_dir(), 'fb_clamd_srv_');
    $configPath = tempnam(sys_get_temp_dir(), 'fb_clamd_cfg_');
    $logPath = tempnam(sys_get_temp_dir(), 'fb_clamd_log_');

    if ($scriptPath === false || $configPath === false || $logPath === false) {
        throw new RuntimeException('Unable to allocate temporary files for mock clamd server.');
    }

    $serverScript = <<<'PHP'
    <?php

    declare(strict_types=1);

    $configPath = $argv[1] ?? '';
    $logPath = $argv[2] ?? '';
    $rawConfig = file_get_contents($configPath);
    $config = is_string($rawConfig) ? json_decode($rawConfig, true) : null;
    if (! is_array($config)) {
        fwrite(STDERR, "Invalid mock clamd config.\n");
        exit(1);
    }

    $errno = 0;
    $errstr = '';
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (! is_resource($server)) {
        fwrite(STDERR, "Failed to bind mock clamd socket: {$errstr} ({$errno}).\n");
        exit(1);
    }

    $address = stream_socket_get_name($server, false);
    if (! is_string($address) || $address === '') {
        fclose($server);
        fwrite(STDERR, "Failed to determine mock clamd address.\n");
        exit(1);
    }

    fwrite(STDOUT, "READY tcp://{$address}\n");
    fflush(STDOUT);

    $readExact = static function ($stream, int $length): ?string {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    };

    $maxConnections = isset($config['max_connections']) && is_int($config['max_connections'])
        ? max(1, $config['max_connections'])
        : 1;

    for ($connectionIndex = 0; $connectionIndex < $maxConnections; $connectionIndex++) {
        $conn = @stream_socket_accept($server, 10);
        if (! is_resource($conn)) {
            break;
        }

        stream_set_blocking($conn, true);
        stream_set_timeout($conn, 10, 0);

        $command = '';
        while (strlen($command) < 64) {
            $byte = fread($conn, 1);
            if ($byte === false || $byte === '' || $byte === "\0") {
                break;
            }
            $command .= $byte;
        }

        $record = [
            'command' => $command,
            'chunk_lengths' => [],
            'raw_headers' => [],
            'saw_terminator' => false,
            'payload_length' => 0,
            'payload_sha256' => null,
            'payload' => '',
        ];

        if ($command === 'zPING') {
            $pingResponse = isset($config['ping_response']) && is_string($config['ping_response'])
                ? $config['ping_response']
                : "PONG\0";
            file_put_contents($logPath, json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
            if ($pingResponse !== '') {
                fwrite($conn, $pingResponse);
                fflush($conn);
            }
        } elseif ($command === 'zVERSION') {
            $versionResponse = isset($config['version_response']) && is_string($config['version_response'])
                ? $config['version_response']
                : "ClamAV 1.4.2/27500/Mon Dec 21 00:00:00 2026\0";
            file_put_contents($logPath, json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
            if ($versionResponse !== '') {
                fwrite($conn, $versionResponse);
                fflush($conn);
            }
        } elseif ($command === 'zINSTREAM') {
            $payload = '';
            $earlyResponse = isset($config['early_response']) && is_string($config['early_response'])
                ? $config['early_response']
                : null;
            $earlyAfterChunks = isset($config['early_after_chunks']) && is_int($config['early_after_chunks'])
                ? max(1, $config['early_after_chunks'])
                : 1;
            $chunksRead = 0;
            $sentEarly = false;

            while (true) {
                $header = $readExact($conn, 4);
                if ($header === null) {
                    break;
                }

                $unpacked = unpack('Nlen', $header);
                $length = is_array($unpacked) ? (int) $unpacked['len'] : -1;
                $record['raw_headers'][] = bin2hex($header);
                $record['chunk_lengths'][] = $length;

                if ($length === 0) {
                    $record['saw_terminator'] = true;
                    break;
                }

                $chunk = $readExact($conn, $length);
                if ($chunk === null) {
                    break;
                }

                $payload .= $chunk;
                $chunksRead++;

                if ($earlyResponse !== null && $chunksRead >= $earlyAfterChunks) {
                    $record['payload_length'] = strlen($payload);
                    $record['payload_sha256'] = hash('sha256', $payload);
                    if (($config['record_payload'] ?? false) === true) {
                        $record['payload'] = $payload;
                    }
                    file_put_contents($logPath, json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
                    fwrite($conn, $earlyResponse);
                    fflush($conn);
                    @stream_socket_shutdown($conn, STREAM_SHUT_WR);
                    while (! feof($conn)) {
                        $drain = fread($conn, 4096);
                        if ($drain === false || $drain === '') {
                            break;
                        }
                    }
                    $sentEarly = true;
                    break;
                }
            }

            if (! $sentEarly) {
                $record['payload_length'] = strlen($payload);
                $record['payload_sha256'] = hash('sha256', $payload);
                if (($config['record_payload'] ?? false) === true) {
                    $record['payload'] = $payload;
                }
                file_put_contents($logPath, json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

                $delayMs = isset($config['instream_delay_ms']) && is_int($config['instream_delay_ms'])
                    ? max(0, $config['instream_delay_ms'])
                    : 0;
                if ($delayMs > 0) {
                    usleep($delayMs * 1000);
                }

                $instreamResponse = array_key_exists('instream_response', $config) && is_string($config['instream_response'])
                    ? $config['instream_response']
                    : "stream: OK\0";
                if ($instreamResponse !== '') {
                    fwrite($conn, $instreamResponse);
                    fflush($conn);
                }
            }
        } else {
            file_put_contents($logPath, json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }

        fclose($conn);
    }

    fclose($server);
    PHP;

    file_put_contents($scriptPath, $serverScript);
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    file_put_contents($logPath, '');

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    /** @var array<int, resource> $pipes */
    $pipes = [];
    $process = proc_open([PHP_BINARY, $scriptPath, $configPath, $logPath], $descriptors, $pipes);
    if (! is_resource($process)) {
        @unlink($scriptPath);
        @unlink($configPath);
        @unlink($logPath);

        throw new RuntimeException('Unable to spawn mock clamd process.');
    }

    $readyLine = fgets($pipes[1]);
    if (! is_string($readyLine) || ! str_starts_with(trim($readyLine), 'READY tcp://')) {
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }
        proc_close($process);
        @unlink($scriptPath);
        @unlink($configPath);
        @unlink($logPath);

        throw new RuntimeException('Mock clamd server failed to start: '.trim(is_string($stderr) ? $stderr : ''));
    }

    return [
        'process' => $process,
        'pipes' => $pipes,
        'uri' => substr(trim($readyLine), strlen('READY ')),
        'logPath' => $logPath,
        'files' => [$scriptPath, $configPath, $logPath],
    ];
}

/**
 * @param  array{process: resource, pipes: array<int, resource>, uri: string, logPath: string, files: list<string>}  $server
 */
function clamdTestStopMockServer(array $server): void
{
    foreach ($server['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    $status = proc_get_status($server['process']);
    if ($status['running']) {
        proc_terminate($server['process']);
    }

    proc_close($server['process']);

    foreach ($server['files'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

/**
 * @param  array{process: resource, pipes: array<int, resource>, uri: string, logPath: string, files: list<string>}  $server
 * @return list<array{
 *     command: string,
 *     chunk_lengths: list<int>,
 *     raw_headers: list<string>,
 *     saw_terminator: bool,
 *     payload_length: int,
 *     payload_sha256: string|null,
 *     payload: string,
 * }>
 */
function clamdTestReadCapture(array $server): array
{
    $raw = file_get_contents($server['logPath']);
    if (! is_string($raw) || trim($raw) === '') {
        return [];
    }

    $records = [];
    foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
        if ($line === '') {
            continue;
        }

        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            /** @var array{command: string, chunk_lengths: list<int>, raw_headers: list<string>, saw_terminator: bool, payload_length: int, payload_sha256: string|null, payload: string} $decoded */
            $records[] = $decoded;
        }
    }

    return $records;
}

function clamdTestClosedPortUri(): string
{
    $errno = 0;
    $errstr = '';
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (! is_resource($socket)) {
        throw new RuntimeException("Unable to bind ephemeral port: {$errstr} ({$errno}).");
    }

    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    if (! is_string($address) || $address === '') {
        throw new RuntimeException('Unable to read ephemeral socket address.');
    }

    return 'tcp://'.$address;
}

it('streams multi-chunk payloads with zINSTREAM, big-endian pack(N) framing, and zero terminator', function (): void {
    $payload = str_repeat('ABCDEFGHIJ', 5); // 50 bytes -> 16 + 16 + 16 + 2 + 0
    $server = clamdTestStartMockServer([
        'instream_response' => "stream: OK\0",
        'record_payload' => true,
    ]);

    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, $payload);
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, strlen($payload));
        $captured = clamdTestReadCapture($server);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Clean)
        ->and($result->engine)->toBe('clamav')
        ->and($result->signatures)->toBe([])
        ->and($result->reason)->toBeNull();

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['command'])->toBe('zINSTREAM')
        ->and($captured[0]['chunk_lengths'])->toBe([16, 16, 16, 2, 0])
        ->and($captured[0]['raw_headers'])->toBe(['00000010', '00000010', '00000010', '00000002', '00000000'])
        ->and($captured[0]['saw_terminator'])->toBeTrue()
        ->and($captured[0]['payload_length'])->toBe(50)
        ->and($captured[0]['payload'])->toBe($payload)
        ->and($captured[0]['payload_sha256'])->toBe(hash('sha256', $payload));
});

it('sends only zINSTREAM and zero terminator for an empty zero-byte stream', function (): void {
    $server = clamdTestStartMockServer(['instream_response' => "stream: OK\0"]);
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));

    try {
        $client = new ClamdClient(socket: $server['uri'], chunkBytes: 16, streamMaxLength: 1024);
        $result = $client->scanStream($stream, 0);
        $captured = clamdTestReadCapture($server);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Clean)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['command'])->toBe('zINSTREAM')
        ->and($captured[0]['chunk_lengths'])->toBe([0])
        ->and($captured[0]['raw_headers'])->toBe(['00000000'])
        ->and($captured[0]['saw_terminator'])->toBeTrue()
        ->and($captured[0]['payload_length'])->toBe(0);
});

it('parses FOUND signatures, INSTREAM size limit errors, generic errors, timeout text, invalid responses, and empty responses', function (
    string $response,
    ScanStatus $expectedStatus,
    array $expectedSignatures,
    ?string $expectedReason,
): void {
    $server = clamdTestStartMockServer(['instream_response' => $response]);
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, 'sample-payload-bytes');
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, 20);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe($expectedStatus)
        ->and($result->signatures)->toBe($expectedSignatures)
        ->and($result->reason)->toBe($expectedReason)
        ->and($result->engine)->toBe('clamav');
})->with([
    'infected signature' => [
        "stream: Eicar-Test-Signature FOUND\0",
        ScanStatus::Infected,
        ['Eicar-Test-Signature'],
        null,
    ],
    'size limit error' => [
        "INSTREAM size limit exceeded. ERROR\0",
        ScanStatus::Unscannable,
        [],
        'size_limit',
    ],
    'generic scanner error' => [
        "Can't allocate memory ERROR\0",
        ScanStatus::Error,
        [],
        'scanner_error',
    ],
    'timed out response' => [
        "COMMAND TIMED OUT\0",
        ScanStatus::Error,
        [],
        'timeout',
    ],
    'invalid garbage response' => [
        "UNRECOGNIZED REPLY\0",
        ScanStatus::Error,
        [],
        'invalid_response',
    ],
    'empty response' => [
        '',
        ScanStatus::Error,
        [],
        'empty_response',
    ],
]);

it('handles early INSTREAM size limit errors when clamd responds before terminator', function (): void {
    $server = clamdTestStartMockServer([
        'early_response' => "INSTREAM size limit exceeded. ERROR\0",
        'early_after_chunks' => 1,
    ]);
    $payload = str_repeat('Z', 64);
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, $payload);
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, strlen($payload));
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Unscannable)
        ->and($result->reason)->toBe('size_limit')
        ->and($result->engine)->toBe('clamav');
});

it('returns timeout error when clamd does not respond within readTimeoutSeconds', function (): void {
    $server = clamdTestStartMockServer([
        'instream_delay_ms' => 2500,
        'instream_response' => "stream: OK\0",
    ]);
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, 'slow-scan-body');
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 1,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, 14);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Error)
        ->and($result->reason)->toBe('timeout')
        ->and($result->engine)->toBe('clamav');
});

it('rejects oversized targets before connecting for both scanStream and scanFile', function (): void {
    $errno = 0;
    $errstr = '';
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($listener)->not->toBeFalse();
    assert(is_resource($listener));

    $address = stream_socket_get_name($listener, false);
    expect($address)->toBeString();
    assert(is_string($address));

    $tempPath = tempnam(sys_get_temp_dir(), 'fb_clamd_big_');
    expect($tempPath)->not->toBeFalse();
    assert(is_string($tempPath));
    file_put_contents($tempPath, str_repeat('X', 32));

    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, str_repeat('X', 32));
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: 'tcp://'.$address,
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 2,
            chunkBytes: 16,
            streamMaxLength: 16,
        );

        $streamResult = $client->scanStream($stream, 32);
        $fileResult = $client->scanFile($tempPath);

        $read = [$listener];
        $write = null;
        $except = null;
        $accepted = stream_select($read, $write, $except, 0, 100_000);
    } finally {
        fclose($stream);
        fclose($listener);
        @unlink($tempPath);
    }

    expect($streamResult->status)->toBe(ScanStatus::Unscannable)
        ->and($streamResult->reason)->toBe('size_limit')
        ->and($streamResult->engine)->toBe('clamav')
        ->and($fileResult->status)->toBe(ScanStatus::Unscannable)
        ->and($fileResult->reason)->toBe('size_limit')
        ->and($fileResult->engine)->toBe('clamav')
        ->and($accepted)->toBe(0);
});

it('aborts streaming with unscannable size_limit when actual stream exceeds streamMaxLength despite smaller declared size', function (): void {
    $server = clamdTestStartMockServer(['instream_response' => "stream: OK\0"]);
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, str_repeat('Y', 40));
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 20,
        );

        $result = $client->scanStream($stream, 10);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Unscannable)
        ->and($result->reason)->toBe('size_limit')
        ->and($result->engine)->toBe('clamav');
});

it('streams files from disk via scanFile and returns clean result', function (): void {
    $payload = str_repeat('0123456789', 4);
    $tempPath = tempnam(sys_get_temp_dir(), 'fb_clamd_file_');
    expect($tempPath)->not->toBeFalse();
    assert(is_string($tempPath));
    file_put_contents($tempPath, $payload);

    $server = clamdTestStartMockServer(['instream_response' => "stream: OK\0"]);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanFile($tempPath);
        $captured = clamdTestReadCapture($server);
    } finally {
        clamdTestStopMockServer($server);
        @unlink($tempPath);
    }

    expect($result->status)->toBe(ScanStatus::Clean)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['chunk_lengths'])->toBe([16, 16, 8, 0])
        ->and($captured[0]['saw_terminator'])->toBeTrue()
        ->and($captured[0]['payload_sha256'])->toBe(hash('sha256', $payload));
});

it('validates negative sizes, invalid streams, and unreadable file paths', function (): void {
    $client = new ClamdClient(socket: 'tcp://127.0.0.1:3310');
    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));

    try {
        $negative = $client->scanStream($stream, -1);
        $invalidStream = $client->scanStream('not-a-resource', 10);
        $emptyPath = $client->scanFile('');
        $nullBytePath = $client->scanFile("safe.txt\0.php");
        $missingFile = $client->scanFile(sys_get_temp_dir().'/does-not-exist-'.uniqid('', true).'.bin');
    } finally {
        fclose($stream);
    }

    expect($negative->status)->toBe(ScanStatus::Error)->and($negative->reason)->toBe('invalid_size')
        ->and($invalidStream->status)->toBe(ScanStatus::Error)->and($invalidStream->reason)->toBe('invalid_stream')
        ->and($emptyPath->status)->toBe(ScanStatus::Error)->and($emptyPath->reason)->toBe('read_failed')
        ->and($nullBytePath->status)->toBe(ScanStatus::Error)->and($nullBytePath->reason)->toBe('read_failed')
        ->and($missingFile->status)->toBe(ScanStatus::Error)->and($missingFile->reason)->toBe('read_failed');
});

it('rejects invalid socket schemes, empty URIs, control characters, and out-of-range constructor options', function (string $socket): void {
    expect(static fn (): ClamdClient => new ClamdClient(socket: $socket))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'php scheme' => ['php://memory'],
    'http scheme' => ['http://127.0.0.1:3310'],
    'https scheme' => ['https://127.0.0.1:3310'],
    'file scheme' => ['file:///tmp/clamd.ctl'],
    'empty tcp host' => ['tcp://'],
    'empty unix path' => ['unix://'],
    'newline injection' => ["tcp://127.0.0.1:3310\n"],
    'crlf injection' => ["tcp://127.0.0.1:3310\r\n"],
    'null byte' => ["unix:///tmp/clamd.ctl\0"],
    'unit separator' => ["tcp://127.0.0.1:3310\x1f"],
    'del char' => ["tcp://127.0.0.1:3310\x7f"],
]);

it('rejects non-positive timeouts, out-of-range chunk_bytes, and non-positive stream_max_length', function (): void {
    expect(static fn (): ClamdClient => new ClamdClient(socket: 'tcp://127.0.0.1:3310', connectTimeoutSeconds: 0))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn (): ClamdClient => new ClamdClient(socket: 'tcp://127.0.0.1:3310', readTimeoutSeconds: 0))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn (): ClamdClient => new ClamdClient(socket: 'tcp://127.0.0.1:3310', chunkBytes: 0))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn (): ClamdClient => new ClamdClient(socket: 'tcp://127.0.0.1:3310', chunkBytes: 16_777_217))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn (): ClamdClient => new ClamdClient(socket: 'tcp://127.0.0.1:3310', streamMaxLength: 0))
        ->toThrow(InvalidArgumentException::class);
});

it('supports zPING, zVERSION sanitization, and health() reporting with latency and version', function (): void {
    $rawVersion = "ClamAV\x01 1.4.2/27500\x07 ".str_repeat('V', 140)."\r\n\0";
    $server = clamdTestStartMockServer([
        'max_connections' => 4,
        'ping_response' => "PONG\0",
        'version_response' => $rawVersion,
    ]);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
        );

        $pong = $client->ping();
        $version = $client->version();
        $health = $client->health();
        $captured = clamdTestReadCapture($server);
    } finally {
        clamdTestStopMockServer($server);
    }

    expect($pong)->toBeTrue()
        ->and($version)->toBeString()
        ->and(strlen((string) $version))->toBe(128)
        ->and((string) $version)->toStartWith('ClamAV 1.4.2/27500 ')
        ->and(preg_match('/[\x00-\x1f\x7f]/', (string) $version))->toBe(0)
        ->and($health)->toBeInstanceOf(ScannerHealth::class)
        ->and($health->healthy)->toBeTrue()
        ->and($health->driver)->toBe('clamav')
        ->and($health->engineVersion)->toBe($version)
        ->and($health->reason)->toBeNull()
        ->and($health->latencyMs)->toBeInt()->toBeGreaterThanOrEqual(0);

    expect(array_column($captured, 'command'))->toBe(['zPING', 'zVERSION', 'zPING', 'zVERSION']);
});

it('marks health() unhealthy with invalid_response when zPING does not return PONG', function (): void {
    $server = clamdTestStartMockServer([
        'max_connections' => 2,
        'ping_response' => "UNKNOWN\0",
    ]);

    try {
        $client = new ClamdClient(socket: $server['uri'], connectTimeoutSeconds: 2, readTimeoutSeconds: 5);
        $pong = $client->ping();
        $health = $client->health();
    } finally {
        clamdTestStopMockServer($server);
    }

    expect($pong)->toBeFalse()
        ->and($health->healthy)->toBeFalse()
        ->and($health->driver)->toBe('clamav')
        ->and($health->reason)->toBe('invalid_response')
        ->and($health->latencyMs)->toBeInt()->toBeGreaterThanOrEqual(0);
});

it('classifies closed loopback port failures as connection_refused on scanStream and health()', function (): void {
    $closedUri = clamdTestClosedPortUri();
    $client = new ClamdClient(
        socket: $closedUri,
        connectTimeoutSeconds: 5,
        readTimeoutSeconds: 2,
    );

    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, 'hello');
    rewind($stream);

    try {
        $scanResult = $client->scanStream($stream, 5);
        $health = $client->health();
    } finally {
        fclose($stream);
    }

    expect($scanResult->status)->toBe(ScanStatus::Error)
        ->and($scanResult->reason)->toBe('connection_refused')
        ->and($scanResult->engine)->toBe('clamav')
        ->and($health->healthy)->toBeFalse()
        ->and($health->driver)->toBe('clamav')
        ->and($health->reason)->toBe('connection_refused')
        ->and($health->latencyMs)->toBeInt()->toBeGreaterThanOrEqual(0);
});

it('returns truncated_read without sending zero terminator when the source stream ends before targetSize', function (): void {
    $payload = '0123456789'; // 10 bytes, declared as 20
    $server = clamdTestStartMockServer([
        'instream_response' => "stream: OK\0",
        'record_payload' => true,
    ]);

    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, $payload);
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, 20);

        $deadline = hrtime(true) + 2_000_000_000;
        while (hrtime(true) < $deadline && proc_get_status($server['process'])['running']) {
            usleep(10_000);
        }

        $captured = clamdTestReadCapture($server);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Error)
        ->and($result->reason)->toBe('truncated_read')
        ->and($result->engine)->toBe('clamav')
        ->and($result->signatures)->toBe([]);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['command'])->toBe('zINSTREAM')
        ->and($captured[0]['chunk_lengths'])->toBe([10])
        ->and($captured[0]['raw_headers'])->toBe(['0000000a'])
        ->and($captured[0]['raw_headers'])->not->toContain('00000000')
        ->and($captured[0]['saw_terminator'])->toBeFalse()
        ->and($captured[0]['payload_length'])->toBe(10)
        ->and($captured[0]['payload'])->toBe($payload);
});

it('returns truncated_response when clamd closes the socket after non-empty output without a NUL terminator', function (): void {
    $server = clamdTestStartMockServer([
        'instream_response' => 'stream: OK',
    ]);

    $stream = fopen('php://memory', 'rb+');
    expect($stream)->not->toBeFalse();
    assert(is_resource($stream));
    fwrite($stream, 'hello');
    rewind($stream);

    try {
        $client = new ClamdClient(
            socket: $server['uri'],
            connectTimeoutSeconds: 2,
            readTimeoutSeconds: 5,
            chunkBytes: 16,
            streamMaxLength: 1024,
        );

        $result = $client->scanStream($stream, 5);
    } finally {
        fclose($stream);
        clamdTestStopMockServer($server);
    }

    expect($result->status)->toBe(ScanStatus::Error)
        ->and($result->reason)->toBe('truncated_response')
        ->and($result->engine)->toBe('clamav')
        ->and($result->signatures)->toBe([]);
});
