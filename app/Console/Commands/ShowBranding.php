<?php

namespace App\Console\Commands;

use App\Support\Branding;
use Illuminate\Console\Command;

class ShowBranding extends Command
{
    protected $signature = 'clinic:branding';

    protected $description = 'Show the brand settings in effect and the values that were refused.';

    public function handle(Branding $brand): int
    {
        $rejected = $brand->rejected();
        $this->table(['Ustawienie', 'Obowiązuje', 'Źródło'], array_map(
            static fn (string $key): array => [$key, $brand->value($key) ?: '(puste)', match (true) {
                in_array($key, $rejected, true) => 'wartość odrzucona, użyto domyślnej',
                $brand->isDefault($key) => 'domyślna',
                default => 'konfiguracja',
            }],
            array_keys((array) config('branding.defaults')),
        ));

        return $rejected === [] ? self::SUCCESS : self::FAILURE;
    }
}
