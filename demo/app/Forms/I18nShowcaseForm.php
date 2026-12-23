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

    public function id(): string
    {
        return 'i18n-showcase-form';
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
        return [
            Alert::make('i18n_notice')
                ->info()
                ->title('Runtime Locale Switching & RTL Support')
                ->body('Switch between English (LTR), Spanish (LTR), and Arabic (RTL) overlays with zero external network requests.'),

            Grid::make(['default' => 1, 'md' => 2], 'i18n_grid')->gap(4)->schema([
                TextInput::make('full_name')
                    ->label('Full Name')
                    ->placeholder('Jordan Avery')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('email')
                    ->label('Email Address')
                    ->email()
                    ->placeholder('jordan@example.test')
                    ->required()
                    ->sanitize(['trim', 'lowercase'])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('preferred_contact')
                    ->label('Preferred Contact Method')
                    ->options([
                        'email' => 'Email',
                        'phone' => 'Phone Call',
                        'chat' => 'Live Chat',
                    ])
                    ->default('email')
                    ->required()
                    ->columnSpanFull(),

                Textarea::make('message')
                    ->label('Message')
                    ->placeholder('Tell us how we can support your team...')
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
                ],
            ],
            'es' => [
                'locale' => 'es',
                'label' => 'Español',
                'dir' => 'ltr',
                'strings' => [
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
                ],
            ],
            'ar' => [
                'locale' => 'ar',
                'label' => 'العربية',
                'dir' => 'rtl',
                'strings' => [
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
                ],
            ],
        ];

        return $catalog[$locale] ?? $catalog['en'];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Send Request')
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
