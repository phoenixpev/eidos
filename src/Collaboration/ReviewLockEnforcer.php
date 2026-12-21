<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\PathResolver;
use Throwable;

final class ReviewLockEnforcer
{
    /** @var list<string> */
    private const DECISION_STATUSES = [
        'approved',
        'changes_requested',
        'resolved',
    ];

    /**
     * Derive flagged and locked field paths from grouped review comments.
     *
     * @param  array<int|string, list<ReviewCommentRecord>>  $groupedComments
     * @return array{lockedFields: list<string>, flaggedFields: list<string>}
     */
    public static function resolveLocks(
        array $groupedComments,
        bool $lockApprovedOnChangesRequested = true,
    ): array {
        /** @var array<string, true> $flaggedSeen */
        $flaggedSeen = [];
        /** @var list<string> $flaggedFields */
        $flaggedFields = [];
        /** @var array<string, true> $approvedSeen */
        $approvedSeen = [];
        /** @var list<string> $approvedFields */
        $approvedFields = [];

        foreach ($groupedComments as $fieldPath => $comments) {
            $normalizedPath = trim((string) $fieldPath);
            if ($normalizedPath === '') {
                continue;
            }

            $latestStatus = self::resolveLatestDecisionStatus($comments);

            if ($latestStatus === 'changes_requested' && ! isset($flaggedSeen[$normalizedPath])) {
                $flaggedSeen[$normalizedPath] = true;
                $flaggedFields[] = $normalizedPath;
            } elseif ($latestStatus === 'approved' && ! isset($approvedSeen[$normalizedPath])) {
                $approvedSeen[$normalizedPath] = true;
                $approvedFields[] = $normalizedPath;
            }
        }

        sort($flaggedFields, SORT_STRING);

        if ($lockApprovedOnChangesRequested && $flaggedFields !== []) {
            sort($approvedFields, SORT_STRING);
            $lockedFields = $approvedFields;
        } else {
            $lockedFields = [];
        }

        return [
            'lockedFields' => $lockedFields,
            'flaggedFields' => $flaggedFields,
        ];
    }

    /**
     * Restore server-authoritative values for locked field paths in submitted payloads.
     *
     * @param  array<string, mixed>  $submitted
     * @param  array<string, mixed>  $original
     * @param  list<string>  $lockedFields
     * @return array<string, mixed>
     */
    public static function enforceLockedValues(
        array $submitted,
        array $original,
        array $lockedFields,
    ): array {
        $enforced = $submitted;

        foreach ($lockedFields as $path) {
            if ($path === '') {
                continue;
            }

            if (PathResolver::exists($original, $path)) {
                PathResolver::set($enforced, $path, PathResolver::get($original, $path));
            } else {
                PathResolver::forget($enforced, $path);
            }
        }

        return $enforced;
    }

    /**
     * @param  list<ReviewCommentRecord>  $comments
     */
    private static function resolveLatestDecisionStatus(array $comments): ?string
    {
        $hasDecision = false;
        $latestStatus = null;
        $latestTimestamp = null;
        $latestId = '';

        foreach ($comments as $comment) {
            if (! in_array($comment->status, self::DECISION_STATUSES, true)) {
                continue;
            }

            $timestamp = self::parseUtc($comment->updatedAt) ?? self::parseUtc($comment->createdAt);
            if (! $hasDecision) {
                $hasDecision = true;
                $latestTimestamp = $timestamp;
                $latestId = $comment->id;
                $latestStatus = $comment->status;

                continue;
            }

            if ($timestamp !== null && $latestTimestamp !== null) {
                if ($timestamp->greaterThan($latestTimestamp)) {
                    $latestTimestamp = $timestamp;
                    $latestId = $comment->id;
                    $latestStatus = $comment->status;
                } elseif ($timestamp->equalTo($latestTimestamp) && strcmp($comment->id, $latestId) >= 0) {
                    $latestId = $comment->id;
                    $latestStatus = $comment->status;
                }

                continue;
            }

            if ($timestamp === null && $latestTimestamp === null) {
                if (strcmp($comment->id, $latestId) >= 0) {
                    $latestId = $comment->id;
                    $latestStatus = $comment->status;
                }

                continue;
            }

            if ($latestTimestamp === null) {
                $latestTimestamp = $timestamp;
                $latestId = $comment->id;
                $latestStatus = $comment->status;
            }
        }

        return $latestStatus;
    }

    private static function parseUtc(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
