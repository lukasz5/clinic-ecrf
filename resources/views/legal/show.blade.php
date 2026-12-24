@extends('layouts.marketing')

@section('title', $document['title'].' | Clinic eCRF')
@section('description', $document['title'].': aktualna wersja dokumentu dla użytkowników i klientów Clinic eCRF.')

@push('head')
    <style>
        .legal-prose h1 { margin: 0 0 1.25rem; font-size: clamp(1.85rem, 4vw, 2.5rem); font-weight: 600; line-height: 1.15; color: #142033; }
        .legal-prose h2 { margin-top: 2rem; font-size: 1.25rem; font-weight: 600; color: #142033; }
        .legal-prose p, .legal-prose li { margin-top: .8rem; line-height: 1.75; color: #2c3a50; }
        .legal-prose ul, .legal-prose ol { margin: .75rem 0 0 1.4rem; }
        .legal-prose table { width: 100%; margin-top: 1rem; border-collapse: collapse; font-size: .875rem; }
        .legal-prose th, .legal-prose td { border: 1px solid #e2e8f0; padding: .75rem; text-align: left; vertical-align: top; }
        .legal-prose th { background: #f8fafc; color: #334155; }
        .legal-prose code { border-radius: .25rem; background: #f1f5f9; padding: .1rem .3rem; }
    </style>
@endpush

@section('content')
    <main id="start" class="wrap grid gap-10 py-10 lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-16 lg:py-16">
        <nav class="small grid content-start gap-2 self-start border-l-2 border-line pl-5" aria-label="Dokumenty prawne">
            @foreach ($documents as $item)
                <a class="py-1 hover:text-teal {{ $item['slug'] === $document['slug'] ? 'font-semibold text-teal' : '' }}" href="{{ $item['url'] }}" @if($item['slug'] === $document['slug']) aria-current="page" @endif>{{ $item['title'] }}</a>
            @endforeach
        </nav>

        <article class="min-w-0 max-w-3xl">
            <p class="small muted mb-6">Wersja {{ $document['version'] }}, data {{ $document['effective_date'] }}</p>
            <div class="legal-prose">{!! $document['html'] !!}</div>
        </article>
    </main>
@endsection
