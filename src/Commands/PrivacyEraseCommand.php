<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;

final class PrivacyEraseCommand extends Command
{
    protected $signature = 'form-builder:privacy:erase
        {--email=* : Data subject email address(es)}
        {--phone=* : Data subject phone number(s)}
        {--user= : Data subject user ID (optional type:id format)}
        {--identifier=* : Additional identifier(s) in type:value format}
        {--tenant= : Scope erasure to a single tenant ID}
        {--request= : Existing planned DSR request ID when confirming with --confirm}
        {--scan : Enable scan fallback for unindexed legacy payloads}
        {--dry-run : Generate and print the erasure plan hash without deleting data}
        {--confirm= : Confirmation hash from a prior --dry-run}';

    protected $description = 'Plan or execute a confirmed DSR erasure request (legal holds strictly withheld)';

    public function handle(DsrService $dsr): int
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

        $rawConfirm = $this->option('confirm');
        $confirmHash = is_string($rawConfirm) && trim($rawConfirm) !== '' ? trim($rawConfirm) : null;

        $rawRequestId = $this->option('request');
        $requestId = is_string($rawRequestId) && trim($rawRequestId) !== '' ? trim($rawRequestId) : null;

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && $confirmHash === null) {
            $this->error('Erasure requires either --dry-run or --confirm=<hash> from a prior dry run.');

            return self::FAILURE;
        }

        if ($confirmHash !== null && $requestId === null) {
            $this->error('Confirming erasure with --confirm requires --request=<id> from a prior --dry-run.');

            return self::FAILURE;
        }

        if ($confirmHash !== null && $requestId !== null) {
            /** @var FormDsrRequest|null $existing */
            $existing = FormDsrRequest::query()
                ->whereKey($requestId)
                ->forTenant($tenant)
                ->first();

            if ($existing === null) {
                $this->error("DSR request [{$requestId}] not found.");

                return self::FAILURE;
            }

            $completed = $dsr->execute($existing, $confirmHash);
            $this->info("DSR erasure [{$completed->id}] finished with status [{$completed->status->value}].");

            return self::SUCCESS;
        }

        $subject = SubjectIdentity::make($tenant);
        $this->populateIdentity($subject);

        if ($subject->isEmpty()) {
            $this->error('Provide at least one identifier (--email, --phone, --user, or --identifier).');

            return self::FAILURE;
        }

        $request = $dsr->create(
            type: DsrType::Erasure,
            subject: $subject,
            verification: new DsrVerification(VerificationMethod::Other, 'CLI erasure'),
            tenantId: $tenant,
        );

        $report = $dsr->dryRun($request, scan: (bool) $this->option('scan'));
        $payload = $report->toArray();
        $payload['request_id'] = $request->id;
        $payload['confirm_command'] = "--request={$request->id} --confirm={$report->hash}";
        $this->line(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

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
