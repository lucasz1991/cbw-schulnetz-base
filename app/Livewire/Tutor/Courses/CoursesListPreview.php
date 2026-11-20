<?php

namespace App\Livewire\Tutor\Courses;

use App\Models\Person;
use App\Models\User;
use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Carbon;

class CoursesListPreview extends Component
{
    /** Long sessions skip the login refresh; reload the tutor program at most hourly. */
    private const TUTOR_PROGRAM_REFRESH_MINUTES = 60;

    public bool $showAll = false; // <-- übergibt die Ansichtseinstellung
    public $courses;

    public function mount(bool $showAll = false): void
    {
        $this->showAll = $showAll;
        $this->refreshStaleTutorPrograms(Auth::user());
        $person = Auth::user()?->person;

        if (!$person) {
            $this->courses = collect();
            return;
        }

        $now = Carbon::now('Europe/Berlin');
        $base = $person->taughtCourses(); // Relation

        if ($this->showAll) {
            $this->courses = $base
                ->where('planned_start_date', '>=', "2025-12-01")
                ->orderBy('planned_start_date', 'desc')
                ->get();
        } else {
            $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $weekEnd   = $now->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

            $active = (clone $base)
                ->where('planned_start_date', '<=', $now)
                ->where(function ($q) use ($now, $weekStart, $weekEnd) {
                    $q->where('planned_end_date', '>=', $now)
                      ->orWhereBetween('planned_end_date', [$weekStart, $weekEnd]);
                })
                ->orderBy('planned_start_date', 'desc')
                ->get();

            // 2) Zuletzt abgeschlossener Kurs
            $lastFinished = (clone $base)
                ->where('planned_end_date', '<', $now)
                ->orderBy('planned_end_date', 'desc')
                ->limit(1)
                ->get();

            // 3) Nächster Kurs
            $nextUpcoming = (clone $base)
                ->where('planned_start_date', '>', $now)
                ->orderBy('planned_start_date', 'asc')
                ->limit(1)
                ->get();

            $this->courses = $active
                ->concat($nextUpcoming)
                ->concat($lastFinished)
                ->unique('id')
                ->values();
        }
    }

    /**
     * New UVS assignments reach this list only through a fresh tutor program
     * (PersonApiUpdate -> CheckPersonsCourses). The job itself is unique for 15 minutes.
     */
    private function refreshStaleTutorPrograms(?User $user): void
    {
        if (! $user) {
            return;
        }

        $threshold = now()->subMinutes(self::TUTOR_PROGRAM_REFRESH_MINUTES);

        $user->persons()
            ->where('role', 'tutor')
            ->whereNotNull('person_id')
            ->get()
            ->filter(fn (Person $person) => ! $person->last_api_update || $person->last_api_update->lt($threshold))
            ->each(fn (Person $person) => $person->apiupdate());
    }

    public function render()
    {
        return view('livewire.tutor.courses.courses-list-preview', [
            'courses' => $this->courses,
        ]);
    }
}
