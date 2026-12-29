@php
    $navigation = [
        ['Funkcje', url('/').'/#funkcje', false],
        ['Instalacja', url('/').'/#instalacja', false],
        ['White-label', route('white-label'), request()->routeIs('white-label')],
        ['Porównanie', route('ecrf-comparison'), request()->routeIs('ecrf-comparison')],
        ['Samouczki', route('tutorials'), request()->routeIs('tutorials')],
        ...(app(\App\Services\Marketing\Blog::class)->isAvailable() ? [['Blog', route('blog.index'), request()->routeIs('blog.*')]] : []),
        ['Kontakt', route('contact'), request()->routeIs('contact')],
    ];
@endphp
<header class="site-header">
    <div class="wrap site-header-row">
        <a class="brand" href="{{ url('/') }}/">
            <img src="{{ asset('images/brand/strefabadan-mark.svg') }}" alt="" width="36" height="36">
            <span><strong>Clinic eCRF</strong><small>StrefaBadań</small></span>
        </a>
        <nav class="site-nav" aria-label="Nawigacja główna">
            @foreach ($navigation as [$label, $url, $current])
                <a href="{{ $url }}" @if($current) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <a class="button button-main" style="color: #fff" href="{{ route('white-label') }}#wycena">Poproś o wycenę</a>
        </nav>
        <details class="menu">
            <summary class="button button-quiet">Menu</summary>
            <nav class="menu-panel" aria-label="Nawigacja główna, telefon">
                @foreach ($navigation as [$label, $url, $current])
                    <a href="{{ $url }}" @if($current) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
                <a class="button button-main mt-4" style="color: #fff" href="{{ route('white-label') }}#wycena">Poproś o wycenę</a>
            </nav>
        </details>
    </div>
</header>
