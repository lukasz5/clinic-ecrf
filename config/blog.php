<?php

/*
 * Blog strony publicznej. Kalendarz i teksty leżą w katalogu "path"; publiczne wydanie źródeł
 * go nie zawiera i wtedy strona działa bez bloga.
 */
return [
    'path' => env('BLOG_PATH', resource_path('content/blog')),

    // Podgląd bloga na wybrany moment, na przykład BLOG_AS_OF="2027-03-01 08:00". Puste: teraz.
    'as_of' => env('BLOG_AS_OF'),
];
