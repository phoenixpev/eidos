<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Verification\Models\FormVerification;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class PruneVerificationsCommand extends Command
{
    private const int CHUNK_SIZE = 500;

    private const int DEFAULT_HOURS = 24;

    protected $signature = 'form-builder:prune-verifications
        {--hours= : Delete unconsumed verifications older than this many hours}';

    protected $description = 'Prune unconsumed Eidos form field verification records older than the configured threshold';

    public function handle(ConfigRepository $config): int
    {
        $rawHours = $this->option('hours');
        if ($rawHours !== null && $rawHours !== '') {
            $hours = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($hours === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }
        } else {
            $configured = $config->get('form-builder.verification.prune_unconsumed_hours', self::DEFAULT_HOURS);
            $hours = is_int($configured) && $configured >= 1 ? $configured : self::DEFAULT_HOURS;
        }

        $cutoff = CarbonImmutable::now('UTC')->subHours($hours)->toDateTimeString();
        $deleted = 0;

        while (true) {
            /** @var list<string> $ids */
            $ids = FormVerification::query()
                ->whereNull('consumed_at')
                ->where('created_at', '<=', $cutoff)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += FormVerification::query()
                ->whereIn('id', $ids)
                ->whereNull('consumed_at')
                ->delete();

            if (count($ids) < self::CHUNK_SIZE) {
                break;
            }
        }

        $this->info("Pruned {$deleted} unconsumed verification record(s).");

        return self::SUCCESS;
    }
}
