@extends('layouts.marketing')

@php
    $organizationId = config('marketing.publisher.organization_id');
    $blogGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'Blog',
        '@id' => route('blog.index').'#blog',
        'name' => 'Blog Clinic eCRF',
        'url' => route('blog.index'),
        'inLanguage' => 'pl-PL',
        'publisher' => ['@id' => $organizationId],
        'blogPost' => $articles->values()->map(fn (array $article) => [
            '@type' => 'BlogPosting',
            'headline' => $article['title'],
            'url' => url($article['url']),
            'datePublished' => $article['published_at']->toIso8601String(),
        ])->all(),
    ];
    $crumbGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Clinic eCRF', 'item' => url('/').'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Blog', 'item' => route('blog.index')],
        ],
    ];
@endphp

@section('title', 'Blog o eCRF i danych w badaniach klinicznych | Clinic')
@section('description', 'Poradniki o danych w badaniach klinicznych: query, karta obserwacji, SAE, walidacja, audit trail, SDV i zamknięcie bazy. Ze źródłami i przykładami.')
@section('og-title', 'Blog o eCRF i danych w badaniach klinicznych')
@section('og-description', 'Poradniki dla ośrodków, monitorów i menedżerów danych, ze źródłami i przykładami.')

@push('head')
<link rel="alternate" type="application/rss+xml" title="Blog Clinic eCRF" href="{{ route('blog.feed') }}">
@endpush

@push('structured-data')
<script type="application/ld+json">{!! json_encode($blogGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Blog</nav>
            <h1 class="page-title mt-5 max-w-3xl">Dane w badaniu klinicznym, krok po kroku</h1>
            <p class="lead mt-6">Piszemy dla ośrodków, monitorów i menedżerów danych. Każdy tekst odpowiada na jedno pytanie i podaje źródła: przepisy, wytyczne i specyfikacje.</p>
            <p class="small muted mt-5">Zespół StrefyBadań. <a class="text-link" href="{{ route('blog.feed') }}">Kanał RSS z nowymi artykułami</a></p>
        </div>
    </header>

    <div class="wrap py-12 lg:py-20">
        <ol class="article-list max-w-3xl" aria-label="Artykuły, od najnowszego">
            @foreach ($articles as $article)
                <li>
                    <p class="small muted"><time datetime="{{ $article['published_at']->toDateString() }}">{{ $article['published_at']->locale('pl')->translatedFormat('j F Y') }}</time></p>
                    <h2 class="sub-title mt-1"><a href="{{ url($article['url']) }}">{{ $article['title'] }}</a></h2>
                    <p class="mt-2">{{ $article['question'] }}</p>
                </li>
            @endforeach
        </ol>
    </div>
</main>
@endsection
