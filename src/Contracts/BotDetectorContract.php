<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;

interface BotDetectorContract
{
    /**
     * Detector name as configured (e.g. "recaptcha", "recaptcha_v2").
     */
    public function name(): string;

    /**
     * Driver key (e.g. "recaptcha").
     */
    public function driver(): string;

    /**
     * Local detectors run first and never perform network I/O (honeypot, null, fake).
     */
    public function isLocal(): bool;

    /**
     * Public, secret-free descriptor serialized into the schema under botDetection.detectors[].
     * Return null when the detector needs no client participation.
     */
    public function clientDescriptor(BotDetectionContext $context): ?BotClientDescriptor;

    /**
     * Server-side verification. MUST NOT throw for provider/network errors — return BotVerdict::error().
     */
    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict;
}
