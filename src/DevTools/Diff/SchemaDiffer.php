<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\Support\PhpLiteral;

final class SchemaDiffer
{
    /** @var list<string> */
    private const TIGHTENING_RULES = ['max', 'min', 'in', 'not_in', 'regex', 'digits', 'digits_between', 'between', 'size', 'email', 'url', 'numeric', 'integer', 'boolean', 'date'];

    /**
     * @param  list<string>  $ignoredCodes
     */
    public function __construct(
        private readonly float $renameSimilarity = 0.6,
        private readonly array $ignoredCodes = [],
    ) {}

    public function diff(?SchemaSnapshot $baseline, SchemaSnapshot $current, FormIntrospection $form): FormDiff
    {
        $file = $form->classFile();

        if ($baseline === null) {
            $changes = $this->filterIgnored([
                new SchemaChange(
                    code: 'snapshot.missing',
                    severity: ChangeSeverity::Info,
                    handled: true,
                    path: null,
                    previousPath: null,
                    message: "No baseline snapshot found for [{$current->formKey}] (variant: {$current->variant}).",
                    recommendations: [
                        new Recommendation('regenerate_snapshot', "php artisan form-builder:snapshot {$current->formKey}"),
                    ],
                ),
            ]);

            return new FormDiff(
                formKey: $current->formKey,
                formClass: $current->formClass,
                variant: $current->variant,
                file: $file,
                previousVersion: null,
                currentVersion: $current->version,
                status: 'missing_snapshot',
                changes: $changes,
            );
        }

        $versionIncreased = $current->version > $baseline->version;
        $versionDecreased = $current->version < $baseline->version;
        $overridesMigrate = $form->overridesMigrateDraft();
        $nextVersion = max($baseline->version, $current->version) + 1;

        /** @var list<SchemaChange> $changes */
        $changes = [];

        if ($versionDecreased) {
            $changes[] = new SchemaChange(
                code: 'version.decreased',
                severity: ChangeSeverity::Breaking,
                handled: false,
                path: null,
                previousPath: null,
                message: "Form version decreased from v{$baseline->version} to v{$current->version}.",
                recommendations: [
                    new Recommendation('bump_version', "protected int \$version = {$nextVersion};"),
                ],
            );
        }

        $baselineDynamic = $this->dynamicContainerPrefixes($baseline);
        $currentDynamic = $this->dynamicContainerPrefixes($current);
        $dynamicPrefixes = array_values(array_unique([...$baselineDynamic, ...$currentDynamic]));

        $baselineFields = $this->excludeDynamicChildren($this->extractFields($baseline), $dynamicPrefixes);
        $currentFields = $this->excludeDynamicChildren($this->extractFields($current), $dynamicPrefixes);

        $removedPaths = array_values(array_diff(array_keys($baselineFields), array_keys($currentFields)));
        $addedPaths = array_values(array_diff(array_keys($currentFields), array_keys($baselineFields)));
        $sharedPaths = array_values(array_intersect(array_keys($baselineFields), array_keys($currentFields)));
        sort($removedPaths);
        sort($addedPaths);
        sort($sharedPaths);

        /** @var array<string, true> $matchedRemoved */
        $matchedRemoved = [];
        /** @var array<string, true> $matchedAdded */
        $matchedAdded = [];

        // 1. Certain renames via aliasFrom.
        foreach ($addedPaths as $addedPath) {
            $aliases = $this->stringList($currentFields[$addedPath]['aliasFrom'] ?? []);
            foreach ($removedPaths as $removedPath) {
                if (isset($matchedRemoved[$removedPath])) {
                    continue;
                }
                if (in_array($removedPath, $aliases, true)) {
                    $matchedRemoved[$removedPath] = true;
                    $matchedAdded[$addedPath] = true;
                    $changes[] = new SchemaChange(
                        code: 'field.renamed',
                        severity: ChangeSeverity::Breaking,
                        handled: true,
                        path: $addedPath,
                        previousPath: $removedPath,
                        message: "Field [{$removedPath}] renamed to [{$addedPath}] (covered by aliasFrom).",
                        recommendations: $versionIncreased ? [] : [
                            new Recommendation('bump_version', "protected int \$version = {$nextVersion};", 'Consider bumping version to document this rename.'),
                        ],
                        confidence: 'certain',
                        line: $form->lineOfFieldLiteral($addedPath),
                    );
                    break;
                }
            }
        }

        $unmatchedRemoved = array_values(array_filter($removedPaths, static fn (string $p): bool => ! isset($matchedRemoved[$p])));
        $unmatchedAdded = array_values(array_filter($addedPaths, static fn (string $p): bool => ! isset($matchedAdded[$p])));

        // 2. Field moved into or out of a repeater (scalar <-> per-item).
        foreach ($unmatchedAdded as $addedPath) {
            if (isset($matchedAdded[$addedPath])) {
                continue;
            }
            $addedLeaf = $this->leafName($addedPath);
            $addedIsWildcard = str_contains($addedPath, '.*.');

            $candidates = [];
            foreach ($unmatchedRemoved as $removedPath) {
                if (isset($matchedRemoved[$removedPath])) {
                    continue;
                }
                if ($this->leafName($removedPath) === $addedLeaf && $addedIsWildcard !== str_contains($removedPath, '.*.')) {
                    $candidates[] = $removedPath;
                }
            }

            if (count($candidates) === 1) {
                $removedPath = $candidates[0];
                $matchedRemoved[$removedPath] = true;
                $matchedAdded[$addedPath] = true;

                $handled = $versionIncreased && $overridesMigrate;
                $changes[] = new SchemaChange(
                    code: 'field.type_changed',
                    severity: $handled ? ChangeSeverity::Warning : ChangeSeverity::Breaking,
                    handled: $handled,
                    path: $addedPath,
                    previousPath: $removedPath,
                    message: $handled
                        ? "Field [{$removedPath}] moved across repeater boundary to [{$addedPath}]; verify migrateDraft() maps values."
                        : "Field [{$removedPath}] moved across repeater boundary (scalar <-> per-item) to [{$addedPath}].",
                    recommendations: $handled
                        ? [new Recommendation('add_test', "->assertMigratesDraft(fromVersion: {$baseline->version}, payload: [...], expected: [...])")]
                        : [
                            new Recommendation('migrate_draft', $this->migrateDraftSnippet($nextVersion, $removedPath, $addedPath)),
                        ],
                    line: $form->lineOfFieldLiteral($addedPath),
                );
            }
        }

        $unmatchedRemoved = array_values(array_filter($removedPaths, static fn (string $p): bool => ! isset($matchedRemoved[$p])));
        $unmatchedAdded = array_values(array_filter($addedPaths, static fn (string $p): bool => ! isset($matchedAdded[$p])));

        // 3. Field moved (same leaf + component, different parent, same repeater depth).
        foreach ($unmatchedAdded as $addedPath) {
            if (isset($matchedAdded[$addedPath])) {
                continue;
            }
            $addedField = $currentFields[$addedPath];
            $addedLeaf = $this->leafName($addedPath);
            $addedComponent = $this->stringValue($addedField['component'] ?? null);
            $addedParent = $this->stringValue($addedField['parent'] ?? null);

            $candidates = [];
            foreach ($unmatchedRemoved as $removedPath) {
                if (isset($matchedRemoved[$removedPath])) {
                    continue;
                }
                $removedField = $baselineFields[$removedPath];
                if (
                    $this->leafName($removedPath) === $addedLeaf
                    && $this->stringValue($removedField['component'] ?? null) === $addedComponent
                    && $this->stringValue($removedField['parent'] ?? null) !== $addedParent
                ) {
                    $candidates[] = $removedPath;
                }
            }

            if (count($candidates) === 1) {
                $removedPath = $candidates[0];
                $matchedRemoved[$removedPath] = true;
                $matchedAdded[$addedPath] = true;

                $handled = $versionIncreased && $overridesMigrate;
                $changes[] = new SchemaChange(
                    code: 'field.moved',
                    severity: $handled ? ChangeSeverity::Warning : ChangeSeverity::Breaking,
                    handled: $handled,
                    path: $addedPath,
                    previousPath: $removedPath,
                    message: $handled
                        ? "Field [{$removedPath}] moved to [{$addedPath}]; verify migrateDraft() maps [{$removedPath}] -> [{$addedPath}]."
                        : "Field [{$removedPath}] moved to [{$addedPath}].",
                    recommendations: $handled
                        ? [new Recommendation('add_test', "->assertMigratesDraft(fromVersion: {$baseline->version}, payload: [...], expected: [...])")]
                        : [
                            new Recommendation('alias_from', '->aliasFrom(['.PhpLiteral::string($removedPath).'])'),
                            new Recommendation('migrate_draft', $this->migrateDraftSnippet($nextVersion, $removedPath, $addedPath)),
                        ],
                    line: $form->lineOfFieldLiteral($addedPath),
                );
            }
        }

        $unmatchedRemoved = array_values(array_filter($removedPaths, static fn (string $p): bool => ! isset($matchedRemoved[$p])));
        $unmatchedAdded = array_values(array_filter($addedPaths, static fn (string $p): bool => ! isset($matchedAdded[$p])));

        // 4. Probable renames (same component, same parent, identical label OR similarity >= threshold).
        //    Guard against ambiguity: if multiple removed fields match one added field (or vice versa), do not infer a rename.
        /** @var array<string, list<string>> $addedMatches */
        $addedMatches = [];
        /** @var array<string, list<string>> $removedMatches */
        $removedMatches = [];

        foreach ($unmatchedAdded as $addedPath) {
            $addedField = $currentFields[$addedPath];
            $addedComponent = $this->stringValue($addedField['component'] ?? null);
            $addedParent = $this->stringValue($addedField['parent'] ?? null);
            $addedLabel = strtolower(trim($this->stringValue($addedField['label'] ?? null)));
            $addedLeaf = strtolower($this->leafName($addedPath));

            foreach ($unmatchedRemoved as $removedPath) {
                $removedField = $baselineFields[$removedPath];
                if ($this->stringValue($removedField['component'] ?? null) !== $addedComponent) {
                    continue;
                }
                if ($this->stringValue($removedField['parent'] ?? null) !== $addedParent) {
                    continue;
                }

                $removedLabel = strtolower(trim($this->stringValue($removedField['label'] ?? null)));
                $removedLeaf = strtolower($this->leafName($removedPath));
                $sameLabel = $addedLabel !== '' && $addedLabel === $removedLabel;
                $similarity = $this->similarity($removedLeaf, $addedLeaf);

                if ($sameLabel || $similarity >= $this->renameSimilarity) {
                    $addedMatches[$addedPath][] = $removedPath;
                    $removedMatches[$removedPath][] = $addedPath;
                }
            }
        }

        /** @var array<string, true> $ambiguousRemoved */
        $ambiguousRemoved = [];
        /** @var array<string, true> $ambiguousAdded */
        $ambiguousAdded = [];

        foreach ($addedMatches as $addedPath => $candidates) {
            if (count($candidates) > 1) {
                $ambiguousAdded[$addedPath] = true;
                foreach ($candidates as $removedPath) {
                    $ambiguousRemoved[$removedPath] = true;
                }

                continue;
            }

            $removedPath = $candidates[0];
            if (count($removedMatches[$removedPath] ?? []) > 1) {
                $ambiguousAdded[$addedPath] = true;
                $ambiguousRemoved[$removedPath] = true;

                continue;
            }

            $matchedRemoved[$removedPath] = true;
            $matchedAdded[$addedPath] = true;

            $handled = $versionIncreased && $overridesMigrate;
            $changes[] = new SchemaChange(
                code: 'field.renamed',
                severity: $handled ? ChangeSeverity::Warning : ChangeSeverity::Breaking,
                handled: $handled,
                path: $addedPath,
                previousPath: $removedPath,
                message: $handled
                    ? "Field [{$removedPath}] probably renamed to [{$addedPath}]; verify migrateDraft() maps {$removedPath} -> {$addedPath}."
                    : "Field [{$removedPath}] probably renamed to [{$addedPath}].",
                recommendations: $handled
                    ? [new Recommendation('add_test', "->assertMigratesDraft(fromVersion: {$baseline->version}, payload: [...], expected: [...])")]
                    : [
                        new Recommendation('alias_from', '->aliasFrom(['.PhpLiteral::string($removedPath).'])'),
                    ],
                confidence: 'probable',
                line: $form->lineOfFieldLiteral($addedPath),
            );
        }

        // 5. Remaining removed fields.
        foreach ($removedPaths as $removedPath) {
            if (isset($matchedRemoved[$removedPath])) {
                continue;
            }

            $ambiguousHint = isset($ambiguousRemoved[$removedPath]) ? ' (ambiguous rename: add aliasFrom)' : '';
            $changes[] = new SchemaChange(
                code: 'field.removed',
                severity: ChangeSeverity::Breaking,
                handled: $versionIncreased,
                path: null,
                previousPath: $removedPath,
                message: "Field [{$removedPath}] was removed{$ambiguousHint}.",
                recommendations: $versionIncreased ? [] : [
                    new Recommendation('alias_from', '->aliasFrom(['.PhpLiteral::string($removedPath).'])', 'Add aliasFrom() if this field was renamed.'),
                ],
                line: $form->lineOfFieldLiteral($removedPath),
            );
        }

        // 6. Remaining added fields.
        foreach ($addedPaths as $addedPath) {
            if (isset($matchedAdded[$addedPath])) {
                continue;
            }

            $addedField = $currentFields[$addedPath];
            $rules = $this->ruleStrings($addedField['rules'] ?? []);
            $isRequired = in_array('required', $rules, true) || ($addedField['requiredWhen'] ?? null) !== null;
            $hasDefault = ($addedField['default'] ?? null) !== null;
            $ambiguousHint = isset($ambiguousAdded[$addedPath]) ? ' (ambiguous rename: add aliasFrom)' : '';

            $changes[] = new SchemaChange(
                code: 'field.added',
                severity: ($isRequired && ! $hasDefault) ? ChangeSeverity::Warning : ChangeSeverity::Info,
                handled: true,
                path: $addedPath,
                previousPath: null,
                message: ($isRequired && ! $hasDefault)
                    ? "Required field [{$addedPath}] was added without a default value{$ambiguousHint}."
                    : "Field [{$addedPath}] was added{$ambiguousHint}.",
                line: $form->lineOfFieldLiteral($addedPath),
            );
        }

        // 7. Shared fields.
        foreach ($sharedPaths as $path) {
            $old = $baselineFields[$path];
            $new = $currentFields[$path];
            $line = $form->lineOfFieldLiteral($path);

            $this->compareSharedField($path, $old, $new, $versionIncreased, $overridesMigrate, $baseline->version, $nextVersion, $line, $changes);
        }

        // 8. Computed variables / formulas diff.
        $oldVars = is_array($baseline->content['computedVariables'] ?? null) ? $baseline->content['computedVariables'] : [];
        $newVars = is_array($current->content['computedVariables'] ?? null) ? $current->content['computedVariables'] : [];
        if ($this->canonicalJson($oldVars) !== $this->canonicalJson($newVars)) {
            $changes[] = new SchemaChange(
                code: 'formula.changed',
                severity: ChangeSeverity::Info,
                handled: true,
                path: null,
                previousPath: null,
                message: 'Computed variables changed.',
            );
        }

        // 9. Single bump_version recommendation per form when unhandled breaking changes exist.
        $hasUnhandledBreaking = false;
        foreach ($changes as $change) {
            if ($change->severity === ChangeSeverity::Breaking && ! $change->handled) {
                $hasUnhandledBreaking = true;
                break;
            }
        }

        if ($hasUnhandledBreaking && ! $versionIncreased) {
            $updated = [];
            $emittedBump = false;
            foreach ($changes as $change) {
                if (! $emittedBump && $change->severity === ChangeSeverity::Breaking && ! $change->handled) {
                    $recs = $change->recommendations;
                    $hasBump = false;
                    foreach ($recs as $rec) {
                        if ($rec->kind === 'bump_version') {
                            $hasBump = true;
                            break;
                        }
                    }
                    if (! $hasBump) {
                        $recs[] = new Recommendation('bump_version', "protected int \$version = {$nextVersion};");
                    }
                    $emittedBump = true;
                    $updated[] = new SchemaChange(
                        code: $change->code,
                        severity: $change->severity,
                        handled: $change->handled,
                        path: $change->path,
                        previousPath: $change->previousPath,
                        message: $change->message,
                        recommendations: $recs,
                        confidence: $change->confidence,
                        line: $change->line,
                    );

                    continue;
                }
                $updated[] = $change;
            }
            $changes = $updated;
        }

        // 10. Info when version bumped without breaking changes.
        if ($versionIncreased && ! $this->hasBreaking($changes)) {
            $changes[] = new SchemaChange(
                code: 'version.bumped',
                severity: ChangeSeverity::Info,
                handled: true,
                path: null,
                previousPath: null,
                message: "Form version bumped from v{$baseline->version} to v{$current->version} with no breaking changes.",
            );
        }

        $changes = $this->filterIgnored($changes);

        return new FormDiff(
            formKey: $current->formKey,
            formClass: $current->formClass,
            variant: $current->variant,
            file: $file,
            previousVersion: $baseline->version,
            currentVersion: $current->version,
            status: $changes === [] ? 'unchanged' : 'changed',
            changes: $changes,
        );
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<SchemaChange>  $changes
     */
    private function compareSharedField(
        string $path,
        array $old,
        array $new,
        bool $versionIncreased,
        bool $overridesMigrate,
        int $baselineVersion,
        int $nextVersion,
        ?int $line,
        array &$changes,
    ): void {
        // Type / storage representation changes.
        $typeAttrs = ['component', 'cast', 'multiple', 'storeInMinorUnits', 'mappedKeys'];
        $changedTypeParts = [];
        foreach ($typeAttrs as $attr) {
            if ($this->canonicalJson($old[$attr] ?? null) !== $this->canonicalJson($new[$attr] ?? null)) {
                $changedTypeParts[] = sprintf(
                    '%s: %s -> %s',
                    $attr,
                    $this->shortValue($old[$attr] ?? null),
                    $this->shortValue($new[$attr] ?? null),
                );
            }
        }

        if ($changedTypeParts !== []) {
            $handled = $versionIncreased && $overridesMigrate;
            $changes[] = new SchemaChange(
                code: 'field.type_changed',
                severity: $handled ? ChangeSeverity::Warning : ChangeSeverity::Breaking,
                handled: $handled,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] type changed (".implode(', ', $changedTypeParts).').',
                recommendations: $handled
                    ? [new Recommendation('add_test', "->assertMigratesDraft(fromVersion: {$baselineVersion}, payload: [...], expected: [...])")]
                    : [new Recommendation('migrate_draft', $this->migrateDraftSnippet($nextVersion, $path, $path))],
                line: $line,
            );
        }

        // Static options removed.
        $oldStatic = $this->staticOptionValues($old['options'] ?? null);
        $newStatic = $this->staticOptionValues($new['options'] ?? null);
        if ($oldStatic !== null && $newStatic !== null) {
            $removedOptions = array_values(array_diff($oldStatic, $newStatic));
            if ($removedOptions !== []) {
                $changes[] = new SchemaChange(
                    code: 'options.value_removed',
                    severity: ChangeSeverity::Breaking,
                    handled: $versionIncreased,
                    path: $path,
                    previousPath: $path,
                    message: "Field [{$path}] removed option value(s): ".implode(', ', $removedOptions).'.',
                    line: $line,
                );
            }
        }

        // Security: encryption toggle.
        $oldSecurity = is_array($old['security'] ?? null) ? $old['security'] : [];
        $newSecurity = is_array($new['security'] ?? null) ? $new['security'] : [];
        $oldEncrypted = ($oldSecurity['encrypted'] ?? false) === true;
        $newEncrypted = ($newSecurity['encrypted'] ?? false) === true;
        if ($oldEncrypted !== $newEncrypted) {
            $changes[] = new SchemaChange(
                code: 'security.encryption_changed',
                severity: ChangeSeverity::Breaking,
                handled: $versionIncreased,
                path: $path,
                previousPath: $path,
                message: $newEncrypted
                    ? "Field [{$path}] enabled encryption. Previously stored autosaves/drafts are plaintext; the draft loader must rely on per-draft encrypted_paths."
                    : "Field [{$path}] disabled encryption. Existing autosaves/drafts may still hold ciphertext per encrypted_paths.",
                line: $line,
            );
        }

        // Other security flags.
        foreach (['redacted', 'sensitive', 'pii', 'excludeFromAutosave', 'excludeFromDrafts'] as $flag) {
            if ($this->canonicalJson($oldSecurity[$flag] ?? null) !== $this->canonicalJson($newSecurity[$flag] ?? null)) {
                $changes[] = new SchemaChange(
                    code: 'security.flags_changed',
                    severity: ChangeSeverity::Info,
                    handled: true,
                    path: $path,
                    previousPath: $path,
                    message: "Field [{$path}] security flags changed.",
                    line: $line,
                );
                break;
            }
        }

        // Rules diff.
        $oldRules = $this->normalizeRulesForDiff($old['rules'] ?? []);
        $newRules = $this->normalizeRulesForDiff($new['rules'] ?? []);
        $oldRequired = in_array('required', $oldRules, true) || ($old['requiredWhen'] ?? null) !== null;
        $newRequired = in_array('required', $newRules, true) || ($new['requiredWhen'] ?? null) !== null;
        if (! $oldRequired && $newRequired) {
            $changes[] = new SchemaChange(
                code: 'rules.required_added',
                severity: ChangeSeverity::Warning,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] became required.",
                line: $line,
            );
        }

        $addedRules = array_values(array_diff($newRules, $oldRules));
        $removedRules = array_values(array_diff($oldRules, $newRules));
        $addedRules = array_values(array_filter($addedRules, static fn (string $r): bool => $r !== 'required'));
        $removedRules = array_values(array_filter($removedRules, static fn (string $r): bool => $r !== 'required'));
        if ($addedRules !== [] || $removedRules !== []) {
            $tightened = false;
            foreach ($addedRules as $rule) {
                $ruleName = strtolower(explode(':', $rule, 2)[0]);
                if (in_array($ruleName, self::TIGHTENING_RULES, true) || str_starts_with($rule, 'rule:')) {
                    $tightened = true;
                    break;
                }
            }

            $detailParts = [];
            if ($removedRules !== []) {
                $detailParts[] = 'removed ['.implode(', ', $removedRules).']';
            }
            if ($addedRules !== []) {
                $detailParts[] = 'added ['.implode(', ', $addedRules).']';
            }

            $changes[] = new SchemaChange(
                code: 'rules.changed',
                severity: $tightened ? ChangeSeverity::Warning : ChangeSeverity::Info,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] validation rules changed: ".implode('; ', $detailParts).'.',
                line: $line,
            );
        }

