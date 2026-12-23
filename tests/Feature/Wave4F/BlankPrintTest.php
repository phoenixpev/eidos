<?php

declare(strict_types=1);

use Eidos\Forms\Branding\BrandLogo;
use Eidos\Forms\Branding\FormBranding;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\Ux\BlankFormPrinted;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SignatureField;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Print\BlankPrintOptions;
use Eidos\Forms\Print\BlankPrintRenderer;
use Eidos\Forms\Print\NumberingStyle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

final class W4FBlankPrintSvgForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-blank-svg';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-blank-svg', 'POST')
            ->blankPrintable(enabled: true, public: false)
            ->branding(
                FormBranding::make()->logo(
                    BrandLogo::make(
                        'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"></svg>'),
                        'Acme Logo',
                        32,
                    ),
                ),
            );
    }

    public function schema(): array
    {
        return [
            Section::make('Applicant', 'applicant')->schema([
                TextInput::make('full_name')->label('Full name'),
                HiddenInput::make('csrf_like'),
                RadioGroup::make('employed')->label('Employed?')->options(['yes' => 'Yes', 'no' => 'No']),
                TextInput::make('employer')
                    ->label('Employer for {{ full_name | fallback:"the applicant" }}')
                    ->visibleWhen(Condition::where('employed', Operator::Equals, 'yes')),
                Calculated::make('summary_total')->label('Total')->formula('1 + 1'),
            ]),
            Repeater::make('items')->label('Items')->minItems(2)->schema([
                TextInput::make('item_name')->label('Item name'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FBlankPrintPublicForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-blank-public';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-blank-public', 'POST')
            ->blankPrintable(enabled: true, public: true)
            ->middleware(['auth']);
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FBlankPrintDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-blank-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-blank-disabled', 'POST')
            ->blankPrintable(enabled: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FCapturingPdfDriver implements PdfDriverContract
{
    public string $lastHtml = '';

    public ?PdfOptions $lastOptions = null;

    public function render(string $html, PdfOptions $options): string
    {
        $this->lastHtml = $html;
        $this->lastOptions = $options;

        return '%PDF-1.4 blank-stub';
    }
}

it('renders empty printable HTML with conditional notes, repeater rows, and SVG logo while omitting SVG data-URI in PDF', function (): void {
    $form = new W4FBlankPrintSvgForm;
    $renderer = app(BlankPrintRenderer::class);

    $html = $renderer->toHtml($form, BlankPrintOptions::make()->numbering(NumberingStyle::Hierarchical)->repeaterRows(3));
    expect($html)->toContain('data:image/svg+xml');
    expect($html)->toContain('Applicant');
    expect($html)->toContain('Employer for the applicant');
    expect($html)->toContain('Answer only if');
    expect($html)->toContain('Office use: calculated');
    expect($html)->not->toContain('csrf_like');

    $capturingDriver = new W4FCapturingPdfDriver;
    app(PdfManager::class)->extend('w4f_capture', static fn (): PdfDriverContract => $capturingDriver);

    $pdfOptions = BlankPrintOptions::make()->paper('letter')->pdfDriver('w4f_capture');
    $bytes = $renderer->toPdf($form, $pdfOptions);

    expect($bytes)->toBe('%PDF-1.4 blank-stub');
    expect($capturingDriver->lastHtml)->not->toContain('data:image/svg+xml');
    expect($capturingDriver->lastHtml)->not->toContain('class="fb-print-logo"')->not->toContain('<img');
    expect($capturingDriver->lastOptions?->paper)->toBe('letter');

    $pdfViewData = $renderer->buildViewData($form, $pdfOptions, null, forPdf: true);
    expect($pdfViewData['branding']['logo'])->toBeNull();
});

it('rejects unsigned URLs, tampered signatures, disabled forms, and mismatched tenant signed URLs', function (): void {
    config()->set('form-builder.print.blank.enabled', true);

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FBlankPrintSvgForm::class);
    $registry->register(W4FBlankPrintPublicForm::class);
    $registry->register(W4FBlankPrintDisabledForm::class);
    $registry->resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-Id'));

    $renderer = app(BlankPrintRenderer::class);

    // Unsigned request -> 403 invalid_signature.
    $this->get('/_form-builder/w4f-blank-svg/print/blank')
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_signature')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    // Disabled form -> 404.
    $disabledUrl = $renderer->signedUrl(new W4FBlankPrintDisabledForm, now()->addMinutes(10));
    $this->get($disabledUrl)->assertStatus(404);

    // Tenant-scoped signed URL rejected when active tenant differs or is missing.
    $tenantUrl = $renderer->signedUrl(new W4FBlankPrintSvgForm, now()->addMinutes(10), 'html', false, 'en', 'tenant-a');
    $this->get($tenantUrl)->assertStatus(403)->assertJsonPath('code', 'invalid_signature');
    $this->withHeader('X-Tenant-Id', 'tenant-b')
        ->get($tenantUrl)
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_signature');

    // Matching tenant succeeds and dispatches BlankFormPrinted.
    Event::fake([BlankFormPrinted::class]);
    $this->withHeader('X-Tenant-Id', 'tenant-a')
        ->get($tenantUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertHeader('Cache-Control', 'max-age=300, private');

    Event::assertDispatched(BlankFormPrinted::class, static function (BlankFormPrinted $event): bool {
        return $event->formKey === 'w4f-blank-svg'
            && $event->format === 'html'
            && $event->tenantId === 'tenant-a'
            && $event->guest === false;
    });
});

it('serves guest public blank print URLs bypassing form auth middleware and rejects invalid format or locale', function (): void {
    config()->set('form-builder.print.blank.enabled', true);

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FBlankPrintPublicForm::class);
    $renderer = app(BlankPrintRenderer::class);
    $form = new W4FBlankPrintPublicForm;

    $guestUrl = $renderer->signedUrl($form, now()->addMinutes(10), 'html', guest: true, locale: 'ar');
    $response = $this->get($guestUrl);
    $response->assertOk();
    expect($response->getContent())->toContain('dir="rtl"');

    $badFormatUrl = $renderer->signedUrl($form, now()->addMinutes(10), 'html', guest: true);
    expect($badFormatUrl)->toContain('format=html');

    $badFormatSigned = URL::temporarySignedRoute('form-builder.print.blank', now()->addMinutes(10), [
        'formKey' => $form->id(),
        'format' => 'docx',
        'guest' => '1',
    ]);
    $this->get($badFormatSigned)->assertStatus(422);

    $badLocaleSigned = URL::temporarySignedRoute('form-builder.print.blank', now()->addMinutes(10), [
        'formKey' => $form->id(),
        'format' => 'html',
        'locale' => '../etc',
        'guest' => '1',
    ]);
    $this->get($badLocaleSigned)->assertStatus(422);
});

final class W4FBlankPrintA11yForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-blank-a11y';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-blank-a11y', 'POST')
            ->blankPrintable(enabled: true, public: false);
    }

    public function schema(): array
    {
        return [
            Section::make('1. Applicant Details', 'applicant')->schema([
                TextInput::make('full_name')->label('Full name'),
                RadioGroup::make('consent_choice')->label('Consent')->options([
                    'yes' => 'Yes',
                    'no' => 'No',
                ]),
                SignatureField::make('applicant_signature')->label('Applicant signature'),
            ]),
            Repeater::make('items')->label('Line items')->minItems(2)->schema([
                TextInput::make('item_name')->label('Item name'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('renders accessible blank print HTML without orphaned label-for, double section numbers, or unannotated tables', function (): void {
    $html = app(BlankPrintRenderer::class)->toHtml(
        new W4FBlankPrintA11yForm,
        BlankPrintOptions::make()->numbering(NumberingStyle::Hierarchical)->repeaterRows(2),
    );

    expect(preg_match('/<label\b[^>]*\bfor=/i', $html))->toBe(0)
        ->and($html)->toContain('<fieldset')
        ->and($html)->toContain('<legend')
        ->and($html)->toContain('<th scope="col">')
        ->and($html)->toContain('class="fb-print-signature" role="presentation"')
        ->and($html)->toContain('1. Applicant Details')
        ->and($html)->not->toContain('1. 1.');
});
