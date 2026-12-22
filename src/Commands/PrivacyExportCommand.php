<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Events\SensitiveDataExported;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\PrivacyAccessLogException;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use Throwable;

final class PrivacyExportCommand extends Command
{
    protected $signature = 'form-builder:privacy:export
        {--email=* : Data subject email address(es)}
        {--phone=* : Data subject phone number(s)}
        {--user= : Data subject user ID (optional type:id format)}
        {--identifier=* : Additional identifier(s) in type:value format}
        {--tenant= : Scope export to a single tenant ID}
        {--scan : Enable scan fallback for unindexed legacy payloads}
        {--include-pdf : Include PDF copies when supported}';

    protected $description = 'Create and export an encrypted DSR access archive for a data subject';

    public function handle(DsrService $dsr, RevealService $revealService): int
    {
        $rawTenant = $this->option('tenant');
        $tenant = null;
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenant = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException $exception) {
                $this->error("Invalid --tenant value [{$rawTenant}]: {$exception->getMessage()}");

                return self::FAILURE;
            }
        }

        $subject = SubjectIdentity::make($tenant);
        $this->populateIdentity($subject);

        if ($subject->isEmpty()) {
            $this->error('Provide at least one identifier (--email, --phone, --user, or --identifier).');

            return self::FAILURE;
        }

        $request = $dsr->create(
            type: DsrType::Access,
            subject: $subject,
            verification: new DsrVerification(VerificationMethod::Other, 'CLI export'),
            tenantId: $tenant,
        );

        $dsr->dryRun($request, scan: (bool) $this->option('scan'));

        $password = null;
        try {
            $completed = $dsr->export($request, includePdf: (bool) $this->option('include-pdf'));
            $password = $dsr->consumeLastExportPassword();

            $recordCount = 1;
            /** @var list<string> $resourceNames */
            $resourceNames = [];
            $resources = is_array($completed->result) ? ($completed->result['resources'] ?? null) : null;
            if (is_array($resources)) {
                $sum = 0;
                foreach ($resources as $name => $count) {
                    if (is_int($count) && $count > 0) {
                        $sum += $count;
                        if (is_string($name) && $name !== '') {
                            $resourceNames[] = $name;
                        }
                    }
                }
                $recordCount = max(1, $sum);
            }

            $revealService->recordAccessLog(
                tenantId: $completed->tenant_id,
                formKey: '_dsr',
                submissionId: null,
                subjectType: $completed->subject_user_type,
                subjectId: $completed->subject_user_id,
                fieldPath: null,
                piiCategories: [],
                action: 'dsr_export',
                recordCount: $recordCount,
                viewer: null,
                reason: "CLI DSR export ({$completed->id})",
            );

            Event::dispatch(new SensitiveDataExported(
                formKey: '_dsr',
                fieldPaths: $resourceNames,
                recordCount: $recordCount,
                action: 'dsr_export',
                viewerType: null,
                viewerId: null,
                tenantId: $completed->tenant_id,
            ));
        } catch (PrivacyAccessLogException $exception) {
            $password = null;
            try {
                if ($this->laravel->bound(ExceptionHandler::class)) {
                    $this->laravel->make(ExceptionHandler::class)->report($exception);
                }
            } catch (Throwable) {
                // Reporting failures must not suppress the fail-closed CLI error.
            }
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $dsr->consumeLastExportPassword();
        }

        $this->info("DSR export [{$completed->id}] created at [{$completed->export_path}].");
        if ($password !== null) {
            $this->warn('One-time AES-256 ZIP password (shown once, not stored): '.$password);
        }

        return self::SUCCESS;
    }

    private function populateIdentity(SubjectIdentity $subject): void
    {
        $emails = $this->option('email');
        if (is_array($emails)) {
            foreach ($emails as $email) {
                if (is_string($email) && trim($email) !== '') {
                    $subject->email($email);
                }
            }
        }

        $phones = $this->option('phone');
        if (is_array($phones)) {
            foreach ($phones as $phone) {
                if (is_string($phone) && trim($phone) !== '') {
                    $subject->phone($phone);
                }
            }
        }

        $rawUser = $this->option('user');
        if (is_string($rawUser) && trim($rawUser) !== '') {
            $trimmed = trim($rawUser);
            if (str_contains($trimmed, ':')) {
                [$type, $id] = explode(':', $trimmed, 2);
                $subject->userReference($type, $id);
            } else {
                $subject->userReference('user', $trimmed);
            }
        }

        $identifiers = $this->option('identifier');
        if (is_array($identifiers)) {
            foreach ($identifiers as $pair) {
                if (is_string($pair) && str_contains($pair, ':')) {
                    [$type, $value] = explode(':', $pair, 2);
                    $subject->identifier($type, $value);
                }
            }
        }
    }
}
