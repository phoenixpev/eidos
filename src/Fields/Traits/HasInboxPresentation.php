<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Submissions\SubmissionIndexer;

trait HasInboxPresentation
{
    protected bool $inboxColumn = false;

    protected ?string $inboxColumnLabel = null;

    protected int $inboxColumnOrder = 0;

    protected bool $filterableInInbox = false;

    protected bool $searchableInInbox = false;

    public function inboxColumn(bool $enabled = true, ?string $label = null, int $order = 0): static
    {
        if ($enabled) {
            $this->filterableInInbox(true);
            $this->inboxColumn = true;
            $trimmedLabel = $label !== null ? trim($label) : '';
            $this->inboxColumnLabel = $trimmedLabel !== '' ? $trimmedLabel : null;
            $this->inboxColumnOrder = $order;

            return $this;
        }

        $this->inboxColumn = false;
        $this->inboxColumnLabel = null;
        $this->inboxColumnOrder = 0;

        return $this;
    }

    public function filterableInInbox(bool $enabled = true): static
    {
        if ($enabled) {
            SubmissionIndexer::assertProjectable($this, requireLiteralTrueCanSee: false);
            $this->filterableInInbox = true;

            return $this;
        }

        $this->filterableInInbox = false;
        $this->inboxColumn = false;
        $this->inboxColumnLabel = null;
        $this->inboxColumnOrder = 0;

        return $this;
    }

    public function searchableInInbox(bool $enabled = true): static
    {
        if ($enabled) {
            SubmissionIndexer::assertProjectable($this, requireLiteralTrueCanSee: true);
        }

        $this->searchableInInbox = $enabled;

        return $this;
    }

    public function isInboxColumn(): bool
    {
        return $this->inboxColumn;
    }

    public function getInboxColumnLabel(): ?string
    {
        return $this->inboxColumnLabel;
    }

    public function getInboxColumnOrder(): int
    {
        return $this->inboxColumnOrder;
    }

    public function isFilterableInInbox(): bool
    {
        return $this->filterableInInbox;
    }

    public function isSearchableInInbox(): bool
    {
        return $this->searchableInInbox;
    }
}
