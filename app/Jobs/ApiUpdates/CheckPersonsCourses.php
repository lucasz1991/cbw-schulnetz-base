<?php

namespace App\Jobs\ApiUpdates;

use App\Models\Person;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use App\Services\Helper\DateParser;


class CheckPersonsCourses implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public $backoff = [10, 60, 180];

    /** A lost queue row must not block this person's course check forever. */
    public int $uniqueFor = 3600;

    // Fenster konfigurieren: Vergangenheit/Zukunft
    private const PAST_YEARS   = 2; // ab jetzt -2 Jahre
    private const FUTURE_YEARS = 1; // bis jetzt +1 Jahr

    public bool $withoutCooldown = false;

    public function __construct(public int $personPk, bool $withoutCooldown = false)
    {
        $this->withoutCooldown = $withoutCooldown;
    }

    public function uniqueId(): string
    {
        return 'check-persons-courses:' . $this->personPk
            . ($this->withoutCooldown ? ':without-cooldown' : '');
    }

    public function handle(): void
    {
        // Fenster einmal berechnen (für Log)
        $windowStart = $this->windowStart();
        $windowEnd   = $this->windowEnd();

        // Zentrales Log-Array
        $log = [
            'person_pk'    => $this->personPk,
            'person_id'    => null,
            'role'         => null,
            'status'       => null,
            'messages'     => [],
            'window_start' => $windowStart->toDateString(),
            'window_end'   => $windowEnd->toDateString(),
            'klassen_ids'  => [],
            'klassen_ids_total' => 0,
            'klassen_ids_limited' => false,
            'jobs_dispatched' => 0,
            'without_cooldown' => $this->withoutCooldown,
        ];

        $writeLog = function (string $level = 'info') use (&$log) {
            $log['messages'] = array_values(array_unique($log['messages']));
            if (config('api_sync.debug_logs', false)) {
                Log::log($level, 'CheckPersonsCourses summary', $log);
            }
        };

        $person = Person::find($this->personPk);
        if (! $person) {
            $log['status']    = 'person_not_found';
            $log['messages'][] = "Person nicht gefunden.";
            $writeLog('warning');
            return;
        }

        $role = $person->role ?? 'guest';
        $pd   = $person->programdata ?? null;

        $log['person_id'] = $person->person_id;
        $log['role']      = $role;

        if (empty($pd)) {
            $log['status']    = 'no_programdata';
            $log['messages'][] = "Keine programdata vorhanden.";
            $writeLog('info');
            return;
        }

        // FERI-Bloecke haben keine klassen_id und laufen daher am regulaeren
        // Kurs-Sync vorbei — eigener Job synthetisiert lokale Ferien-Kurse
        // (Berichtsheft fuer Ferienwochen, siehe MODEL_COORDINATION.md).
        if ($role !== 'tutor') {
            SyncPersonFerienCourses::dispatch($person->id);
            $log['messages'][] = 'SyncPersonFerienCourses dispatched.';
        }

        $klassenIds = $role === 'tutor'
            ? $this->extractTutorKlassenIds($pd)
            : $this->extractGuestKlassenIds($pd);

        if ($klassenIds->isEmpty()) {
            $log['status']    = 'no_klassen_ids';
            $log['messages'][] = "Keine klassen_id im Fenster.";
            $writeLog('info');
            return;
        }

        $maxJobs = max(1, (int) config('api_sync.max_course_jobs_per_person', 100));
        $totalKlassenIds = $klassenIds->count();
        $dispatchKlassenIds = $klassenIds->take($maxJobs)->values();

        if ($totalKlassenIds > $maxJobs) {
            $log['klassen_ids_limited'] = true;
            $log['messages'][] = "Kursjob-Dispatch begrenzt: {$totalKlassenIds} klassen_id gefunden, {$maxJobs} werden verarbeitet.";

            Log::warning('CheckPersonsCourses: Kursjob-Dispatch fuer Person begrenzt.', [
                'person_pk' => $person->id,
                'person_id' => $person->person_id,
                'role' => $role,
                'klassen_ids_total' => $totalKlassenIds,
                'max_course_jobs_per_person' => $maxJobs,
            ]);
        }

        // Jobs dispatchen (ohne Einzel-Logs)
        foreach ($dispatchKlassenIds as $kid) {
            CreateOrUpdateCourse::dispatch($kid, $this->withoutCooldown);
        }

        $log['status']          = 'ok';
        $log['klassen_ids']     = $dispatchKlassenIds->all();
        $log['klassen_ids_total'] = $totalKlassenIds;
        $log['jobs_dispatched'] = $dispatchKlassenIds->count();
        $log['messages'][]      = "CreateOrUpdateCourse Jobs dispatched.";

        $writeLog('info');
    }

    protected function windowStart(): Carbon
    {
        return now()->startOfDay()->subYears(self::PAST_YEARS);
    }

    protected function windowEnd(): Carbon
    {
        return now()->endOfDay()->addYears(self::FUTURE_YEARS);
    }

    protected function parseDate(?string $value): ?Carbon
    {
        $ymd = DateParser::date($value); // gibt null oder "YYYY-MM-DD"
        if (! $ymd) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $ymd)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Teilnehmer (guest):
     * programdata['tn_baust'][].beginn_baustein + .klassen_id
     * Filter: start ∈ [windowStart, windowEnd]
     */
    protected function extractGuestKlassenIds(array $programdata)
    {
        $from = $this->windowStart();
        $to   = $this->windowEnd();

        $rows = Arr::get($programdata, 'tn_baust', []);
        return collect($rows)
            ->filter(function ($row) use ($from, $to) {
                if (!is_array($row)) return false;
                $start = $this->parseDate($row['beginn_baustein'] ?? null);
                if (!$start) return false;
                return $start->gte($from) && $start->lte($to);
            })
            ->map(fn($row) => $row['klassen_id'] ?? null)
            ->filter(fn($v) => is_string($v) && trim($v) !== '')
            ->map(fn($v) => trim($v))
            ->unique()
            ->values();
    }

    /**
     * Tutor:
     * programdata['courses'][].beginn + .klassen_id
     * Filter: start ∈ [windowStart, windowEnd]
     */
    protected function extractTutorKlassenIds(array $programdata)
    {
        $from = $this->windowStart();
        $to   = $this->windowEnd();

        $rows = Arr::get($programdata, 'courses', []);
        return collect($rows)
            ->filter(function ($row) use ($from, $to) {
                if (!is_array($row)) return false;
                $start = $this->parseDate($row['beginn'] ?? null);
                if (!$start) return false;
                return $start->gte($from) && $start->lte($to);
            })
            ->map(fn($row) => $row['klassen_id'] ?? null)
            ->filter(fn($v) => is_string($v) && trim($v) !== '')
            ->map(fn($v) => trim($v))
            ->unique()
            ->values();
    }
}
