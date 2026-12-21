<?php

declare(strict_types=1);

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CancelAction;
use Eidos\Forms\Actions\SaveDraftAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormProfile;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

it('defines default shortcuts config and loads it in FormConfig::fromDefaults', function (): void {
    expect(config('form-builder.shortcuts'))->toBe([
        'enabled' => true,
        'submit' => 'Mod+Enter',
        'save_draft' => 'Mod+S',
        'escape' => 'auto',
    ]);

    expect(FormConfig::fromDefaults('default-shortcuts')->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Mod+Enter',
        'saveDraft' => 'Mod+S',
        'escape' => 'auto',
    ]);
});

it('normalizes configured shortcuts and rejects invalid config values in FormConfig::fromDefaults', function (): void {
    config()->set('form-builder.shortcuts', [
        'enabled' => false,
        'submit' => 'shift+mod+enter',
        'save_draft' => null,
        'escape' => 'cancel',
    ]);

    expect(FormConfig::fromDefaults('custom-shortcuts')->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => 'Mod+Shift+Enter',
        'saveDraft' => null,
        'escape' => 'cancel',
    ]);

    config()->set('form-builder.shortcuts', [
        'enabled' => true,
        'submit' => 'Mod+W',
        'save_draft' => 'Mod+S',
        'escape' => 'auto',
    ]);

    expect(static fn (): FormConfig => FormConfig::fromDefaults('reserved-shortcut'))
        ->toThrow(InvalidArgumentException::class);

    config()->set('form-builder.shortcuts', [
        'enabled' => true,
        'submit' => 'Mod+Enter',
        'save_draft' => 'Mod+S',
        'escape' => 'close',
    ]);

    expect(static fn (): FormConfig => FormConfig::fromDefaults('bad-escape'))
        ->toThrow(InvalidArgumentException::class);
});

it('supports fluent shortcut overrides and withoutShortcuts on FormConfig', function (): void {
    $config = FormConfig::fromDefaults('fluent-shortcuts');

    $config->shortcuts(
        submit: 'ctrl+shift+enter',
        saveDraft: 'alt+s',
        escape: 'cancel',
    );

    expect($config->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Ctrl+Shift+Enter',
        'saveDraft' => 'Alt+S',
        'escape' => 'cancel',
    ]);

    $config->shortcuts(submit: '', escape: false);

    expect($config->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => null,
        'saveDraft' => 'Alt+S',
        'escape' => false,
    ]);

    $config->withoutShortcuts();

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => null,
        'saveDraft' => 'Alt+S',
        'escape' => false,
    ]);

    $config->shortcuts(submit: 'Alt+Enter');

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => 'Alt+Enter',
        'saveDraft' => 'Alt+S',
        'escape' => false,
    ]);

    $config->shortcuts(submit: false, saveDraft: false);

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => null,
        'saveDraft' => null,
        'escape' => false,
    ]);

    $config->shortcuts(enabled: true);

    expect($config->getShortcuts()['enabled'])->toBeTrue();

    expect(static fn (): FormConfig => FormConfig::fromDefaults('bare-shortcut')->shortcuts(submit: 's'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn (): FormConfig => FormConfig::fromDefaults('bad-escape')->shortcuts(escape: 'dismiss'))
        ->toThrow(InvalidArgumentException::class);
});

it('supports shortcut overrides and withoutShortcuts on FormProfile without clobbering unset config values', function (): void {
    $emptyProfile = FormProfile::make();

    expect($emptyProfile->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => null,
        'saveDraft' => null,
        'escape' => 'auto',
    ]);

    $config = FormConfig::fromDefaults('profile-shortcuts')
        ->shortcuts(submit: 'Mod+Enter', saveDraft: 'Alt+S', escape: 'cancel')
        ->applyProfile($emptyProfile);

    expect($config->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Mod+Enter',
        'saveDraft' => 'Alt+S',
        'escape' => 'cancel',
    ]);

    $partialProfile = FormProfile::make()->shortcuts(submit: 'shift+mod+enter');
    expect($partialProfile->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Mod+Shift+Enter',
        'saveDraft' => null,
        'escape' => 'auto',
    ]);

    $config->applyProfile($partialProfile);

    expect($config->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Mod+Shift+Enter',
        'saveDraft' => 'Alt+S',
        'escape' => 'cancel',
    ]);

    $clearSaveDraft = FormProfile::make()->shortcuts(saveDraft: '');
    expect($clearSaveDraft->getShortcuts()['saveDraft'])->toBeNull();

    $config->applyProfile($clearSaveDraft);

    expect($config->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Mod+Shift+Enter',
        'saveDraft' => null,
        'escape' => 'cancel',
    ]);

    $disabledProfile = FormProfile::make()->withoutShortcuts();
    expect($disabledProfile->getShortcuts()['enabled'])->toBeFalse();

    $config->applyProfile($disabledProfile);

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => 'Mod+Shift+Enter',
        'saveDraft' => null,
        'escape' => 'cancel',
    ]);

    $overrideWhileDisabled = FormProfile::make()->shortcuts(submit: 'Alt+Enter');
    expect($overrideWhileDisabled->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => 'Alt+Enter',
        'saveDraft' => null,
        'escape' => 'auto',
    ]);

    $config->applyProfile($overrideWhileDisabled);

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => 'Alt+Enter',
        'saveDraft' => null,
        'escape' => 'cancel',
    ]);

    $clearWithFalse = FormProfile::make()->shortcuts(submit: false, saveDraft: false);
    expect($clearWithFalse->getShortcuts())->toBe([
        'enabled' => true,
        'submit' => null,
        'saveDraft' => null,
        'escape' => 'auto',
    ]);

    $config->shortcuts(saveDraft: 'Alt+S')->applyProfile($clearWithFalse);

    expect($config->getShortcuts())->toBe([
        'enabled' => false,
        'submit' => null,
        'saveDraft' => null,
        'escape' => 'cancel',
    ]);

    expect(static fn (): FormProfile => FormProfile::make()->shortcuts(saveDraft: 'Mod+T'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn (): FormProfile => FormProfile::make()->shortcuts(escape: 'invalid'))
        ->toThrow(InvalidArgumentException::class);
});

