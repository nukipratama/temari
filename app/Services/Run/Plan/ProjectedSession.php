<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Models\PlannedSession;
use Illuminate\Support\Carbon;
use Override;

/**
 * A planned day {@see PlanProjection} holds in memory and never saves. It reads as the row it stands
 * for, keeping each value once cast: a forecast reads the same few days thousands of times.
 */
final class ProjectedSession extends PlannedSession
{
    /** @var array<string, mixed> */
    private array $read = [];

    public static function from(PlannedSession $row): PlannedSession
    {
        $day = new self();
        $day->setRawAttributes($row->getAttributes());

        return $day;
    }

    #[Override]
    public function __get($key): mixed
    {
        if (array_key_exists($key, $this->read)) {
            return $this->read[$key];
        }

        $value = parent::__get($key);
        if (! $value instanceof Carbon) {
            $this->read[$key] = $value;
        }

        return $value;
    }

    #[Override]
    public function __isset($key): bool
    {
        return $this->__get($key) !== null;
    }

    /** Keeps a typed value as given, and an array as its JSON column would hand it back. */
    #[Override]
    public function setAttribute($key, $value): static
    {
        if ($key === 'date') {
            parent::setAttribute($key, $value);

            return $this;
        }

        $this->read[$key] = is_array($value) ? json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR) : $value;

        return $this;
    }

    #[Override]
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }

        return $this;
    }
}
