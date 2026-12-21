<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

final class DraftReviewSerializer
{
    /**
     * Serialize grouped review comments and Spec §3.6 `FormReviewsConfig` for client consumption.
     *
     * @param  array<int|string, list<ReviewCommentRecord>>  $groupedComments
     * @return array{reviewComments: array<string, list<array<string, mixed>>>, reviews: array<string, mixed>}
     */
    public static function serialize(
        array $groupedComments,
        bool $enabled,
        bool $canReview,
        ?string $endpoint,
        bool $lockApprovedOnChangesRequested = true,
        ?string $targetType = null,
        ?string $targetId = null,
    ): array {
        if (! $enabled) {
            return [
                'reviewComments' => [],
                'reviews' => [
                    'enabled' => false,
                    'canReview' => false,
                    'endpoint' => null,
                    'lockApprovedOnChangesRequested' => $lockApprovedOnChangesRequested,
                    'lockedFields' => [],
                    'flaggedFields' => [],
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                ],
            ];
        }

        $locks = ReviewLockEnforcer::resolveLocks($groupedComments, $lockApprovedOnChangesRequested);

        /** @var array<string, list<array<string, mixed>>> $serializedComments */
        $serializedComments = [];

        foreach ($groupedComments as $fieldPath => $comments) {
            $pathKey = trim((string) $fieldPath);
            if ($pathKey === '') {
                continue;
            }

            $items = [];
            foreach ($comments as $comment) {
                $items[] = $comment->toClientArray();
            }

            if ($items !== []) {
                $serializedComments[$pathKey] = $items;
            }
        }

        return [
            'reviewComments' => $serializedComments,
            'reviews' => [
                'enabled' => true,
                'canReview' => $canReview,
                'endpoint' => $endpoint,
                'lockApprovedOnChangesRequested' => $lockApprovedOnChangesRequested,
                'lockedFields' => $locks['lockedFields'],
                'flaggedFields' => $locks['flaggedFields'],
                'targetType' => $targetType,
                'targetId' => $targetId,
            ],
        ];
    }
}
