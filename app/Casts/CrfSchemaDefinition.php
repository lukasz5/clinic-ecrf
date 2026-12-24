<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use stdClass;

/**
 * Exposes the schema as an operational PHP array while retaining JSON object
 * identity for terminology payloads (including empty and numeric-key objects).
 */
final class CrfSchemaDefinition implements CastsAttributes
{
    /**
     * @return array<string, mixed>|null
     *
     * @throws JsonException
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $document = json_decode((string) $value, false, 128, JSON_THROW_ON_ERROR);
        if (! $document instanceof stdClass) {
            throw new JsonException('Stored CRF definition must be a JSON object.');
        }

        return $this->toOperationalValue($document);
    }

    /**
     * @throws JsonException
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = json_decode($value, false, 128, JSON_THROW_ON_ERROR);
        }

        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            128,
        );
    }

    private function toOperationalValue(mixed $value, ?string $key = null): mixed
    {
        if ($key === 'terminology') {
            return $value;
        }

        if ($value instanceof stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $childKey => $childValue) {
                $result[$childKey] = $this->toOperationalValue($childValue, $childKey);
            }

            return $result;
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->toOperationalValue($item), $value);
        }

        return $value;
    }
}
