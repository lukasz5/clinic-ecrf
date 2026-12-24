<?php

namespace App\Casts;

use App\Services\Audit\CanonicalJson;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonException;

final class CanonicalJsonDocument implements CastsAttributes
{
    /** @throws JsonException */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : json_decode((string) $value, true, 128, JSON_THROW_ON_ERROR);
    }

    /** @throws JsonException */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return CanonicalJson::encode(is_string($value)
            ? json_decode($value, true, 128, JSON_THROW_ON_ERROR)
            : $value);
    }
}
