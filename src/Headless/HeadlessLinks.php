<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class HeadlessLinks
{
    /**
     * Build the canonical headless link map under `/{headless.prefix}/{formKey}/...`.
     *
     * @return array{
     *     validate: string,
     *     submit: string,
     *     options: string,
     *     hydrate: string,
     *     lookup: string,
     *     uploads: string,
     *     i18n: string,
     *     refresh: string,
     *     drafts?: string,
     * }
     */
    public static function forForm(string $formKey, bool $includeDrafts = false, ?ConfigRepository $config = null): array
    {
        $prefix = self::prefix($config);
        $base = '/'.$prefix.'/'.rawurlencode($formKey);

        $links = [
            'validate' => $base.'/validate',
            'submit' => $base.'/submit',
            'options' => $base.'/fields/{field}/options',
            'hydrate' => $base.'/options/hydrate',
            'lookup' => $base.'/fields/{field}/lookup',
            'uploads' => $base.'/uploads/temp',
            'i18n' => $base.'/i18n/{locale}',
            'refresh' => $base.'/context/refresh',
        ];

        if ($includeDrafts) {
            $links['drafts'] = $base.'/drafts';
        }

        return $links;
    }

    public static function statusUrl(string $formKey, string $submissionId, ?ConfigRepository $config = null): string
    {
        return '/'.self::prefix($config).'/'.rawurlencode($formKey).'/submissions/'.rawurlencode($submissionId).'/status';
    }

    public static function prefix(?ConfigRepository $config = null): string
    {
        $raw = $config?->get('form-builder.headless.prefix', 'api/_form-builder/v1');
        $prefix = is_string($raw) ? trim($raw, '/') : 'api/_form-builder/v1';

        return $prefix !== '' ? $prefix : 'api/_form-builder/v1';
    }
}
