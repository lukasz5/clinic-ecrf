<?php

namespace App\Support;

/**
 * Validated brand of this installation. Values are read on every call, so the
 * class holds no state. Technical identifiers (ODM namespace, E2B extension,
 * file names in exports) are not branding and do not come from here.
 */
final class Branding
{
    private const LOGO_TYPES = 'svg|png|webp|jpe?g';

    private const FAVICON_TYPES = 'svg|png|ico';

    public function name(): string
    {
        return $this->value('name');
    }

    public function organization(): string
    {
        return $this->value('organization');
    }

    public function titleSuffix(): string
    {
        return $this->organization() !== '' ? $this->organization() : $this->name();
    }

    /** Signature of e-mails. Without a custom name it stays what APP_NAME says. */
    public function mailName(): string
    {
        return $this->isDefault('name') ? (string) config('app.name') : $this->name();
    }

    public function supportEmail(): ?string
    {
        return $this->value('support_email') ?: null;
    }

    public function poweredBy(): ?string
    {
        return $this->value('powered_by') ?: null;
    }

    public function logoUrl(): string
    {
        return $this->fileUrl('logo');
    }

    public function faviconUrl(): string
    {
        return $this->fileUrl('favicon');
    }

    public function faviconType(): string
    {
        return match (strtolower(pathinfo($this->value('favicon'), PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            default => 'image/png',
        };
    }

    public function isDefault(string $key): bool
    {
        return $this->value($key) === config('branding.defaults.'.$key);
    }

    /** CSS custom properties, or an empty string when the stylesheet already has the right colours. */
    public function styles(): string
    {
        if ($this->isDefault('primary_color')) {
            return '';
        }

        $css = '';
        foreach (BrandPalette::from($this->value('primary_color')) as $property => $colour) {
            $css .= "{$property}:{$colour};";
        }

        return ":root{{$css}}";
    }

    public function value(string $key): string
    {
        return $this->validated($key) ?? (string) config('branding.defaults.'.$key);
    }

    /** @return list<string> keys whose configured value was refused */
    public function rejected(): array
    {
        return array_values(array_filter(
            array_keys((array) config('branding.defaults')),
            fn (string $key): bool => $this->validated($key) === null,
        ));
    }

    private function validated(string $key): ?string
    {
        $value = config('branding.'.$key);
        if ($value !== null && ! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return match ($key) {
            'name' => $value === '' ? null : $this->line($value, 60),
            'organization', 'powered_by' => $this->line($value, 120),
            'support_email' => $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null,
            'primary_color' => $this->colour($value),
            'logo' => $this->publicFile($value, self::LOGO_TYPES),
            'favicon' => $this->publicFile($value, self::FAVICON_TYPES),
            default => null,
        };
    }

    private function line(string $value, int $limit): ?string
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) === 0 && mb_strlen($value) <= $limit
            ? $value : null;
    }

    private function colour(string $value): ?string
    {
        if (preg_match('/\A#[0-9a-f]{3}\z/i', $value) === 1) {
            $value = '#'.$value[1].$value[1].$value[2].$value[2].$value[3].$value[3];
        }

        return preg_match('/\A#[0-9a-f]{6}\z/i', $value) === 1 ? strtolower($value) : null;
    }

    private function publicFile(string $value, string $types): ?string
    {
        $path = ltrim($value, '/');
        // Every segment starts with a letter, digit, "_" or "-": no scheme, host, query or "..".
        if (str_starts_with($value, '//')
            || preg_match('#\A(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:'.$types.')\z#i', $path) !== 1) {
            return null;
        }

        return is_file($this->absolutePath($path)) ? $path : null;
    }

    private function absolutePath(string $path): string
    {
        return str_starts_with($path, 'storage/')
            ? storage_path('app/public/'.substr($path, strlen('storage/')))
            : public_path($path);
    }

    private function fileUrl(string $key): string
    {
        $path = $this->value($key);
        $version = $this->isDefault($key) ? 'strefabadan-20260713' : (string) @filemtime($this->absolutePath($path));

        return asset($path).'?v='.$version;
    }
}
