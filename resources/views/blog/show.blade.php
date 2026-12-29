@extends('layouts.marketing')

@php
    $organizationId = config('marketing.publisher.organization_id');
    $url = url($article['url']);
    $articleGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $article['title'],
        'description' => $article['description'],
        'inLanguage' => 'pl-PL',
        'datePublished' => $article['published_at']->toIso8601String(),
        'dateModified' => $article['modified_at']->toIso8601String(),
        'mainEntityOfPage' => $url,
        'url' => $url,
        'image' => asset('images/marketing/og-clinic-ecrf.png'),
        'author' => ['@type' => 'Organization', 'name' => 'Zespół StrefyBadań', 'url' => 'https://strefabadan.pl'],
        'publisher' => ['@id' => $organizationId],
        'isPartOf' => ['@id' => route('blog.index').'#blog'],
    ];
    $crumbGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Clinic eCRF', 'item' => url('/').'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Blog', 'item' => route('blog.index')],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $article['title'], 'item' => $url],
        ],
    ];
@endphp

@section('title', $article['seo_title'])
@section('description', $article['description'])
@section('og-title', $article['title'])
@section('og-description', $article['question'])
@section('og-type', 'article')

@push('head')
<link rel="alternate" type="application/rss+xml" title="Blog Clinic eCRF" href="{{ route('blog.feed') }}">
<meta property="article:published_time" content="{{ $article['published_at']->toIso8601String() }}">
<meta property="article:modified_time" content="{{ $article['modified_at']->toIso8601String() }}">
@endpush

@push('structured-data')
<script type="application/ld+json">{!! json_encode($articleGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / <a href="{{ route('blog.index') }}">Blog</a></nav>
            <h1 class="page-title mt-5 max-w-4xl">{{ $article['title'] }}</h1>
            <p class="lead mt-6">{{ $article['lead'] }}</p>
            <p class="small muted mt-5">Zespół StrefyBadań, <time datetime="{{ $article['published_at']->toDateString() }}">{{ $article['published_at']->locale('pl')->translatedFormat('j F Y') }}</time>@if ($article['modified_at']->gt($article['published_at'])), aktualizacja <time datetime="{{ $article['modified_at']->toDateString() }}">{{ $article['modified_at']->locale('pl')->translatedFormat('j F Y') }}</time>@endif</p>
        </div>
    </header>

    <div class="wrap grid gap-12 py-12 lg:grid-cols-[1fr_17rem] lg:gap-20 lg:py-20">
        <div class="min-w-0">
            <article class="prose-doc [&>h2:first-child]:mt-0">
                {!! $body['html'] !!}
            </article>
            @if ($related->isNotEmpty())
                <section class="mt-14 max-w-[44rem] border-t border-line pt-8" aria-labelledby="powiazane">
                    <h2 id="powiazane" class="sub-title">Czytaj też</h2>
                    <ul class="mt-4 grid gap-3">
                        @foreach ($related as $other)
                            <li><a class="text-link" href="{{ url($other['url']) }}">{{ $other['title'] }}</a></li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>

        <aside class="self-start lg:sticky lg:top-28">
            <nav class="small grid gap-2 border-l-2 border-line pl-5" aria-label="Spis treści">
                <p class="font-semibold text-ink">W tym tekście</p>
                @foreach ($body['toc'] as $id => $label)
                    <a class="hover:text-teal" href="#{{ $id }}">{{ $label }}</a>
                @endforeach
            </nav>
            <div class="mt-8 rounded-xl border border-line bg-ice p-5">
                <p class="font-semibold text-ink">{{ $article['page']['title'] }}</p>
                <p class="small mt-2">{{ $article['page']['text'] }}</p>
                <a class="button button-main mt-4 w-full" href="{{ url($article['page']['path']) }}">{{ $article['page']['label'] }}</a>
            </div>
        </aside>
    </div>
</main>
@endsection
