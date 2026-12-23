<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class I18nShowcaseForm extends AbstractForm
{
    /** @var list<string> */
    public const array AVAILABLE_LOCALES = ['en', 'es', 'ar'];

    /** @var list<string> */
    public const array RTL_LOCALES = ['ar'];

    private string $activeLocale = 'en';

    public function id(): string
    {
        return 'i18n-showcase-form';
    }

    public function withLocale(string $locale): static
    {
        $this->activeLocale = in_array($locale, self::AVAILABLE_LOCALES, true) ? $locale : 'en';

        return $this;
    }

    public function activeLocale(): string
    {
        return $this->activeLocale;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/i18n', 'POST')
            ->mode(FormMode::SinglePage)
            ->availableLocales(self::AVAILABLE_LOCALES)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        $prefix = "forms.{$this->id()}";
        $strings = self::overlayCatalog($this->activeLocale)['strings'];

        return [
            Alert::make('i18n_notice')
                ->info()
                ->title($strings["{$prefix}.display.i18n_notice.title"])
                ->body($strings["{$prefix}.display.i18n_notice.body"]),

            Grid::make(['default' => 1, 'md' => 2], 'i18n_grid')->gap(4)->schema([
                TextInput::make('full_name')
                    ->label($strings["{$prefix}.fields.full_name.label"])
                    ->placeholder($strings["{$prefix}.fields.full_name.placeholder"])
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('email')
                    ->label($strings["{$prefix}.fields.email.label"])
                    ->email()
                    ->placeholder($strings["{$prefix}.fields.email.placeholder"])
                    ->required()
                    ->sanitize(['trim', 'lowercase'])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('preferred_contact')
                    ->label($strings["{$prefix}.fields.preferred_contact.label"])
                    ->options([
                        'email' => $strings["{$prefix}.fields.preferred_contact.options.email"],
                        'phone' => $strings["{$prefix}.fields.preferred_contact.options.phone"],
                        'chat' => $strings["{$prefix}.fields.preferred_contact.options.chat"],
                    ])
                    ->default('email')
                    ->required()
                    ->columnSpanFull(),

                Textarea::make('message')
                    ->label($strings["{$prefix}.fields.message.label"])
                    ->placeholder($strings["{$prefix}.fields.message.placeholder"])
                    ->rows(4)
                    ->required()
                    ->maxLength(1000)
                    ->columnSpanFull(),
            ]),
        ];
    }

    /**
     * Deterministic offline overlay catalog mirroring the `forms.{formKey}.*` key structure.
     *
     * @return array{
     *     locale: string,
     *     label: string,
     *     dir: 'ltr'|'rtl',
     *     strings: array<string, string>,
     * }
     */
    public static function overlayCatalog(string $locale): array
    {
        $catalog = [
            'en' => [
                'locale' => 'en',
                'label' => 'English',
                'dir' => 'ltr',
                'strings' => [
                    'forms.i18n-showcase-form.display.i18n_notice.title' => 'Runtime Locale Switching & RTL Support',
                    'forms.i18n-showcase-form.display.i18n_notice.body' => 'Switch between English (LTR), Spanish (LTR), and Arabic (RTL) overlays with zero external network requests.',
                    'forms.i18n-showcase-form.fields.full_name.label' => 'Full Name',
                    'forms.i18n-showcase-form.fields.full_name.placeholder' => 'Jordan Avery',
                    'forms.i18n-showcase-form.fields.email.label' => 'Email Address',
                    'forms.i18n-showcase-form.fields.email.placeholder' => 'jordan@example.test',
                    'forms.i18n-showcase-form.fields.preferred_contact.label' => 'Preferred Contact Method',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.email' => 'Email',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.phone' => 'Phone Call',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.chat' => 'Live Chat',
                    'forms.i18n-showcase-form.fields.message.label' => 'Message',
                    'forms.i18n-showcase-form.fields.message.placeholder' => 'Tell us how we can support your team...',
                    'forms.i18n-showcase-form.actions.submit.label' => 'Send Request',
                    'forms.i18n-showcase-form.actions.submit.loading' => 'Submitting...',
                ],
            ],
            'es' => [
                'locale' => 'es',
                'label' => 'Español',
                'dir' => 'ltr',
                'strings' => [
                    'forms.i18n-showcase-form.display.i18n_notice.title' => 'Cambio de idioma en tiempo de ejecución y soporte RTL',
                    'forms.i18n-showcase-form.display.i18n_notice.body' => 'Cambia entre inglés (LTR), español (LTR) y árabe (RTL) sin solicitudes de red externas.',
                    'forms.i18n-showcase-form.fields.full_name.label' => 'Nombre completo',
                    'forms.i18n-showcase-form.fields.full_name.placeholder' => 'Sofía Morales',
                    'forms.i18n-showcase-form.fields.email.label' => 'Correo electrónico',
                    'forms.i18n-showcase-form.fields.email.placeholder' => 'sofia@ejemplo.test',
                    'forms.i18n-showcase-form.fields.preferred_contact.label' => 'Método de contacto preferido',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.email' => 'Correo electrónico',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.phone' => 'Llamada telefónica',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.chat' => 'Chat en vivo',
                    'forms.i18n-showcase-form.fields.message.label' => 'Mensaje',
                    'forms.i18n-showcase-form.fields.message.placeholder' => 'Cuéntanos cómo podemos ayudar a tu equipo...',
                    'forms.i18n-showcase-form.actions.submit.label' => 'Enviar solicitud',
                    'forms.i18n-showcase-form.actions.submit.loading' => 'Enviando...',
                ],
            ],
            'ar' => [
                'locale' => 'ar',
                'label' => 'العربية',
                'dir' => 'rtl',
                'strings' => [
                    'forms.i18n-showcase-form.display.i18n_notice.title' => 'تبديل اللغة أثناء التشغيل ودعم الكتابة من اليمين إلى اليسار',
                    'forms.i18n-showcase-form.display.i18n_notice.body' => 'بدّل بين الإنجليزية (LTR) والإسبانية (LTR) والعربية (RTL) دون أي طلبات شبكة خارجية.',
                    'forms.i18n-showcase-form.fields.full_name.label' => 'الاسم الكامل',
                    'forms.i18n-showcase-form.fields.full_name.placeholder' => 'أحمد سالم',
                    'forms.i18n-showcase-form.fields.email.label' => 'البريد الإلكتروني',
                    'forms.i18n-showcase-form.fields.email.placeholder' => 'ahmed@example.test',
                    'forms.i18n-showcase-form.fields.preferred_contact.label' => 'طريقة التواصل المفضلة',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.email' => 'البريد الإلكتروني',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.phone' => 'مكالمة هاتفية',
                    'forms.i18n-showcase-form.fields.preferred_contact.options.chat' => 'محادثة مباشرة',
                    'forms.i18n-showcase-form.fields.message.label' => 'الرسالة',
                    'forms.i18n-showcase-form.fields.message.placeholder' => 'أخبرنا كيف يمكننا دعم فريقك...',
                    'forms.i18n-showcase-form.actions.submit.label' => 'إرسال الطلب',
                    'forms.i18n-showcase-form.actions.submit.loading' => 'جارٍ الإرسال...',
                ],
            ],
        ];

        return $catalog[$locale] ?? $catalog['en'];
    }

    public function actions(): ActionArea
    {
        $prefix = "forms.{$this->id()}";
        $strings = self::overlayCatalog($this->activeLocale)['strings'];

        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make($strings["{$prefix}.actions.submit.label"])
                    ->loadingLabel($strings["{$prefix}.actions.submit.loading"])
                    ->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Localized request submitted cleanly.',
        );
    }
}
