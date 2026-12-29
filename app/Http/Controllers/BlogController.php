<?php

namespace App\Http\Controllers;

use App\Services\Marketing\Blog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

class BlogController extends Controller
{
    public function __construct(private readonly Blog $blog) {}

    public function index(): View
    {
        abort_unless($this->blog->isAvailable(), 404);

        return view('blog.index', ['articles' => $this->blog->published()]);
    }

    public function show(string $slug): View
    {
        $article = $this->blog->published()->get($slug);
        abort_if($article === null, 404);

        return view('blog.show', [
            'article' => $article,
            'body' => $this->blog->render($article),
            'related' => $this->blog->related($article),
        ]);
    }

    public function feed(): Response
    {
        abort_unless($this->blog->isAvailable(), 404);

        return response()
            ->view('blog.feed', ['articles' => $this->blog->published()])
            ->header('Content-Type', 'text/xml; charset=UTF-8');
    }
}