        // Conditions.
        if ($this->canonicalJson($old['conditions'] ?? []) !== $this->canonicalJson($new['conditions'] ?? [])) {
            $changes[] = new SchemaChange(
                code: 'conditions.changed',
                severity: ChangeSeverity::Info,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] conditions changed.",
                line: $line,
            );
        }

        // DependsOn.
        if ($this->canonicalJson($old['dependsOn'] ?? []) !== $this->canonicalJson($new['dependsOn'] ?? [])) {
            $changes[] = new SchemaChange(
                code: 'dependsOn.changed',
                severity: ChangeSeverity::Info,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] dependsOn changed.",
                line: $line,
            );
        }

        // Formula.
        if ($this->canonicalJson($old['formula'] ?? null) !== $this->canonicalJson($new['formula'] ?? null)) {
            $changes[] = new SchemaChange(
                code: 'formula.changed',
                severity: ChangeSeverity::Info,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] formula changed.",
                line: $line,
            );
        }

        // Copy changes.
        $copyKeys = ['label', 'hint', 'placeholder'];
        foreach ($copyKeys as $copyKey) {
            if (($old[$copyKey] ?? null) !== ($new[$copyKey] ?? null)) {
                $changes[] = new SchemaChange(
                    code: 'copy.changed',
                    severity: ChangeSeverity::Info,
                    handled: true,
                    path: "{$path}.{$copyKey}",
                    previousPath: "{$path}.{$copyKey}",
                    message: "Field [{$path}] {$copyKey} changed.",
                    line: $line,
                );
            }
        }

        // Deprecation newly set.
        $oldDeprecated = $old['deprecated'] ?? null;
        $newDeprecated = $new['deprecated'] ?? null;
        if (($oldDeprecated === null || $oldDeprecated === '') && is_string($newDeprecated) && $newDeprecated !== '') {
            $changes[] = new SchemaChange(
                code: 'field.deprecated',
                severity: ChangeSeverity::Info,
                handled: true,
                path: $path,
                previousPath: $path,
                message: "Field [{$path}] deprecated: {$newDeprecated}",
                line: $line,
            );
        }
    }

    /**
     * @param  list<SchemaChange>  $changes
     * @return list<SchemaChange>
     */
    private function filterIgnored(array $changes): array
    {
        if ($this->ignoredCodes === []) {
            return $changes;
        }

        $ignored = array_fill_keys($this->ignoredCodes, true);

        return array_values(array_filter(
            $changes,
            static fn (SchemaChange $c): bool => ! isset($ignored[$c->code]),
        ));
    }

    /**
     * @param  list<SchemaChange>  $changes
     */
    private function hasBreaking(array $changes): bool
    {
        foreach ($changes as $change) {
            if ($change->severity === ChangeSeverity::Breaking) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function extractFields(SchemaSnapshot $snapshot): array
    {
        $raw = $snapshot->content['fields'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $fields */
        $fields = [];
        foreach ($raw as $path => $definition) {
            if (is_string($path) && is_array($definition)) {
                $fields[$path] = $definition;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function dynamicContainerPrefixes(SchemaSnapshot $snapshot): array
    {
        $raw = $snapshot->content['dynamicContainers'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        return $this->stringList($raw);
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $dynamicPrefixes
     * @return array<string, array<string, mixed>>
     */
    private function excludeDynamicChildren(array $fields, array $dynamicPrefixes): array
    {
        if ($dynamicPrefixes === []) {
            return $fields;
        }

        $filtered = [];
        foreach ($fields as $path => $def) {
            $skip = false;
            foreach ($dynamicPrefixes as $prefix) {
                if (str_starts_with($path, $prefix.'.')) {
                    $skip = true;
                    break;
                }
            }
            if (! $skip) {
                $filtered[$path] = $def;
            }
        }

        return $filtered;
    }

    /**
     * @return list<string>|null
     */
    private function staticOptionValues(mixed $options): ?array
    {
        if (! is_array($options)) {
            return null;
        }

        if (isset($options['static']) && is_array($options['static'])) {
            return array_values(array_map(
                static fn (mixed $item): string => is_array($item) && isset($item['value'])
                    ? (is_scalar($item['value']) ? (string) $item['value'] : json_encode($item['value'], JSON_THROW_ON_ERROR))
                    : (is_scalar($item) ? (string) $item : json_encode($item, JSON_THROW_ON_ERROR)),
                $options['static'],
            ));
        }

        if (isset($options['cases']) && is_array($options['cases'])) {
            return $this->stringList($options['cases']);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function normalizeRulesForDiff(mixed $rules): array
    {
        if (! is_array($rules)) {
            return [];
        }

        $normalized = [];
        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $normalized[] = $rule;
            } elseif (is_array($rule) && is_string($rule['$rule'] ?? null)) {
                $normalized[] = 'rule:'.$rule['$rule'];
            } elseif (is_array($rule) && is_string($rule['$dynamic'] ?? null)) {
                $normalized[] = 'dynamic:'.$rule['$dynamic'];
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return list<string>
     */
    private function ruleStrings(mixed $rules): array
    {
        return $this->normalizeRulesForDiff($rules);
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return $list;
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function leafName(string $path): string
    {
        $pos = strrpos($path, '.');

        return $pos !== false ? substr($path, $pos + 1) : $path;
    }

    private function similarity(string $a, string $b): float
    {
        $maxLen = max(strlen($a), strlen($b));
        if ($maxLen === 0) {
            return 1.0;
        }

        if (strlen($a) > 255 || strlen($b) > 255) {
            return 0.0;
        }

        return 1.0 - (levenshtein($a, $b) / $maxLen);
    }

    private function canonicalJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function shortValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return $this->canonicalJson($value);
    }

    private function migrateDraftSnippet(int $nextVersion, string $fromPath, string $toPath): string
    {
        $from = PhpLiteral::string($fromPath);
        $to = PhpLiteral::string($toPath);

        return "public function migrateDraft(array \$data, int \$fromVersion): array { if (\$fromVersion < {$nextVersion}) { /* map \$data[{$from}] -> \$data[{$to}] */ } return \$data; }";
    }
}
