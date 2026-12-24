@inject('brand', 'App\Support\Branding')
@if($brand->isDefault('favicon'))
    <link rel="icon" href="{{ asset('favicon-512.png') }}?v=strefabadan-20260713" type="image/png" sizes="512x512">
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}?v=strefabadan-20260713" type="image/x-icon">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=strefabadan-20260713" sizes="180x180">
@else
    <link rel="icon" href="{{ $brand->faviconUrl() }}" type="{{ $brand->faviconType() }}">
@if($brand->faviconType() === 'image/png')
    <link rel="apple-touch-icon" href="{{ $brand->faviconUrl() }}">
@endif
@endif
