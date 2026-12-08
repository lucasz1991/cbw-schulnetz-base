<?php

namespace App\Jobs\ApiUpdates;

use App\Models\Course;
use App\Models\CourseDay;
use App\Models\CourseParticipantEnrollment as Enrollment;
use App\Models\Person;
use App\Models\User;
use App\Services\ApiUvs\ApiUvsService;
use App\Services\Helper\DateParser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CreateOrUpdateCourse implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var string UVS-Klassen-ID */
    public string $klassenId;

    public int $tries = 6;
    public $backoff = [60, 300, 900];

    /** A lost queue row must not block this course's import forever. */
    public int $uniqueFor = 3600;

    /** Cooldown: innerhalb dieses Fensters nicht erneut syncen */
    private const COOLDOWN_MINUTES = 20;

    public bool $withoutCooldown = false;

    public function __construct(string $klassenId, bool $withoutCooldown = false)
    {
        $this->klassenId = $klassenId;
        $this->withoutCooldown = $withoutCooldown;
        // $this->onQueue('api'); // optional
    }

    public function uniqueId(): string
    {
        return 'course-update:' . $this->klassenId
            . ($this->withoutCooldown ? ':without-cooldown' : '');
    }

    public function handle(): void
    {
        Cache::lock('course-update-execution:'.sha1($this->klassenId), 180)->block(15, function () {
            \App\Services\Courses\CourseLecturerAccess::runAsSystem(fn () => $this->syncCourse());
        });
    }

    private function syncCourse(): void
    {
        /** @var ApiUvsService $api */
        $api = app(ApiUvsService::class);

        // Zentrales Log-Array (wird am Ende in EINEM Log geschrieben)
        $log = [
            'klassen_id'         => $this->klassenId,
            'cooldown_minutes'   => self::COOLDOWN_MINUTES,
            'status'             => null,
            'messages'           => [],
            'course_id'          => null,
            'participants_count' => 0,
            'days_total'         => 0,
            'days_changed'       => 0,
            'without_cooldown'   => $this->withoutCooldown,
        ];

        // Helper zum finalen Loggen
        $writeLog = function (string $level = 'info') use (&$log) {
            $log['messages'] = array_values(array_unique($log['messages']));
            if (config('api_sync.debug_logs', false)) {
                Log::log($level, 'CreateOrUpdateCourse summary', $log);
            }
        };

        if (str_starts_with($this->klassenId, 'ec-') || empty($this->klassenId)) {
            $log['status'] = 'no_klassen_id';
            $log['messages'][] = 'Keine klassen_id übergeben.';
            $writeLog('warning');
            return;
        }

        // Synthetische Ferien-Kurse (SyncPersonFerienCourses) existieren nicht in
        // UVS — der 404-Pfad wuerde sie sonst soft-deleten.
        if (str_starts_with($this->klassenId, SyncPersonFerienCourses::KLASSEN_ID_PREFIX)) {
            $log['status'] = 'synthetic_ferien_course';
            $log['messages'][] = 'Synthetische Ferien-klassen_id, kein UVS-Sync.';
            $writeLog('info');
            return;
        }

        // COOLDOWN über Cache
        $cacheKey = "course-sync-cooldown:{$this->klassenId}";

        if ($this->withoutCooldown) {
            $log['messages'][] = 'Cooldown fuer manuellen Admin-Aufruf uebersprungen.';
        } else {
            // add() legt den Key nur an, wenn er noch nicht existiert.
            // Rückgabe false => Cooldown aktiv -> Job überspringen.
            if (!Cache::add($cacheKey, now()->toDateTimeString(), now()->addMinutes(self::COOLDOWN_MINUTES))) {
                $log['status'] = 'cooldown_active';
                $log['messages'][] = 'Abbruch: Cooldown aktiv, Kurs zuletzt vor kurzem synchronisiert.';
                $log['last_run_at'] = Cache::get($cacheKey);
                $writeLog('info');
                return;
            }

            $log['messages'][] = 'Cooldown gesetzt, Kurs wird synchronisiert.';
        }

        // ---------------------------------------------------------------------
        // 1) Daten holen (robust gegen unterschiedliche Response-Wrapper)
        // ---------------------------------------------------------------------
        $res = $api->getCourseByKlassenId($this->klassenId);

        if (($res['ok'] ?? false) !== true) {
            $httpStatus = $res['status'] ?? null;
            $log['status'] = 'api_error_kept_local';
            $log['http_status'] = $httpStatus;
            $log['messages'][] = 'UVS-Kursabfrage fehlgeschlagen; lokale Kursdaten bleiben unverändert.';
            if (! $this->withoutCooldown) {
                Cache::forget($cacheKey);
            }
            $writeLog('warning');

            throw new \RuntimeException(
                'UVS-Kursabfrage fehlgeschlagen (HTTP '.($httpStatus ?? 'unbekannt').').'
            );
        }

        // Erwartete Strukturen abdecken:
        $payloadOk = $res['ok'] ?? ($res['data']['ok'] ?? null);
        $payload   = $res['data']['data'] ?? $res['data'] ?? $res;

        if (!$payloadOk && !isset($payload['course'])) {
            $log['status'] = 'invalid_payload';
            $log['messages'][] = 'Keine/ungültige Daten vom UVS-API.';
            // Cooldown wieder freigeben, damit beim nächsten Versuch direkt neu geholt werden kann
            if (! $this->withoutCooldown) {
                Cache::forget($cacheKey);
            }
            $writeLog('warning');

            throw new \RuntimeException('UVS-Kursabfrage lieferte keine gueltigen Daten.');
        }

        $courseData       = $payload['course']       ?? null;
        $participantsData = $payload['participants'] ?? [];
        $teachersData     = $payload['teachers']     ?? [];
        $daysData         = $payload['days']         ?? [];
        $materialsData    = $payload['materials']    ?? [];

        if (!$courseData) {
            $log['status'] = 'missing_course_data';
            $log['messages'][] = "API-Response ohne 'course'-Daten.";
            if (! $this->withoutCooldown) {
                Cache::forget($cacheKey);
            }
            $writeLog('warning');

            throw new \RuntimeException("UVS-Kursabfrage lieferte keine 'course'-Daten.");
        }

        // ---------------------------------------------------------------------
        // 2) Primären Tutor anlegen/aktualisieren (falls vorhanden)
        // ---------------------------------------------------------------------
        $tutorPersonId = null;
        $primaryTutor  = $teachersData[0] ?? null;

        foreach ($teachersData as $tp) {
            if (!is_array($tp) || empty($tp['person_id'])) continue;
            $log['messages'][] = "PrimaryTutor vorhanden (person_id={$tp['person_id']}).";

            // Robust: UVS-Rohwerte niemals direkt via Carbon::parse() parsen
            $parseDate     = fn($v) => DateParser::date($v);
            $parseDateTime = fn($v) => DateParser::dateTime($v);

            // Person anhand person_id upserten (jede UVS-Person -> eigener Datensatz)
            $tutorPerson = Person::withTrashed()->firstOrNew([
                'person_id' => $tp['person_id'],
            ]);

            if ($tutorPerson->exists && $tutorPerson->trashed()) {
                $tutorPerson->restore();
                $log['messages'][] = "Tutor-Person {$tp['person_id']} wurde wiederhergestellt.";
            }

            $tutorPerson->fill([
                'institut_id'     => $tp['institut_id']   ?? null,
                'person_nr'       => $tp['person_nr']     ?? null,
                'role'            => 'tutor',
                'status'          => $tp['status']        ?? null,
                'upd_date'        => $parseDateTime($tp['upd_date'] ?? null),
                'nachname'        => $tp['nachname']      ?? null,
                'vorname'         => $tp['vorname']       ?? null,
                'geschlecht'      => $tp['geschlecht']    ?? null,
                'titel_kennz'     => $tp['titel_kennz']   ?? null,
                'nationalitaet'   => $tp['nationalitaet'] ?? null,
                'familien_stand'  => $tp['familien_stand'] ?? null,
                'geburt_datum'    => $parseDate($tp['geburt_datum'] ?? null),
                'geburt_name'     => $tp['geburt_name']   ?? null,
                'geburt_land'     => $tp['geburt_land']   ?? null,
                'geburt_ort'      => $tp['geburt_ort']    ?? null,
                'lkz'             => $tp['lkz']           ?? null,
                'plz'             => $tp['plz']           ?? null,
                'ort'             => $tp['ort']           ?? null,
                'strasse'         => $tp['strasse']       ?? null,
                'adresszusatz1'   => $tp['adresszusatz1'] ?? null,
                'adresszusatz2'   => $tp['adresszusatz2'] ?? null,
                'telefon1'        => $tp['telefon1']      ?? null,
                'telefon2'        => $tp['telefon2']      ?? null,
                'email_priv'      => $tp['email_priv']    ?? null,
                'email_cbw'       => $tp['email_cbw']     ?? null,
                'personal_nr'     => $tp['personal_nr']   ?? null,
                'angestellt_von'  => $parseDateTime($tp['angestellt_von'] ?? null),
                'angestellt_bis'  => $parseDateTime($tp['angestellt_bis'] ?? null),
                'last_api_update' => now(),
            ]);
            $tutorPerson->save();

            // Falls der Dozent bereits ein User-Konto (Register-Flow) besitzt:
            if (empty($tutorPerson->user_id) && !empty($tp['email_priv'])
                && ! isset(\App\Services\ApiUvs\VerifiedTutorLinks::configured()[$tp['person_id']])) {
                $user = User::where('email', $tp['email_priv'])->first();
                if ($user) {
                    if (Person::query()->whereKey($tutorPerson->id)->whereNull('user_id')->update(['user_id' => $user->id])) {
                        $user->syncPortalRoleFromPersons();
                        $log['messages'][] = "Tutor-Person {$tutorPerson->person_id} mit User #{$user->id} verknüpft.";
                    }
                } else {
                    $log['messages'][] = "Kein User mit E-Mail {$tp['email_priv']} gefunden, keine Verknüpfung.";
                }
            }

            if (($primaryTutor['person_id'] ?? null) === $tp['person_id']) $tutorPersonId = $tutorPerson->id;
        }
        if (!$primaryTutor) {
            $log['messages'][] = 'Kein primaryTutor im teachersData gefunden.';
        }

        // ---------------------------------------------------------------------
        // 3) Kurs anlegen/aktualisieren
        // ---------------------------------------------------------------------
        $course = Course::withTrashed()->firstOrNew([
            'klassen_id' => $this->klassenId,
        ]);

        $restoreSummary = $course->restoreFromApiPayload($participantsData ?? [], $daysData ?? []);

        if ($restoreSummary['course_restored']) {
            $log['messages'][] = "Softdeleted Course {$course->id} wurde wiederhergestellt.";
        }
        if ($restoreSummary['persons_restored'] > 0) {
            $log['messages'][] = "Teilnehmer-Personen wiederhergestellt: {$restoreSummary['persons_restored']}.";
        }
        if ($restoreSummary['enrollments_restored'] > 0) {
            $log['messages'][] = "Enrollments wiederhergestellt: {$restoreSummary['enrollments_restored']}.";
        }
        if ($restoreSummary['days_restored'] > 0) {
            $log['messages'][] = "Kurstage wiederhergestellt: {$restoreSummary['days_restored']}.";
        }

        $course->fill([
            'termin_id'               => $courseData['termin_id']      ?? null,
            'institut_id'             => $courseData['institut_id_ks'] ?? null,
            'vtz'                     => $courseData['vtz_kennz_ks']   ?? null,
            'room'                    => $courseData['unterr_raum']    ?? null,
            'title'                   => $courseData['bezeichnung']    ?? ('Kurs ' . $this->klassenId),
            'description'             => $courseData['bemerkung']      ?? null,
            'educational_materials'   => $materialsData                ?? [],
            'planned_start_date'      => DateParser::date($courseData['beginn'] ?? null),
            'planned_end_date'        => DateParser::date($courseData['ende']   ?? null),
            'type'                    => 'basic',
            'settings'                => $course->settings ?? [],
            'source_snapshot'         => $payload, // gesamte Payload speichern
            'source_last_upd'         => now(),
            'sync_status'             => 1, // 1 = erfolgreich synchronisiert (UVS-Daten aktuell)
            'is_active'               => true,
            'primary_tutor_person_id' => \App\Services\Courses\CourseLecturerAccess::hasPlan($course)
                ? $course->getRawOriginal('primary_tutor_person_id') : $tutorPersonId,
            'last_synced_at'          => now(),
        ]);

        $course->save();

        \App\Services\Courses\LecturerPlanProjector::apply($course, $payload['lecturer_plan'] ?? null);

        $log['course_id']  = $course->id;
        $log['messages'][] = "Kurs upserted (id={$course->id}).";

        // ---------------------------------------------------------------------
        // 4) Participants gesammelt verarbeiten (ohne Einzel-Jobs)
        // ---------------------------------------------------------------------
        $participantsCount = 0;

        foreach (($participantsData ?? []) as $pRow) {
            $participantsCount++;
            $this->upsertParticipantEnrollment(
                course: $course,
                participantRow: $pRow,
                courseMeta: [
                    'termin_id'        => $courseData['termin_id']    ?? null,
                    'vtz'              => $courseData['vtz_kennz_ks']  ?? null,
                    'kurzbez_ba'       => $courseData['kurzbez']       ?? ($courseData['kurzbez_ba'] ?? null),
                    'baustein_id'      => $courseData['baustein_id']   ?? null,
                ]
            );
        }

        $log['participants_count'] = $participantsCount;
        $log['messages'][] = "Teilnehmer gesammelt upserted: {$participantsCount}.";

        $this->cleanupRemovedEnrollments($course, $participantsData ?? []);

        // ---------------------------------------------------------------------
        // 5) Kurstage synchronisieren (zusammenfassendes Logging)
        // ---------------------------------------------------------------------
        $daysTotal   = 0;
        $daysChanged = 0;

        if (!empty($daysData)) {
            foreach ($daysData as $d) {
                $daysTotal++;

                // Erwartete Felder vom API-Endpoint:
                // 'datum' (YYYY-MM-DD), 'unterr_beginn' (HH:MM), 'unterr_ende' (HH:MM), 'std' (z.B. "6.00"), 'art' (z.B. "U"/"P"/"F")
                $rawDate = $d['datum'] ?? null;
                if (!$rawDate) {
                    continue;
                }

                $stdVal = $d['std'] ?? null;
                if ($stdVal !== null && (float)$stdVal == 0.0) {
                    // Sicherung, falls API-Filter mal fehlt
                    continue;
                }

                // Robust: niemals Carbon::parse auf UVS-Rohwert
                $date = DateParser::date($rawDate);
                if (!$date) {
                    continue;
                }

                $startNorm = $this->normalizeTime($d['unterr_beginn'] ?? null);
                $endNorm   = $this->normalizeTime($d['unterr_ende']   ?? null);
                $startDT   = $this->carbonFromDateAndTime($date, $startNorm);
                $endDT     = $this->carbonFromDateAndTime($date, $endNorm);

                $type  = $d['art'] ?? null; // 'U','P','F',...
                $topic = match (strtoupper((string)$type)) {
                    'U' => 'Unterricht',
                    'P' => 'Prüfung',
                    'F' => 'Feiertag',
                    default => null,
                };

                $day = CourseDay::withTrashed()->firstOrNew([
                    'course_id' => $course->id,
                    'date'      => $date,
                ]);

                if ($day->exists && $day->trashed()) {
                    $day->restore();
                }

                $dirty = false;

                if ($startDT && (!$day->start_time || !$day->start_time->equalTo($startDT))) {
                    $day->start_time = $startDT;
                    $dirty = true;
                }

                if ($endDT && (!$day->end_time || !$day->end_time->equalTo($endDT))) {
                    $day->end_time = $endDT;
                    $dirty = true;
                }

                if ($stdVal !== null && (string)$day->std !== (string)$stdVal) {
                    $day->std = $stdVal;
                    $dirty = true;
                }

                if ($type !== null && $day->type !== $type) {
                    $day->type = $type;
                    $dirty = true;
                }

                if ($topic !== null && $day->topic !== $topic) {
                    $day->topic = $topic;
                    $dirty = true;
                }

                if (!$day->exists || $dirty) {
                    $day->save();
                    $daysChanged++;
                }
            }
        }

        $log['days_total']   = $daysTotal;
        $log['days_changed'] = $daysChanged;
        $log['messages'][]   = "Kurstage verarbeitet: total={$daysTotal}, geändert/neu={$daysChanged}.";

        $this->dispatchRelatedCourseSyncs($course, $log);

        // Fertig
        $log['status'] = 'ok';
        $writeLog('info');
    }

    private function dispatchRelatedCourseSyncs(Course $course, array &$log): void
    {
        if (! $course->id) {
            return;
        }

        $plannedEnd = $course->planned_end_date?->copy()->endOfDay();
        if ($plannedEnd && now('Europe/Berlin')->gt($plannedEnd)) {
            try {
                $course->queueLoadResultsFromUvs();
                $log['messages'][] = 'Pruefungsergebnisse-Load wurde fuer abgeschlossenen Kurs in die Queue gestellt.';
            } catch (\Throwable $e) {
                Log::error("CreateOrUpdateCourse: Results-Load Dispatch fehlgeschlagen (course_id={$course->id}). " . $e->getMessage());
                $log['messages'][] = 'Pruefungsergebnisse-Load konnte nicht in die Queue gestellt werden.';
            }
            return;
        }

        $log['messages'][] = 'Pruefungsergebnisse-Load uebersprungen, da der Kurs noch nicht abgeschlossen ist.';
    }

    private function normalizeTime(?string $t): ?string
    {
        if ($t === null) return null;

        $t = trim((string)$t);
        if ($t === '') return null;

        // .,; -> :
        $t = str_replace([',', '.', ';'], ':', $t);
        // Leerzeichen raus
        $t = preg_replace('/\s+/', '', $t);

        $h = null;
        $m = null;

        // 1) "HHMM" -> HH:MM   (z.B. 800, 930)
        if (preg_match('/^(\d{1,2})(\d{2})$/', $t, $mch)) {
            $h = (int)$mch[1];
            $m = (int)$mch[2];
        }
        // 2) "H:M" oder "HH:MM"
        elseif (preg_match('/^(\d{1,2}):(\d{1,2})$/', $t, $mch)) {
            $h = (int)$mch[1];
            $mStr = $mch[2];
            $m = strlen($mStr) === 1 ? (int)('0' . $mStr) : (int)$mStr;
        }
        // 3) "H" oder "HH" -> HH:00
        elseif (preg_match('/^(\d{1,2})$/', $t, $mch)) {
            $h = (int)$mch[1];
            $m = 0;
        } else {
            return null;
        }

        if ($h < 0 || $h > 23) return null;
        if ($m < 0) $m = 0;
        if ($m > 59) $m = 59;

        return sprintf('%02d:%02d', $h, $m);
    }

    /**
     * Sichere Carbon-Erzeugung aus Datum (Y-m-d) + Uhrzeit (HH:MM)
     * Log bleibt bewusst erhalten (Diagnose)
     */
    private function carbonFromDateAndTime(?string $date, ?string $hhmm): ?\Carbon\Carbon
    {
        $date = trim((string)$date);
        $hhmm = trim((string)$hhmm);

        if ($date === '' || $hhmm === '') return null;

        // Schutz gegen Platzhalter / Müll
        if ($date === '/' || $date === '//' || $date === '0' || $hhmm === '0') {
            return null;
        }

        // Erwartete Formate hart validieren
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        if (!preg_match('/^\d{1,2}:\d{2}$/', $hhmm)) {
            return null;
        }

        try {
            return \Carbon\Carbon::createFromFormat('Y-m-d H:i', "{$date} {$hhmm}");
        } catch (Throwable $e) {
            Log::warning('CreateOrUpdateCourse: time parse failed', [
                'date' => $date,
                'time' => $hhmm,
                'err'  => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function upsertParticipantEnrollment(Course $course, array $participantRow, array $courseMeta = []): void
    {
        $uvsPid = $participantRow['person_id'] ?? null;
        if (! $uvsPid) {
            Log::warning("Enrollment: fehlende person_id (course_id={$course->id}, klassen_id={$this->klassenId})");
            return;
        }

        $tp = $participantRow;
        $parseDate = fn($v) => DateParser::date($v);
        $parseDateTime = fn($v) => DateParser::dateTime($v);

        $person = Person::withTrashed()->firstOrNew([
            'person_id' => $tp['person_id'],
        ]);

        if ($person->exists && $person->trashed()) {
            $person->restore();
        }

        $person->fill([
            'institut_id'       => $tp['institut_id']   ?? null,
            'person_nr'         => $tp['person_nr']     ?? null,
            'role'              => 'guest',
            'status'            => $tp['status']        ?? null,
            'upd_date'          => $parseDateTime($tp['upd_date'] ?? null),
            'nachname'          => $tp['nachname']      ?? null,
            'vorname'           => $tp['vorname']       ?? null,
            'geschlecht'        => $tp['geschlecht']    ?? null,
            'titel_kennz'       => $tp['titel_kennz']   ?? null,
            'nationalitaet'     => $tp['nationalitaet'] ?? null,
            'familien_stand'    => $tp['familien_stand']?? null,
            'geburt_datum'      => $parseDate($tp['geburt_datum'] ?? null),
            'geburt_name'       => $tp['geburt_name']   ?? null,
            'geburt_land'       => $tp['geburt_land']   ?? null,
            'geburt_ort'        => $tp['geburt_ort']    ?? null,
            'lkz'               => $tp['lkz']           ?? null,
            'plz'               => $tp['plz']           ?? null,
            'ort'               => $tp['ort']           ?? null,
            'strasse'           => $tp['strasse']       ?? null,
            'adresszusatz1'     => $tp['adresszusatz1'] ?? null,
            'adresszusatz2'     => $tp['adresszusatz2'] ?? null,
            'telefon1'          => $tp['telefon1']      ?? null,
            'telefon2'          => $tp['telefon2']      ?? null,
            'email_priv'        => $tp['email_priv']    ?? null,
            'email_cbw'         => $tp['email_cbw']     ?? null,
            'personal_nr'       => $tp['personal_nr']   ?? null,
            'angestellt_von'    => $parseDateTime($tp['angestellt_von'] ?? null),
            'angestellt_bis'    => $parseDateTime($tp['angestellt_bis'] ?? null),
            'last_api_update'   => now(),
        ]);
        $person->save();

        $enrollment = Enrollment::withTrashed()->firstOrNew([
            'course_id' => $course->id,
            'person_id' => $person->id,
        ]);

        if ($enrollment->trashed()) {
            $enrollment->restore();
        }

        $enrollment->fill([
            'course_id'      => $course->id,
            'person_id'      => $person->id,

            'teilnehmer_id'  => $participantRow['teilnehmer_id']  ?? $enrollment->teilnehmer_id,
            'tn_baustein_id' => $participantRow['tn_baustein_id'] ?? $enrollment->tn_baustein_id,
            'baustein_id'    => $courseMeta['baustein_id']        ?? $enrollment->baustein_id,

            'klassen_id'     => $this->klassenId,
            'termin_id'      => $courseMeta['termin_id']          ?? $enrollment->termin_id,
            'vtz'            => $courseMeta['vtz']                ?? $enrollment->vtz,
            'kurzbez_ba'     => $courseMeta['kurzbez_ba']         ?? ($courseMeta['kurzbez'] ?? $enrollment->kurzbez_ba),

            'source_snapshot'=> $participantRow,
            'source_last_upd'=> now(),
            'last_synced_at' => now(),
        ]);

        $enrollment->save();
    }

    private function cleanupRemovedEnrollments(Course $course, array $participantsData): void
    {
        $lock = Cache::lock("cleanup:enrollments:{$this->klassenId}", 20);
        if (! $lock->get()) {
            return;
        }

        try {
            $remoteUvIds = collect($participantsData)
                ->pluck('person_id')
                ->filter()
                ->unique()
                ->values();

            $active = Enrollment::where('course_id', $course->id)
                ->whereNull('deleted_at')
                ->get(['id', 'person_id']);

            $mapLocalToUv = Person::whereIn('id', $active->pluck('person_id'))
                ->pluck('person_id', 'id');

            $toSoftDelete = $active->filter(function ($enr) use ($remoteUvIds, $mapLocalToUv) {
                $uvsPid = $mapLocalToUv[$enr->person_id] ?? null;
                return $uvsPid && ! $remoteUvIds->contains($uvsPid);
            });

            if ($toSoftDelete->isNotEmpty()) {
                $toSoftDelete->each->delete();
                Log::info("Enrollment-Cleanup: SoftDeleted {$toSoftDelete->count()} (course_id={$course->id}, klassen_id={$this->klassenId}).");
            }
        } catch (\Throwable $e) {
            Log::error("Enrollment-Cleanup Fehler (klassen_id={$this->klassenId}): " . $e->getMessage());
        } finally {
            optional($lock)->release();
        }
    }
}
