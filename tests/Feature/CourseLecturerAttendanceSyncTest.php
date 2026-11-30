<?php

namespace Tests\Feature;

use App\Livewire\Tutor\Courses\ParticipantsTable;
use App\Models\{Course, CourseDay, User};
use App\Services\ApiUvs\ApiUvsService;
use App\Services\ApiUvs\CourseApiServices\CourseDayAttendanceSyncService;
use App\Services\Courses\{CourseLecturerAccess as Access, LecturerPlanProjector};
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Bus, DB, Http, Mail, Queue, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CourseLecturerAttendanceSyncTest extends TestCase
{
    public function createApplication(): \Illuminate\Foundation\Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
            $app['config']->set(['database.default'=>'sqlite',
                'database.connections.sqlite'=>['driver'=>'sqlite','database'=>':memory:','url'=>null,'prefix'=>''],
                'cache.default'=>'array','queue.default'=>'sync','mail.default'=>'array','session.driver'=>'array','activitylog.dispatch_enabled'=>false]);
        });
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp(); DB::purge('sqlite'); Bus::fake(); Queue::fake(); Mail::fake(); Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-06 10:00','Europe/Berlin'));
        Schema::create('users',function (Blueprint $t) { $t->id();$t->string('name')->nullable();$t->string('email')->nullable();$t->string('password')->nullable();$t->timestamps(); });
        Schema::create('persons',function (Blueprint $t) {
            $t->id();$t->integer('user_id')->nullable();$t->integer('institut_id')->default(1);
            foreach (['person_id','teilnehmer_id','vorname','nachname'] as $field) { $t->string($field)->nullable(); }
            $t->timestamps();$t->softDeletes();
        });
        (require database_path('migrations/2025_09_10_152938_create_courses_table.php'))->up();
        Schema::create('course_days',function (Blueprint $t) {
            $t->id();$t->integer('course_id');$t->date('date');$t->time('start_time')->nullable();$t->time('end_time')->nullable();$t->decimal('std')->default(8);
            $t->json('day_sessions')->nullable();$t->json('attendance_data')->nullable();$t->dateTime('attendance_updated_at')->nullable();$t->dateTime('attendance_last_synced_at')->nullable();
            $t->timestamps();$t->softDeletes();
        });
        Schema::create('course_participant_enrollments',function (Blueprint $t) {
            $t->id();$t->integer('course_id');$t->integer('person_id');$t->boolean('is_active')->default(true);$t->softDeletes();
            foreach (['teilnehmer_id','tn_baustein_id','baustein_id','klassen_id','termin_id','vtz','kurzbez_ba','status','results','notes','source_snapshot','source_last_upd','last_synced_at'] as $field) { $t->text($field)->nullable(); }
        });
        (require database_path('migrations/2026_11_06_120000_add_lecturer_plan_to_courses.php'))->up();
        DB::table('users')->insert([['id'=>1,'name'=>'Alt'],['id'=>2,'name'=>'Neu']]);
        DB::table('persons')->insert([
            ['id'=>11,'user_id'=>1,'person_id'=>'UVS-A','teilnehmer_id'=>null,'vorname'=>'Alte','nachname'=>'Lehrkraft'],
            ['id'=>22,'user_id'=>2,'person_id'=>'UVS-B','teilnehmer_id'=>null,'vorname'=>'Neue','nachname'=>'Lehrkraft'],
            ['id'=>33,'user_id'=>null,'person_id'=>'UVS-T1','teilnehmer_id'=>'TN-33','vorname'=>'Test','nachname'=>'Eins'],
            ['id'=>44,'user_id'=>null,'person_id'=>'UVS-T2','teilnehmer_id'=>'TN-44','vorname'=>'Test','nachname'=>'Zwei'],
        ]);
    }

    protected function tearDown(): void { $this->travelBack();parent::tearDown(); }

    private function day(string $date='2026-11-06'): CourseDay
    {
        $course=Course::withoutEvents(fn()=>Course::create(['title'=>'DLO1','klassen_id'=>'BMFK','termin_id'=>'T-1','institut_id'=>1,
            'planned_start_date'=>'2026-10-19','planned_end_date'=>'2026-11-08','primary_tutor_person_id'=>11]));
        LecturerPlanProjector::apply($course,['version'=>1,'revision'=>2,'status'=>'ready','completion_at'=>'2026-11-06T16:00:00+01:00','closing_assignment_id'=>'B',
            'assignments'=>[
                ['assignment_id'=>'A','person_id'=>'UVS-A','mitarbeiter_id'=>'MA-A','contract_id'=>'101','legacy_assignment_uid'=>'101','starts_on'=>'2026-10-19','ends_on'=>'2026-11-04'],
                ['assignment_id'=>'B','person_id'=>'UVS-B','mitarbeiter_id'=>'MA-B','contract_id'=>'202','legacy_assignment_uid'=>'202','starts_on'=>'2026-11-05','ends_on'=>'2026-11-08'],
            ]]);
        foreach ([33,44] as $id) {
            DB::table('course_participant_enrollments')->insert([
                'course_id' => $course->id,
                'person_id' => $id,
                'teilnehmer_id' => 'TN-'.$id,
                'klassen_id' => $course->klassen_id,
                'termin_id' => $course->termin_id,
            ]);
        }
        return CourseDay::withoutEvents(fn()=>CourseDay::create(['course_id'=>$course->id,'date'=>$date,'start_time'=>'08:00','end_time'=>'16:00','std'=>8,
            'attendance_data'=>['participants'=>[]]]));
    }

    public function test_saved_actor_assignment_and_revision_are_sent_by_the_actual_sync_service(): void
    {
        $day=$this->day();$this->actingAs(User::find(2));
        DB::table('persons')->where('id', 33)->update(['teilnehmer_id' => 'TN-PROFIL', 'institut_id' => 9]);
        $day->setAttendance(33,['present'=>false,'excused'=>true,'state'=>'dirty']);
        $saved=$day->fresh()->attendance_data['participants'][33];
        $this->assertSame(2,$saved['updated_by']);$this->assertSame('B',$saved['lecturer_assignment_id']);$this->assertSame(2,$saved['lecturer_plan_revision']);
        $api=\Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with('POST','/api/course/courseday/syncattendancedata',\Mockery::on(function ($payload) {
            $this->assertSame('BMFK',$payload['klassen_id']);$this->assertSame('MA-B',$payload['mitarbeiter_id']);
            $this->assertSame('B',$payload['lecturer_assignment_id']);$this->assertSame(2,$payload['lecturer_plan_revision']);
            $this->assertSame('2026-11-06',$payload['date']);$this->assertSame('TN-33',$payload['changes'][0]['teilnehmer_id']);
            $this->assertSame(1, $payload['changes'][0]['institut_id']);
            $this->assertContains('TN-33', $payload['teilnehmer_ids']);
            $this->assertNotContains('TN-PROFIL', $payload['teilnehmer_ids']);
            return true;
        }),[])->andReturnUsing(fn ($method, $path, $payload) => $this->apiResponse(
            results: [$this->acknowledgement('created')], participantIds: $payload['teilnehmer_ids'],
        ));
        $this->assertTrue((new CourseDayAttendanceSyncService($api))->syncToRemote($day->fresh()));
        $this->assertSame('synced',$day->fresh()->attendance_data['participants'][33]['state']);
        $this->assertFalse(Access::isSystemSync());
    }

    public function test_stale_revision_and_former_actor_are_rejected_before_any_api_request(): void
    {
        $day=$this->day();$api=\Mockery::mock(ApiUvsService::class);$api->shouldReceive('request')->never();
        $invalid=[['updated_by'=>2,'lecturer_assignment_id'=>'B','lecturer_plan_revision'=>1],
            ['updated_by'=>1,'lecturer_assignment_id'=>'B','lecturer_plan_revision'=>2],
            ['updated_by'=>2,'lecturer_assignment_id'=>'A','lecturer_plan_revision'=>2]];
        foreach ($invalid as $claims) {
            DB::table('course_days')->where('id',$day->id)->update(['attendance_data'=>json_encode(['participants'=>[33=>array_merge(['present'=>false,'state'=>'dirty'],$claims)]])]);
            $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day->fresh()));
            $this->assertSame('dirty',$day->fresh()->attendance_data['participants'][33]['state']);
        }
    }

    public function test_former_lecturer_cannot_push_an_old_queued_change_on_his_own_former_day(): void
    {
        $day=$this->day('2026-11-04');
        DB::table('course_days')->where('id',$day->id)->update(['attendance_data'=>json_encode(['participants'=>[33=>[
            'present'=>false,'state'=>'dirty','updated_by'=>1,'lecturer_assignment_id'=>'A','lecturer_plan_revision'=>2]]])]);
        $api=\Mockery::mock(ApiUvsService::class);$api->shouldReceive('request')->never();
        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day->fresh()));
    }

    public function test_historical_pull_uses_system_scope_and_does_not_grant_teacher_write_rights(): void
    {
        $day=$this->day('2026-11-04');$this->actingAs(User::find(2));
        $this->assertFalse(Access::canWriteDay(User::find(2),$day->course,$day));
        $api=\Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with('POST','/api/course/courseday/loadattendancedata',\Mockery::on(fn($p)=>$p['date']==='2026-11-04'&&!isset($p['changes'])),[])
            ->andReturn($this->apiResponse(items: [$this->remoteAbsence(99, [
                'fehl_datum_iso' => '2026-11-04',
                'fehl_grund' => 'K',
                'fehl_bem' => 'UVS-Nachweis',
            ])], participantIds: ['TN-33', 'TN-44']));
        $this->assertTrue(Access::runAsSystem(fn()=>(new CourseDayAttendanceSyncService($api))->loadFromRemote($day)));
        $row=$day->fresh()->attendance_data['participants'][33];
        $this->assertSame('remote',$row['state']);$this->assertSame('UVS-Nachweis',$row['note']);$this->assertSame(99,$row['src_api_id']);
        $this->assertFalse(Access::isSystemSync());$this->assertArrayNotHasKey('updated_by',$row);
    }

    public function test_unchanged_remote_absence_does_not_block_a_different_new_lecturer_edit(): void
    {
        $day=$this->day();
        DB::table('course_days')->where('id',$day->id)->update(['attendance_data'=>json_encode(['participants'=>[44=>['present'=>false,'state'=>'remote','src_api_id'=>55,'note'=>'Unverändert']]])]);
        $day=$day->fresh();$this->actingAs(User::find(2));$day->setAttendance(33,['present'=>false,'state'=>'dirty']);
        $api=\Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with('POST','/api/course/courseday/syncattendancedata',\Mockery::on(function($p){
            $this->assertSame(['TN-33'],array_column($p['changes'],'teilnehmer_id'));return true;
        }),[])->andReturnUsing(fn ($method, $path, $payload) => $this->apiResponse(
            results: [$this->acknowledgement('created')], participantIds: $payload['teilnehmer_ids'],
        ));
        $this->assertTrue((new CourseDayAttendanceSyncService($api))->syncToRemote($day->fresh()));
        $this->assertSame('remote',$day->fresh()->attendance_data['participants'][44]['state']);
    }

    public function test_direct_authenticated_historical_pull_is_blocked_before_remote_request(): void
    {
        $day=$this->day('2026-11-04');$this->actingAs(User::find(2));
        $api=\Mockery::mock(ApiUvsService::class);$api->shouldReceive('request')->never();
        try {
            (new CourseDayAttendanceSyncService($api))->loadFromRemote($day);
            $this->fail('Historical pull outside the explicit system context was accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403,$e->getStatusCode());
        }
        $this->assertFalse(Access::isSystemSync());
        $this->assertSame([], $day->fresh()->attendance_data['participants']);
    }

    public function test_single_writer_keeps_the_new_value_and_another_pending_change(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        Access::runAsSystem(fn () => $day->setAttendance(33, [
            'present' => false, 'excused' => true, 'src_api_id' => 501, 'state' => 'remote',
        ]));
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update'), [],
        )->andReturnUsing(function () use ($day) {
            $day->fresh()->setAttendance(44, ['present' => false, 'state' => 'dirty', 'note' => 'Noch offen']);

            return $this->apiResponse(
                items: [$this->remoteAbsence(501, ['fehl_grund' => 'K'])],
                results: [$this->acknowledgement('updated')],
            );
        });

        $this->assertTrue((new CourseDayAttendanceSyncService($api))->saveAndSyncParticipant(
            $day, 33, ['present' => false, 'excused' => false],
        ));
        $rows = $day->fresh()->attendance_data['participants'];
        $this->assertFalse($rows[33]['excused']);
        $this->assertSame(501, $rows[33]['src_api_id']);
        $this->assertSame('synced', $rows[33]['state']);
        $this->assertSame('Noch offen', $rows[44]['note']);
        $this->assertSame('dirty', $rows[44]['state']);
    }

    public function test_create_confirmation_keeps_a_newer_intent_pending_for_the_same_person(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $api = \Mockery::mock(ApiUvsService::class);
        $service = new CourseDayAttendanceSyncService($api);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update', 'UE'), [],
        )->andReturnUsing(function () use ($day, $service) {
            $this->assertFalse($service->saveAndSyncParticipant($day->fresh(), 33, [
                'present' => false, 'excused' => true, 'note' => 'Neue Absicht',
            ]));

            return $this->apiResponse(results: [$this->acknowledgement('created')]);
        });
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(501)]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update', 'E'), [],
        )->andReturn($this->apiResponse(results: [$this->acknowledgement('updated')]));

        $this->assertFalse($service->saveAndSyncParticipant($day, 33, ['present' => false, 'excused' => false]));
        $pending = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('dirty', $pending['state']);
        $this->assertSame('Neue Absicht', $pending['note']);
        $this->assertTrue($pending['excused']);
        $this->assertSame(501, $pending['src_api_id']);
        $this->assertFalse($pending['previous_confirmed']['excused']);
        $this->assertSame(501, $pending['previous_confirmed']['src_api_id']);

        $this->assertTrue($service->syncToRemote($day->fresh(), [33]));
        $confirmed = $day->fresh()->attendance_data['participants'][33];
        $this->assertTrue($confirmed['excused']);
        $this->assertSame('Neue Absicht', $confirmed['note']);
        $this->assertSame('synced', $confirmed['state']);
        $this->assertEmpty($confirmed['uvs_confirmation_pending'] ?? null);
    }

    public static function invalidConfirmations(): array
    {
        return [
            'result missing' => [null, 'T-1'],
            'other contract' => [['teilnehmer_id' => 'TN-44'], 'T-1'],
            'other date' => [['date' => '2026-11-05'], 'T-1'],
            'other term' => [[], 'T-2'],
            'skipped write' => [['action' => 'skipped'], 'T-1'],
            'missing UID' => [['uid' => null], 'T-1'],
            'duplicate result' => [[], 'T-1', 2],
        ];
    }

    #[DataProvider('invalidConfirmations')]
    public function test_http_success_without_matching_confirmation_remains_pending(
        ?array $resultChanges, string $term, int $resultCount = 1,
    ): void {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'dirty']);
        $api = \Mockery::mock(ApiUvsService::class);
        $results = $resultChanges === null
            ? []
            : array_fill(0, $resultCount, array_replace($this->acknowledgement('created'), $resultChanges));
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update'), [],
        )->andReturn($this->apiResponse(results: $results, term: $term));

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day, [33]));
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('dirty', $row['state']);
        $this->assertEmpty($row['src_api_id'] ?? null);
        $this->assertNotEmpty($row['uvs_confirmation_pending'] ?? null);
    }

    public function test_empty_read_keeps_pending_and_out_of_scope_rows_and_day_flags(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'dirty', 'note' => 'Ausstehend']);
        $day->setAttendance(44, ['present' => false, 'state' => 'remote', 'src_api_id' => 550]);
        $attendance = $day->fresh()->attendance_data;
        $attendance['status'] = ['start' => 1, 'end' => 1];
        DB::table('course_days')->where('id', $day->id)->update(['attendance_data' => json_encode($attendance)]);
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse());

        $this->assertTrue((new CourseDayAttendanceSyncService($api))->loadFromRemote($day->fresh(), [33]));
        $after = $day->fresh()->attendance_data;
        $this->assertSame($attendance['participants'], $after['participants']);
        $this->assertSame($attendance['status'], $after['status']);
    }

    public function test_missing_course_booking_does_not_fall_back_to_the_profile_contract(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'dirty']);
        DB::table('course_participant_enrollments')->where('person_id', 33)->update(['teilnehmer_id' => null]);
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->never();

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day->fresh(), [33]));
        $this->assertSame('dirty', $day->fresh()->attendance_data['participants'][33]['state']);
    }

    public function test_remote_read_preserves_the_local_row_on_an_institute_conflict(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'remote', 'src_api_id' => 501]);
        $previous = $day->fresh()->attendance_data['participants'][33];
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(502, ['institut_id' => 9])]));

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->loadFromRemote($day->fresh(), [33]));
        $this->assertSame($previous, $day->fresh()->attendance_data['participants'][33]);
    }

    public function test_known_absence_is_deleted_only_for_an_unambiguous_uvs_record(): void
    {
        $day = $this->pendingPresence();
        $api = \Mockery::mock(ApiUvsService::class);
        $item = $this->remoteAbsence(501);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$item]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('delete'), [],
        )->andReturn($this->apiResponse(items: [$item], results: [$this->acknowledgement('deleted')]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse());

        $this->assertTrue((new CourseDayAttendanceSyncService($api))->syncToRemote($day, [33]));
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertTrue($row['present']);
        $this->assertEmpty($row['src_api_id'] ?? null);
        $this->assertEmpty($row['uvs_confirmation_pending'] ?? null);
    }

    public function test_delete_is_not_sent_when_uvs_reports_duplicate_records(): void
    {
        $day = $this->pendingPresence();
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(501), $this->remoteAbsence(502)]));

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day, [33]));
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('dirty', $row['state']);
        $this->assertSame(501, $row['src_api_id']);
    }

    public function test_post_delete_read_with_another_absence_does_not_confirm_presence(): void
    {
        $day = $this->pendingPresence();
        $api = \Mockery::mock(ApiUvsService::class);
        $item = $this->remoteAbsence(501);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$item]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('delete'), [],
        )->andReturn($this->apiResponse(items: [$item], results: [$this->acknowledgement('deleted')]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(502)]));

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day, [33]));
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('dirty', $row['state']);
        $this->assertSame(501, $row['src_api_id']);
        $this->assertNotEmpty($row['uvs_confirmation_pending'] ?? null);
    }

    public function test_presence_without_a_known_uid_does_not_delete_an_absence(): void
    {
        $day = $this->pendingPresence(uid: null);
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(502)]));

        $this->assertFalse((new CourseDayAttendanceSyncService($api))->syncToRemote($day, [33]));
        $this->assertSame('dirty', $day->fresh()->attendance_data['participants'][33]['state']);
    }

    public function test_retry_after_a_timeout_reads_the_actual_state_before_a_second_write(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'dirty']);
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update'), [],
        )->andReturn(['ok' => false, 'status' => null, 'message' => 'Zeitüberschreitung']);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(501), $this->remoteAbsence(502)]));
        $service = new CourseDayAttendanceSyncService($api);

        $this->assertFalse($service->syncToRemote($day, [33]));
        $this->assertNotEmpty($day->fresh()->attendance_data['participants'][33]['uvs_confirmation_pending'] ?? null);
        $this->assertFalse($service->syncToRemote($day->fresh(), [33]));
        $this->assertSame('dirty', $day->fresh()->attendance_data['participants'][33]['state']);
    }

    public function test_retry_confirms_a_write_already_present_in_uvs_without_resending_it(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => false, 'state' => 'dirty']);
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('update'), [],
        )->andReturn(['ok' => false, 'status' => null, 'message' => 'Zeitüberschreitung']);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(501)]));
        $service = new CourseDayAttendanceSyncService($api);

        $this->assertFalse($service->syncToRemote($day, [33]));
        $this->assertTrue($service->syncToRemote($day->fresh(), [33]));
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('synced', $row['state']);
        $this->assertSame(501, $row['src_api_id']);
        $this->assertEmpty($row['uvs_confirmation_pending'] ?? null);
    }

    public function test_mark_present_displays_the_last_confirmed_absence_after_rejection(): void
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        Access::runAsSystem(fn () => $day->setAttendance(33, [
            'present' => false, 'excused' => true, 'src_api_id' => 501, 'state' => 'remote',
        ]));
        $api = \Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/loadattendancedata', $this->targetedRequest(), [],
        )->andReturn($this->apiResponse(items: [$this->remoteAbsence(501)]));
        $api->shouldReceive('request')->once()->ordered()->with(
            'POST', '/api/course/courseday/syncattendancedata', $this->targetedRequest('delete'), [],
        )->andReturn(['ok' => false, 'status' => 422, 'message' => 'Änderung abgelehnt']);
        $this->app->instance(CourseDayAttendanceSyncService::class, new CourseDayAttendanceSyncService($api));
        $component = new class extends ParticipantsTable {
            public array $notifications = [];

            public function dispatch($event, ...$params)
            {
                $this->notifications[] = [$event, $params];

                return parent::dispatch($event, ...$params);
            }
        };
        $component->mount($day->course_id, $day->id);
        $this->assertFalse($component->attendanceMap[33]['present']);

        $component->markPresent(33);

        $this->assertFalse($component->attendanceMap[33]['present']);
        $this->assertTrue($component->attendanceMap[33]['excused']);
        $this->assertTrue($component->isDirty);
        $this->assertSame('notify', $component->notifications[0][0]);
        $row = $day->fresh()->attendance_data['participants'][33];
        $this->assertSame('dirty', $row['state']);
        $this->assertTrue($row['present']);
        $this->assertSame(501, $row['src_api_id']);
    }

    private function pendingPresence(?int $uid = 501): CourseDay
    {
        $day = $this->day();
        $this->actingAs(User::findOrFail(2));
        $day->setAttendance(33, ['present' => true, 'excused' => false, 'src_api_id' => $uid, 'state' => 'dirty']);

        return $day->fresh();
    }

    private function targetedRequest(?string $action = null, ?string $reason = null): \Mockery\Matcher\Closure
    {
        return \Mockery::on(fn (array $payload): bool =>
            $payload['termin_id'] === 'T-1'
            && $payload['date'] === '2026-11-06'
            && $payload['teilnehmer_ids'] === ['TN-33']
            && ($action === null ? ! isset($payload['changes']) : ($payload['changes'][0]['action'] ?? null) === $action)
            && ($reason === null || ($payload['changes'][0]['fehl_grund'] ?? null) === $reason)
        );
    }

    private function acknowledgement(string $action): array
    {
        return [
            'teilnehmer_id' => 'TN-33',
            'date' => '2026-11-06',
            'action' => $action,
            'uid' => 501,
        ];
    }

    private function remoteAbsence(int $uid, array $overrides = []): array
    {
        return array_replace([
            'uid' => $uid,
            'teilnehmer_id' => 'TN-33',
            'termin_id' => 'T-1',
            'institut_id' => 1,
            'fehl_datum_iso' => '2026-11-06',
            'status' => 1,
            'fehl_std' => 8,
            'fehl_grund' => 'UE',
            'fehl_bem' => '',
            'gekommen' => '00:00',
            'gegangen' => '00:00',
        ], $overrides);
    }

    private function apiResponse(
        array $items = [], ?array $results = null, string $term = 'T-1', array $participantIds = ['TN-33'],
    ): array {
        $data = [
            'termin_id' => $term,
            'teilnehmer_ids' => $participantIds,
            'pulled' => ['items' => $items],
        ];
        if ($results !== null) {
            $data['pushed'] = ['results' => $results];
        }

        return ['ok' => true, 'status' => 200, 'data' => ['ok' => true, 'data' => $data]];
    }
}
