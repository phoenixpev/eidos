<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Illuminate\Console\Command;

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

    public function handle(DsrService $dsr): int
    {
        $rawTenant = $this->option('tenant');
        $tenant = is_string($rawTenant) && trim($rawTenant) !== '' ? trim($rawTenant) : null;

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
        $completed = $dsr->export($request, includePdf: (bool) $this->option('include-pdf'));
        $password = $dsr->consumeLastExportPassword();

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
