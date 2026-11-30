<?php

namespace App\Services\ApiUvs\CourseApiServices;

use App\Models\Course;
use App\Models\CourseDay;
use App\Models\User;
use App\Services\ApiUvs\ApiUvsService;
use App\Services\Courses\CourseLecturerAccess;
use App\Services\Courses\CourseLecturerEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CourseDayAttendanceSyncService
{
    protected const ENDPOINT_SYNC = '/api/course/courseday/syncattendancedata';
    protected const ENDPOINT_LOAD = '/api/course/courseday/loadattendancedata';

    public const STATE_DIRTY = 'dirty';
    public const STATE_DRAFT = 'draft';
    public const STATE_SYNCED = 'synced';
    public const STATE_REMOTE = 'remote';
    public const STATE_LOCAL = 'local';

    // Covers the pre-read, write and read-back, each with the API client's 20-second timeout.
    private const WRITE_LOCK_SECONDS = 120;

    public function __construct(protected ApiUvsService $api)
    {
    }

    public function saveAndSyncParticipant(CourseDay $day, int $participantId, array $patch): bool
    {
        $stored = $this->withLockedDay($day, function (CourseDay $current) use ($participantId, $patch) {
            abort_unless($current->course->participants()->whereKey($participantId)->exists(), 403);

            $previous = $current->attendance_data['participants'][$participantId] ?? null;
            $pending = $this->isPending($previous);
            $local = $current->course->type === 'coaching'
                || (($patch['state'] ?? null) === self::STATE_LOCAL
                    && ! $pending && empty($previous['src_api_id']));

            $data = array_intersect_key($patch, array_flip([
                'present', 'excused', 'late_minutes', 'left_early_minutes',
                'arrived_at', 'left_at', 'note', 'timestamps',
            ]));
            $data['state'] = $local ? self::STATE_LOCAL : self::STATE_DIRTY;
            $data['previous_confirmed'] = $local
                ? null
                : ($pending ? ($previous['previous_confirmed'] ?? null) : $previous);
            $current->setAttendance($participantId, $data);

            return [$current, $local];
        });

        if ($stored === null) {
            return false;
        }

        [$current, $local] = $stored;

        return $local || $this->syncToRemote($current, [$participantId]);
    }

    public function syncToRemote(CourseDay $day, ?array $onlyLocalPersonIds = null): bool
    {
        $day->loadMissing('course');
        if ($day->course?->type === 'coaching') {
            return true;
        }
        if (! $day->course?->termin_id || ! $day->date) {
            return false;
        }

        // The day-wide job and individual actions use the same UVS key, even across local courses.
        $key = 'uvs-attendance:'.hash('sha256', $day->course->termin_id.'|'.$day->date->toDateString());

        return Cache::lock($key, self::WRITE_LOCK_SECONDS)->get(function () use ($day, $onlyLocalPersonIds) {
            $current = $day->fresh('course');
            if (! $current || ! $this->sameTarget($day, $current)) {
                return false;
            }
            if (auth()->user()) {
                CourseLecturerEvidence::guardDay($current);
            }

            return $this->syncPendingRows($current, $onlyLocalPersonIds);
        });
    }

    private function syncPendingRows(CourseDay $day, ?array $onlyLocalPersonIds): bool
    {
        $stored = $day->attendance_data['participants'] ?? [];
        if ($onlyLocalPersonIds !== null) {
            $stored = array_intersect_key($stored, array_flip(array_map('intval', $onlyLocalPersonIds)));
        }
        $pending = array_filter($stored, fn ($row) => $this->isPending($row));
        if ($pending === []) {
            return true;
        }

        $contracts = $this->participantContracts($day);
        $institute = filter_var($day->course->institut_id, FILTER_VALIDATE_INT);
        if ($institute === false) {
            return false;
        }

        $course = $day->course;
        $hasPlan = CourseLecturerAccess::hasPlan($course);
        $assignment = $hasPlan ? CourseLecturerAccess::currentAssignment($course, $day->date) : null;
        $plans = [];
        foreach ($pending as $id => $row) {
            $contract = $contracts[$id] ?? null;
            if ($contract === null || ($hasPlan && ! $this->matchesAssignment($day, $row, $assignment))) {
                continue;
            }

            $attempt = $row['uvs_confirmation_pending'] ?? null;
            if ($attempt !== null && $attempt !== $this->attemptTarget($day, $contract)) {
                continue;
            }

            $change = $this->mapChange($day, $row, $contract, $institute);
            $plans[$id] = [
                'contract' => $contract,
                'change' => $change,
                'readFirst' => $attempt !== null || $change === null || $change['action'] === 'delete',
            ];
        }

        $requiresRead = array_filter($plans, static fn (array $plan) => $plan['readFirst']);
        $before = $requiresRead === []
            ? []
            : $this->readRows($day, array_column($requiresRead, 'contract'));
        $confirmed = [];
        $writes = [];
        foreach ($plans as $id => $plan) {
            $change = $plan['change'];
            if ($plan['readFirst']) {
                if ($before === null) {
                    continue;
                }
                $items = $before[$plan['contract']] ?? [];
                if (count($items) > 1 || ($items !== [] && (int) $items[0]['institut_id'] !== $institute)) {
                    continue;
                }

                if ($change === null || $change['action'] === 'delete') {
                    if ($items === []) {
                        $confirmed[$id] = null;
                        continue;
                    }
                    // A local row without a UVS UID cannot authorize a deletion.
                    if ($change === null || $this->uid($items[0]['uid']) !== $this->uid($pending[$id]['src_api_id'] ?? null)) {
                        continue;
                    }
                } else {
                    $expected = $this->uid($pending[$id]['src_api_id'] ?? null);
                    $found = $this->uid($items[0]['uid'] ?? null);
                    if ($expected !== null && $expected !== $found) {
                        continue;
                    }
                    if ($items !== []) {
                        if ($this->matchesChange($items[0], $change)) {
                            $confirmed[$id] = $found;
                            continue;
                        }
                        if ($expected === null) {
                            continue;
                        }
                    }
                }
            }
            $writes[$id] = $change;
        }

        $sent = $this->recordWriteAttempt($day, $writes, $pending, $contracts);
        if ($sent !== []) {
            $writes = array_intersect_key($writes, $sent);
            $pending = array_replace($pending, $sent);
            $confirmed += $this->sendChanges($day, $writes, $sent, $assignment);
        }

        $applied = $this->updateMatchingRows(
            $day,
            array_intersect_key($pending, $confirmed),
            $contracts,
            static function (array $row, int $id) use ($confirmed, $pending): array {
                $saved = $pending[$id];
                $saved['src_api_id'] = $confirmed[$id];
                $saved['state'] = $confirmed[$id] === null ? self::STATE_LOCAL : self::STATE_SYNCED;
                unset($saved['previous_confirmed'], $saved['uvs_confirmation_pending']);
                if ($row === $pending[$id]) {
                    return $saved;
                }

                // This request confirmed a prior value. Keep the newer intent and carry forward only its UVS baseline.
                $row['src_api_id'] = $saved['src_api_id'];
                $row['previous_confirmed'] = $saved;
                return $row;
            },
            true,
            true,
        );

        return count(array_filter($applied, fn (array $row) => ! $this->isPending($row))) === count($pending);
    }

    private function matchesAssignment(CourseDay $day, array $row, ?array $assignment): bool
    {
        if (! $assignment
            || ($row['lecturer_assignment_id'] ?? null) !== $assignment['assignment_id']
            || (int) ($row['lecturer_plan_revision'] ?? -1) !== (int) $day->course->lecturer_plan_revision) {
            return false;
        }

        $actor = User::find($row['updated_by'] ?? 0);

        return CourseLecturerAccess::canWriteDay($actor, $day->course, $day);
    }

    private function recordWriteAttempt(CourseDay $day, array $writes, array $pending, array $contracts): array
    {
        return $this->updateMatchingRows(
            $day,
            array_intersect_key($pending, $writes),
            $contracts,
            function (array $row, int $id) use ($day, $contracts): array {
                // Persist before HTTP so an interrupted request is checked before sending again.
                $row['uvs_confirmation_pending'] = $this->attemptTarget($day, $contracts[$id]);

                return $row;
            },
        );
    }

    private function sendChanges(CourseDay $day, array $writes, array $sent, ?array $assignment): array
    {
        $contracts = array_column($writes, 'teilnehmer_id');
        $payload = $this->payload($day, $contracts) + ['changes' => array_values($writes)];
        if ($day->course->klassen_id) {
            $payload['klassen_id'] = $day->course->klassen_id;
        }
        if ($assignment) {
            $payload['mitarbeiter_id'] = $assignment['mitarbeiter_id'] ?? null;
            $payload['lecturer_assignment_id'] = $assignment['assignment_id'];
            $payload['lecturer_plan_revision'] = (int) $day->course->lecturer_plan_revision;
        }

        $response = $this->api->request('POST', self::ENDPOINT_SYNC, $payload, []);
        $body = $this->responseBody($response, $day, $contracts);
        $results = $body['pushed']['results'] ?? null;
        if (! is_array($results) || ! array_is_list($results)) {
            Log::warning('Attendance write without valid UVS confirmation.', [
                'day_id' => $day->id,
                'status' => $response['status'] ?? null,
            ]);
            return [];
        }

        $confirmed = [];
        $verifyDeleted = [];
        foreach ($writes as $id => $change) {
            $matches = array_values(array_filter($results, static fn ($result) => is_array($result)
                && ($result['teilnehmer_id'] ?? null) === $change['teilnehmer_id']
                && ($result['date'] ?? null) === $change['date']));
            if (count($matches) !== 1) {
                continue;
            }

            $result = $matches[0];
            $action = $result['action'] ?? null;
            $uid = $this->uid($result['uid'] ?? null);
            if ($change['action'] === 'delete') {
                if ($action === 'noop_delete') {
                    $confirmed[$id] = null;
                } elseif ($action === 'deleted' && $uid !== null && $uid === $this->uid($sent[$id]['src_api_id'] ?? null)) {
                    $verifyDeleted[$id] = $change['teilnehmer_id'];
                }
            } elseif ($uid !== null && in_array($action, ['created', 'updated'], true)) {
                $confirmed[$id] = $uid;
            }
        }

        if ($verifyDeleted !== []) {
            $remaining = $this->readRows($day, array_values($verifyDeleted));
            if ($remaining !== null) {
                foreach ($verifyDeleted as $id => $contract) {
                    if (empty($remaining[$contract])) {
                        $confirmed[$id] = null;
                    }
                }
            }
        }

        return $confirmed;
    }

    public function loadFromRemote(CourseDay $day, ?array $onlyLocalPersonIds = null): bool
    {
        $day = $day->fresh('course');
        if (! $day || ! $day->course) {
            return false;
        }
        if (auth()->user() && ! CourseLecturerAccess::isSystemSync()) {
            CourseLecturerEvidence::guardDay($day);
        }
        if ($day->course->type === 'coaching') {
            return true;
        }
        if (! $day->course->termin_id || ! $day->date) {
            return false;
        }

        $contracts = $this->participantContracts($day);
        if ($onlyLocalPersonIds !== null) {
            $requested = array_unique(array_map('intval', $onlyLocalPersonIds));
            $contracts = array_intersect_key($contracts, array_flip($requested));
            if (count($contracts) !== count($requested)) {
                return false;
            }
        }
        if ($contracts === []) {
            return false;
        }

        $institute = filter_var($day->course->institut_id, FILTER_VALIDATE_INT);
        if ($institute === false) {
            return false;
        }
        $items = $this->readRows($day, array_values($contracts));
        if ($items === null) {
            return false;
        }

        $existing = $day->attendance_data['participants'] ?? [];
        $expected = [];
        $remote = [];
        $complete = true;
        foreach ($contracts as $id => $contract) {
            $row = $existing[$id] ?? null;
            if ($this->isPending($row)) {
                continue;
            }

            $entries = $items[$contract] ?? [];
            if (count($entries) > 1 || ($entries !== [] && (int) $entries[0]['institut_id'] !== $institute)) {
                $complete = false;
                continue;
            }
            if ($entries === [] && ($row['present'] ?? false) && empty($row['src_api_id'])) {
                continue;
            }

            $expected[$id] = $row;
            $remote[$id] = $entries === [] ? null : $this->fromRemote($day, $entries[0], $row);
        }

        $this->updateMatchingRows(
            $day, $expected, $contracts,
            static fn (?array $row, int $id) => $remote[$id],
            true,
        );

        return $complete;
    }

    private function updateMatchingRows(
        CourseDay $day,
        array $expected,
        array $contracts,
        callable $update,
        bool $synced = false,
        bool $preserveNewerIntent = false,
    ): array {
        if ($expected === []) {
            return [];
        }

        return $this->withLockedDay($day, function (CourseDay $current) use ($expected, $contracts, $update, $synced, $preserveNewerIntent) {
            $currentContracts = $this->participantContracts($current);
            $attendance = $current->attendance_data ?? CourseDay::makeDefaultAttendance($current);
            $applied = [];
            foreach ($expected as $id => $row) {
                if (($currentContracts[$id] ?? null) !== $contracts[$id]) {
                    continue;
                }

                $currentRow = $attendance['participants'][$id] ?? null;
                $attempt = $row['uvs_confirmation_pending'] ?? null;
                if ($currentRow !== $row && ! ($preserveNewerIntent && $attempt !== null
                    && $this->isPending($currentRow) && ($currentRow['uvs_confirmation_pending'] ?? null) === $attempt)) {
                    continue;
                }

                $applied[$id] = $update($currentRow, $id);
                if ($applied[$id] === null) {
                    unset($attendance['participants'][$id]);
                } else {
                    $attendance['participants'][$id] = $applied[$id];
                }
            }

            if ($applied !== []) {
                $current->attendance_data = $attendance;
                $current->attendance_updated_at = now();
                if ($synced) {
                    $current->attendance_last_synced_at = now();
                }
                CourseLecturerAccess::runAsSystem(fn () => $current->save());
            }

            return $applied;
        }) ?? [];
    }

    private function withLockedDay(CourseDay $day, callable $work): mixed
    {
        $day->loadMissing('course');

        return $day->getConnection()->transaction(function () use ($day, $work) {
            $course = Course::withoutEvents(fn () => $day->course()->lockForUpdate()->first());
            $current = $day->newQuery()->where('course_id', $day->course_id)->lockForUpdate()->find($day->getKey());
            if (! $course || ! $current) {
                return null;
            }
            $current->setRelation('course', $course);

            return $this->sameTarget($day, $current) ? $work($current) : null;
        });
    }

    private function sameTarget(CourseDay $old, CourseDay $current): bool
    {
        return (int) $old->course_id === (int) $current->course_id
            && $old->date?->toDateString() === $current->date?->toDateString()
            && $old->course?->type === $current->course?->type
            && (string) $old->course?->termin_id === (string) $current->course?->termin_id
            && (string) $old->course?->klassen_id === (string) $current->course?->klassen_id
            && (string) $old->course?->institut_id === (string) $current->course?->institut_id;
    }

    private function participantContracts(CourseDay $day): array
    {
        $participants = $day->course->participants()->get();
        $ids = $participants->pluck('enrollment.teilnehmer_id', 'id')
            ->map(static fn ($id) => trim((string) $id))->all();
        $counts = array_count_values($ids);
        $contracts = [];
        foreach ($participants as $person) {
            $contract = $ids[$person->id];
            $term = trim((string) $person->enrollment->termin_id);
            $class = trim((string) $person->enrollment->klassen_id);
            if ($contract === '' || $counts[$contract] !== 1
                || ($term !== '' && $term !== (string) $day->course->termin_id)
                || ($class !== '' && $class !== (string) $day->course->klassen_id)) {
                continue;
            }

            $contracts[(int) $person->id] = $contract;
        }

        return $contracts;
    }

    private function attemptTarget(CourseDay $day, string $contract): array
    {
        return [
            'termin_id' => (string) $day->course->termin_id,
            'date' => $day->date->toDateString(),
            'teilnehmer_id' => $contract,
        ];
    }

    private function payload(CourseDay $day, array $contracts): array
    {
        return [
            'termin_id' => (string) $day->course->termin_id,
            'date' => $day->date->toDateString(),
            'teilnehmer_ids' => array_values($contracts),
        ];
    }

    private function responseBody(array $response, CourseDay $day, array $contracts): ?array
    {
        $json = $response['data'] ?? null;
        $body = is_array($json) ? ($json['data'] ?? null) : null;
        $returnedIds = $body['teilnehmer_ids'] ?? null;
        if (($response['ok'] ?? false) !== true || ! is_array($json) || ($json['ok'] ?? false) !== true || ! is_array($body)
            || ($body['termin_id'] ?? null) !== (string) $day->course->termin_id
            || ! is_array($returnedIds) || ! array_is_list($returnedIds)
            || count($returnedIds) !== count($contracts)) {
            return null;
        }
        foreach ($contracts as $contract) {
            if (! in_array($contract, $returnedIds, true)) {
                return null;
            }
        }

        return $body;
    }

    private function readRows(CourseDay $day, array $contracts): ?array
    {
        $response = $this->api->request('POST', self::ENDPOINT_LOAD, $this->payload($day, $contracts), []);
        $body = $this->responseBody($response, $day, $contracts);
        $items = $body['pulled']['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items)) {
            return null;
        }

        $grouped = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! in_array($item['teilnehmer_id'] ?? null, $contracts, true)
                || ($item['termin_id'] ?? null) !== (string) $day->course->termin_id
                || ($item['fehl_datum_iso'] ?? null) !== $day->date->toDateString()
                || $this->uid($item['uid'] ?? null) === null
                || filter_var($item['institut_id'] ?? null, FILTER_VALIDATE_INT) === false) {
                return null;
            }
            $grouped[$item['teilnehmer_id']][] = $item;
        }

        return $grouped;
    }

    private function uid(mixed $value): ?int
    {
        $uid = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $uid === false ? null : $uid;
    }

    private function isPending(mixed $row): bool
    {
        return is_array($row) && in_array($row['state'] ?? null, [self::STATE_DIRTY, self::STATE_DRAFT], true);
    }

    private function matchesChange(array $item, array $change): bool
    {
        return (int) ($item['status'] ?? 0) === $change['status']
            && ($item['fehl_grund'] ?? null) === $change['fehl_grund']
            && ($item['fehl_bem'] ?? null) === $change['fehl_bem']
            && ($item['gekommen'] ?? null) === $change['gekommen']
            && ($item['gegangen'] ?? null) === $change['gegangen']
            && is_numeric($item['fehl_std'] ?? null)
            && abs((float) $item['fehl_std'] - $change['fehl_std']) < 0.01;
    }

    private function mapChange(CourseDay $day, array $row, string $contract, int $institute): ?array
    {
        [$start, $end, $minutes] = $this->computeCourseTimes($day);
        $present = array_key_exists('present', $row)
            ? (bool) $row['present']
            : (bool) ($this->normalizeRemoteTime($row['arrived_at'] ?? null)
                || $this->normalizeRemoteTime($row['left_at'] ?? null));
        $excused = (bool) ($row['excused'] ?? false);
        $late = (int) ($row['late_minutes'] ?? 0);
        $early = (int) ($row['left_early_minutes'] ?? 0);
        $fullyPresent = $present && ! $excused && $late === 0 && $early === 0;
        if ($fullyPresent && $this->uid($row['src_api_id'] ?? null) === null) {
            return null;
        }

        $tutor = $day->course->tutor;
        $tutorName = $tutor
            ? trim(($tutor->vorname ?? '').' '.($tutor->nachname ?? '')).' (Schulnetz)'
            : 'Baustein-Dozent (Schulnetz)';

        return $this->attemptTarget($day, $contract) + [
            'tn_fehltage_id' => $contract.'-'.$day->course->termin_id,
            'institut_id' => $institute,
            'fehl_grund' => $fullyPresent ? '' : $this->mapReasonCode($present, $excused, $late, $early),
            'fehl_bem' => $fullyPresent ? '' : $this->normalizeNote($row['note'] ?? null),
            'gekommen' => $present && ! $fullyPresent ? $this->resolveTimeForPush($row, 'arrived_at', 'in', $start) : '00:00',
            'gegangen' => $present && ! $fullyPresent ? $this->resolveTimeForPush($row, 'left_at', 'out', $end) : '00:00',
            'fehl_std' => $present ? ($minutes > 0 ? round(($late + $early) / 60, 2) : 0.0) : (float) ($day->std ?? 0),
            'status' => 1,
            'upd_user' => $tutorName,
            'action' => $fullyPresent ? 'delete' : 'update',
        ];
    }

    private function fromRemote(CourseDay $day, array $item, ?array $previous): array
    {
        [$start, $end, $minutes] = $this->computeCourseTimes($day);
        $arrived = $this->normalizeRemoteTime($item['gekommen'] ?? null);
        $left = $this->normalizeRemoteTime($item['gegangen'] ?? null);
        $arrivedAt = $this->parseTimeOnDay($day->date, $arrived);
        $leftAt = $this->parseTimeOnDay($day->date, $left);
        $reason = $this->reverseMapReasonCode((string) ($item['fehl_grund'] ?? ''));
        $hasTime = (bool) ($arrivedAt || $leftAt);
        $present = $hasTime || ($reason['present'] ?? ($minutes > 0
            && (float) ($item['fehl_std'] ?? 0) < ($minutes / 60 - 0.01)));
        $now = now()->toDateTimeString();
        $row = [
            'present' => $present,
            'excused' => $reason['excused'] ?? false,
            'note' => trim((string) ($item['fehl_bem'] ?? '')),
            'timestamps' => ['in' => null, 'out' => null],
            'arrived_at' => $arrived,
            'left_at' => $left,
            'src_api_id' => $this->uid($item['uid']),
            'state' => self::STATE_REMOTE,
            'created_at' => $previous['created_at'] ?? $now,
            'updated_at' => $now,
        ];
        $this->hydrateLateEarlyMinutes($row, $start, $end, $arrivedAt, $leftAt);

        return $row;
    }

    protected function hydrateLateEarlyMinutes(array &$row, ?Carbon $courseStart, ?Carbon $courseEnd, ?Carbon $gekommenCarbon, ?Carbon $gegangenCarbon): void
    {
        $lateMinutes      = (int) ($row['late_minutes'] ?? 0);
        $leftEarlyMinutes = (int) ($row['left_early_minutes'] ?? 0);

        if ($courseStart && $gekommenCarbon) {
            $diff        = $courseStart->diffInMinutes($gekommenCarbon, false);
            $lateMinutes = $diff > 0 ? $diff : 0;
        }

if ($courseEnd && $gegangenCarbon) {
    $leftEarlyMinutes = $gegangenCarbon->lt($courseEnd)
        ? $gegangenCarbon->diffInMinutes($courseEnd) // abs diff (standard)
        : 0;
}

        $row['late_minutes']       = $lateMinutes;
        $row['left_early_minutes'] = $leftEarlyMinutes;


    }

    protected function normalizeRemoteTime(mixed $value): ?string
    {
        $v = trim((string) ($value ?? ''));

        if ($v === '' || $v === '00:00' || $v === '00:00:00' || $v === '0:00') {
            return null;
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $v)) {
            return substr($v, 0, 5);
        }

        if (preg_match('/^\d{1,2}:\d{2}$/', $v)) {
            [$h, $m] = explode(':', $v, 2);
            return str_pad($h, 2, '0', STR_PAD_LEFT) . ':' . $m;
        }

        try {
            return Carbon::parse($v)->format('H:i');
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function mapReasonCode(bool $present, bool $excused, int $lateMinutes, int $leftEarlyMinutes): string
    {
        if (! $present) return $excused ? 'E' : 'UE';
        if ($lateMinutes > 0 || $leftEarlyMinutes > 0) return 'TA';
        return 'E';
    }

    protected function reverseMapReasonCode(string $fehlGrund): array
    {
        $code = strtoupper(trim($fehlGrund));

        return match ($code) {
            'E', 'K'  => ['present' => null,  'excused' => true],
            'UE', 'F' => ['present' => false, 'excused' => false],
            'TA', 'T' => ['present' => true,  'excused' => false],
            default   => ['present' => null,  'excused' => null],
        };
    }

    protected function normalizeNote(mixed $rawNote): string
    {
        if (is_array($rawNote)) {
            $note = implode(' | ', array_map(
                static fn ($v) => is_scalar($v) ? (string) $v : '',
                $rawNote
            ));
            return trim($note);
        }

        if (is_scalar($rawNote)) {
            return trim((string) $rawNote);
        }

        return '';
    }

protected function computeCourseTimes(CourseDay $day): array
{
    $courseStart  = null;
    $courseEnd    = null;
    $totalMinutes = 0;

    $totalHours = (float) ($day->std ?? 0.0);
    $date       = $day->date;

    if (! $date || $totalHours <= 0) {
        return [null, null, 0];
    }

    $totalMinutes = (int) round($totalHours * 60);
    $rawStart     = $day->start_time;

    try {
        // 1) Startzeit ermitteln (egal ob Carbon / datetime-string / "HH:MM")
        if ($rawStart instanceof Carbon) {
            $time = $rawStart->format('H:i');
        } elseif (is_string($rawStart) && trim($rawStart) !== '') {
            $startStr = trim($rawStart);

            // Wenn "HH:MM"
            if (preg_match('/^\d{1,2}:\d{2}$/', $startStr)) {
                $time = Carbon::parse($startStr)->format('H:i');
            } else {
                // Wenn datetime wie "2025-12-27 08:00:00" -> NUR Uhrzeit übernehmen
                $time = Carbon::parse($startStr)->format('H:i');
            }
        } else {
            $time = null;
        }

        if ($time) {
            // 2) ✅ Datum vom CourseDay erzwingen
            $courseStart = Carbon::parse($date->toDateString() . ' ' . $time);
            $courseEnd   = (clone $courseStart)->addMinutes($totalMinutes);
        }
    } catch (\Throwable $e) {
        $courseStart  = null;
        $courseEnd    = null;
        $totalMinutes = 0;
    }
    return [$courseStart, $courseEnd, $totalMinutes];
}


    protected function parseTimeOnDay(?Carbon $date, ?string $time): ?Carbon
    {
        if (! $date || ! $time) return null;

        $time = trim($time);
        if ($time === '' || $time === '00:00' || $time === '0:00') return null;

        try {
            return Carbon::parse($date->toDateString() . ' ' . $time);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function resolveTimeForPush(array $row, string $directKey, string $timestampKey, ?Carbon $fallback): string
    {
        if (! empty($row[$directKey]) && is_string($row[$directKey])) {
            return $this->normalizeTimeString($row[$directKey]);
        }

        $ts = $row['timestamps'][$timestampKey] ?? null;
        if (! empty($ts) && is_string($ts)) {
            try {
                return Carbon::parse($ts)->format('H:i');
            } catch (\Throwable $e) {
                // ignore
            }
        }

        return $fallback instanceof Carbon ? $fallback->format('H:i') : '00:00';
    }

    protected function normalizeTimeString(string $time): string
    {
        $time = trim($time);

        if (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $parts = explode(':', $time, 2);
            return str_pad($parts[0], 2, '0', STR_PAD_LEFT) . ':' . $parts[1];
        }

        try {
            return Carbon::parse($time)->format('H:i');
        } catch (\Throwable $e) {
            return '00:00';
        }
    }

    
}
