<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum TempUploadStatus: string
{
    case Processing = 'processing';
    case Uploaded = 'uploaded';
    case Scanning = 'scanning';
    case Clean = 'clean';
    case Infected = 'infected';
    case Quarantined = 'quarantined';
    case ScanFailed = 'scan_failed';
    case Rejected = 'rejected';
    case Promoted = 'promoted';
    case Expired = 'expired';
    case Deleted = 'deleted';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Processing => [self::Uploaded, self::Rejected],
            self::Uploaded => [self::Scanning, self::Promoted, self::Expired, self::Deleted],
            self::Scanning => [self::Clean, self::Infected, self::ScanFailed, self::Rejected, self::Quarantined, self::Deleted],
            self::Clean => [self::Promoted, self::Scanning, self::Expired, self::Deleted],
            self::Infected => [self::Quarantined, self::ScanFailed],
            self::Quarantined => [self::Deleted],
            self::ScanFailed => [self::Scanning, self::Expired, self::Deleted],
            self::Rejected => [self::Deleted],
            self::Promoted => [self::Clean],
            self::Expired => [self::Deleted],
            self::Deleted => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    public function isPromotable(bool $requireClean = true): bool
    {
        return $this === self::Clean || (! $requireClean && $this === self::Uploaded);
    }
}
