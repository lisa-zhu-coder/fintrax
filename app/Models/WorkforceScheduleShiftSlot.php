<?php

namespace App\Models;

use App\Services\Workforce\StoreOperatingHoursService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceScheduleShiftSlot extends Model
{
    protected $fillable = [
        'schedule_shift_id',
        'starts_at',
        'ends_at',
        'starts_utc_offset_minutes',
        'ends_utc_offset_minutes',
        'sort_order',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'starts_utc_offset_minutes' => 'integer',
        'ends_utc_offset_minutes' => 'integer',
        'sort_order' => 'integer',
    ];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleShift::class, 'schedule_shift_id');
    }

    public function startsInstant(string $timezone = 'Europe/Madrid'): CarbonImmutable
    {
        return $this->instantFromWall(
            (string) $this->getRawOriginal('starts_at'),
            $this->starts_utc_offset_minutes,
            $timezone
        );
    }

    public function endsInstant(string $timezone = 'Europe/Madrid'): CarbonImmutable
    {
        return $this->instantFromWall(
            (string) $this->getRawOriginal('ends_at'),
            $this->ends_utc_offset_minutes,
            $timezone
        );
    }

    public function durationMinutes(): int
    {
        $start = $this->startsInstant();
        $end = $this->endsInstant();

        return $end->gt($start) ? (int) $start->diffInMinutes($end) : 0;
    }

    private function instantFromWall(string $raw, ?int $offsetMinutes, string $timezone): CarbonImmutable
    {
        $wall = substr(str_replace('T', ' ', $raw), 0, 19);
        if ($offsetMinutes === null) {
            return CarbonImmutable::parse($wall, $timezone);
        }
        $offset = app(StoreOperatingHoursService::class)->minutesToOffset((int) $offsetMinutes);

        return CarbonImmutable::parse($wall.$offset)->timezone($timezone);
    }
}
