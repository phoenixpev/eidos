<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $dir }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
</head>
<body>
    <main
        id="fb-embed-root"
        data-fb-instance="{{ $instance }}"
        data-fb-form-key="{{ $formKey }}"
        data-fb-bootstrap="{{ $bootstrapJson }}"
    ></main>

    @if (!empty($bundleUrl))
        <script type="module" src="{{ $bundleUrl }}" defer></script>
    @endif
</body>
</html>
