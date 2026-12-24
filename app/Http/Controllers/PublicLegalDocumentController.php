<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PublicLegalDocumentController extends Controller
{
    public function show(string $document): View
    {
        $definition = config("legal.documents.{$document}");

        abort_unless(is_array($definition), 404);

        $path = base_path('docs/legal/'.$definition['file']);

        abort_unless(File::isFile($path), 404, 'Legal document file is missing.');

        $documents = collect(config('legal.documents'))
            ->map(fn (array $item, string $slug): array => [
                ...$item,
                'slug' => $slug,
                'url' => route('legal.show', ['document' => $slug], false),
            ])
            ->values()
            ->all();

        return view('legal.show', [
            'document' => [
                ...$definition,
                'slug' => $document,
                'html' => Str::markdown(File::get($path), [
                    'html_input' => 'strip',
                    'allow_unsafe_links' => false,
                ]),
            ],
            'documents' => $documents,
        ]);
    }
}
