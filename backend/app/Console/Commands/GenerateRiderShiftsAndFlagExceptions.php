<?php

namespace App\Console\Commands;

use App\Models\RiderAttendance;
use App\Models\RiderShift;
use App\Models\RiderShiftTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateRiderShiftsAndFlagExceptions extends Command
{
    protected $signature = 'chacha:rider-shifts:maintain {--days=14 : Number of days ahead to generate recurring shifts}';
    protected $description = 'Generate recurring rider shifts and flag missed check-ins after duty ends';

    public function handle(): int
    {
        $days = max(1, min(60, (int) $this->option('days')));
        $created = 0;
        $templates = RiderShiftTemplate::query()->where('is_active', true)->with('rider')->get();

        foreach ($templates as $template) {
            $today = CarbonImmutable::today($template->timezone);
            for ($offset = 0; $offset < $days; $offset++) {
                $date = $today->addDays($offset);
                if ($date->dayOfWeek !== $template->weekday || $date->lt($template->effective_from)) continue;
                if ($template->effective_until && $date->gt($template->effective_until)) continue;
                if ($template->rider?->riderProfile?->approval_status !== 'approved') continue;

                $startsAt = CarbonImmutable::parse($date->toDateString().' '.$template->starts_at_local, $template->timezone);
                $endsAt = $startsAt->addMinutes($template->duration_minutes);
                if ($endsAt->lte(now())) continue;
                $startsUtc = $startsAt->utc();
                $endsUtc = $endsAt->utc();
                if (RiderShift::query()->where('template_id', $template->id)->where('starts_at', $startsUtc)->exists()) continue;
                $overlap = RiderShift::query()->where('rider_id', $template->rider_id)->where('status', 'scheduled')
                    ->where('starts_at', '<', $endsUtc)->where('ends_at', '>', $startsUtc)->exists();
                if ($overlap) continue;

                $created += RiderShift::query()->firstOrCreate([
                    'template_id' => $template->id,
                    'starts_at' => $startsUtc,
                ], [
                    'rider_id' => $template->rider_id,
                    'title' => $template->title,
                    'ends_at' => $endsUtc,
                    'timezone' => $template->timezone,
                    'grace_minutes' => $template->grace_minutes,
                    'status' => 'scheduled',
                    'notes' => $template->notes,
                    'created_by' => $template->created_by,
                ])->wasRecentlyCreated ? 1 : 0;
            }
        }

        $absent = 0;
        RiderShift::query()->where('status', 'scheduled')
            ->where('ends_at', '<', now())
            ->whereDoesntHave('attendance')
            ->orderBy('id')->chunkById(100, function ($shifts) use (&$absent): void {
                foreach ($shifts as $shift) {
                    $inserted = DB::table('rider_attendances')->insertOrIgnore([
                        'rider_id' => $shift->rider_id,
                        'shift_id' => $shift->id,
                        'status' => 'absent',
                        'late_minutes' => 0,
                        'exception_code' => 'missed_check_in',
                        'exception_note' => 'No check-in was recorded before the assigned shift ended.',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $absent += $inserted;
                }
            });

        $this->info("Generated {$created} recurring shift(s); flagged {$absent} missed check-in(s).");
        return self::SUCCESS;
    }
}
