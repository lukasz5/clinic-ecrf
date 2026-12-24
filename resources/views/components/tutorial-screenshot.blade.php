@props(['name', 'alt', 'caption', 'width', 'height'])

<figure class="shot my-5">
    <a class="block" href="{{ asset('images/marketing/tutorials-20261013/'.$name.'.webp') }}" target="_blank" rel="noopener noreferrer" aria-label="Powiększ zrzut: {{ $alt }} (nowa karta)">
        <img src="{{ asset('images/marketing/tutorials-20261013/'.$name.'-960.webp') }}" srcset="{{ asset('images/marketing/tutorials-20261013/'.$name.'-960.webp') }} 960w, {{ asset('images/marketing/tutorials-20261013/'.$name.'.webp') }} {{ $width }}w" sizes="(max-width: 640px) calc(100vw - 6rem), (max-width: 1024px) calc(100vw - 10rem), 872px" alt="{{ $alt }}" width="{{ $width }}" height="{{ $height }}" loading="lazy" decoding="async">
    </a>
    <figcaption>{{ $caption }} <span class="block font-medium">Dane syntetyczne, kliknij obraz, aby powiększyć</span></figcaption>
</figure>
