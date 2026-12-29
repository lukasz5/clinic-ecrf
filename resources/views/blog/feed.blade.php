<?php echo '<?xml version="1.0" encoding="UTF-8"?>'."\n"; ?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <title>Blog Clinic eCRF</title>
        <link>{{ route('blog.index') }}</link>
        <atom:link href="{{ route('blog.feed') }}" rel="self" type="application/rss+xml" />
        <description>Poradniki o eCRF i danych w badaniach klinicznych.</description>
        <language>pl</language>
@foreach ($articles as $article)
        <item>
            <title>{{ $article['title'] }}</title>
            <link>{{ url($article['url']) }}</link>
            <guid isPermaLink="true">{{ url($article['url']) }}</guid>
            <pubDate>{{ $article['published_at']->toRssString() }}</pubDate>
            <description>{{ $article['question'] }}</description>
        </item>
@endforeach
    </channel>
</rss>
