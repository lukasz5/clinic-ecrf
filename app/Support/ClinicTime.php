<?php

namespace App\Support;

use App\Models\StudySite;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Request;
use Throwable;

/**
 * The database keeps UTC. People type and read the local time of the site, so
 * a value without an offset is interpreted in that zone. A value that carries
 * its own offset keeps its meaning.
 */
final class ClinicTime
{
    public static function zone(?StudySite $site = null): string
    {
        $zone = (string) ($site?->timezone ?: config('clinic.display_timezone', 'Europe/Warsaw'));

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }

    public static function parse(string $value, string $zone): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $zone)->utc();
    }

    /** Browser forms send local time; integrations send UTC or an explicit offset. */
    public static function zoneFor(Request $request, ?StudySite $site = null): string
    {
        return $request->expectsJson() ? 'UTC' : self::zone($site);
    }

    /**
     * Replace the given keys, when filled, with unambiguous UTC moments.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function normalize(array $data, array $keys, string $zone): array
    {
        foreach ($keys as $key) {
            if (filled($data[$key] ?? null)) {
                $data[$key] = self::parse((string) $data[$key], $zone)->toIso8601String();
            }
        }

        return $data;
    }

    /** Validation rule: the entered moment has already happened at the site. */
    public static function notInFuture(string $zone): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($zone): void {
            try {
                $moment = self::parse((string) $value, $zone);
            } catch (Throwable) {
                return; // the "date" rule reports unreadable values
            }
            if ($moment->isFuture()) {
                $fail('validation.before_or_equal')->translate([
                    'date' => 'bieżąca chwila ('.now($zone)->format('Y-m-d H:i').', '.$zone.')',
                ]);
            }
        };
    }

    /** Validation rule: the entered moment is still ahead. */
    public static function inFuture(string $zone): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($zone): void {
            try {
                $moment = self::parse((string) $value, $zone);
            } catch (Throwable) {
                return;
            }
            if (! $moment->isFuture()) {
                $fail('validation.after')->translate(['date' => 'bieżąca chwila']);
            }
        };
    }

    public static function show(?CarbonInterface $moment, ?string $zone = null, string $format = 'Y-m-d H:i'): string
    {
        return $moment === null ? '' : $moment->toImmutable()->setTimezone($zone ?? self::zone())->format($format);
    }

    /** Value of a datetime-local control. */
    public static function input(?CarbonInterface $moment = null, ?string $zone = null): string
    {
        return self::show($moment ?? now(), $zone, 'Y-m-d\TH:i');
    }
}