it('validates, normalizes, clears, and serializes shortcuts on AbstractAction', function (): void {
    $submit = SubmitAction::make('Save');

    expect($submit->getShortcut())->toBeNull();
    expect($submit->toArray()['shortcut'])->toBeNull();

    $submit->shortcut('shift+mod+enter');

    expect($submit->getShortcut())->toBe('Mod+Shift+Enter');
    expect($submit->toArray()['shortcut'])->toBe('Mod+Shift+Enter');

    $submit->shortcut(null);

    expect($submit->getShortcut())->toBeNull();
    expect($submit->toArray()['shortcut'])->toBeNull();

    expect(static fn (): SubmitAction => SubmitAction::make()->shortcut(''))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn (): SubmitAction => SubmitAction::make()->shortcut('a'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn (): SubmitAction => SubmitAction::make()->shortcut('Mod+W'))
        ->toThrow(InvalidArgumentException::class);
});

it('serializes ui.shortcuts and actions.items[].shortcut while preserving single-tenant storageScope', function (): void {
    $makeRequest = static function (): Request {
        $request = Request::create('/shortcuts', 'GET');
        $session = new Store('test', new ArraySessionHandler(120), 'sess_shortcuts');
        $session->start();
        $request->setLaravelSession($session);

        return $request;
    };

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'shortcuts-form';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/shortcuts', 'POST')
                ->applyProfile(
                    FormProfile::make()->shortcuts(
                        enabled: true,
                        submit: 'ctrl+enter',
                        saveDraft: 'alt+s',
                        escape: 'cancel',
                    ),
                );
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->label('Title'),
            ];
        }

        public function actions(): ActionArea
        {
            return ActionArea::make()->actions([
                SaveDraftAction::make()->shortcut('alt+s'),
                CancelAction::make()->shortcut('esc'),
                SubmitAction::make('Save')->shortcut('shift+mod+enter'),
                SubmitAction::make('Publish', 'publish'),
            ]);
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $form->toInertiaProps($makeRequest());

    expect($props['ui']['shortcuts'])->toBe([
        'enabled' => true,
        'submit' => 'Ctrl+Enter',
        'saveDraft' => 'Alt+S',
        'escape' => 'cancel',
    ]);
    expect($props['autosave']['storageScope'])->toBeNull();

    $actionsByName = collect($props['actions']['items'])->keyBy('name');
    expect($actionsByName['save_draft']['shortcut'])->toBe('Alt+S');
    expect($actionsByName['cancel']['shortcut'])->toBe('Escape');
    expect($actionsByName['submit']['shortcut'])->toBe('Mod+Shift+Enter');
    expect($actionsByName['publish']['shortcut'])->toBeNull();

    $json = json_encode($props, JSON_THROW_ON_ERROR);
    expect($json)->toContain('"shortcuts":{"enabled":true,"submit":"Ctrl+Enter","saveDraft":"Alt+S","escape":"cancel"}');

    $disabledForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'shortcuts-disabled-form';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/shortcuts-disabled', 'POST')
                ->withoutShortcuts();
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->label('Title'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $disabledProps = $disabledForm->toInertiaProps($makeRequest());
    expect($disabledProps['ui']['shortcuts']['enabled'])->toBeFalse();
    expect($disabledProps['ui']['shortcuts']['submit'])->toBe('Mod+Enter');
    expect($disabledProps['ui']['shortcuts']['saveDraft'])->toBe('Mod+S');
    expect($disabledProps['ui']['shortcuts']['escape'])->toBe('auto');
});
