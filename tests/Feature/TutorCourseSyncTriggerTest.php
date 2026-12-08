<?php

namespace Tests\Feature;

use App\Jobs\ApiUpdates\CheckPersonsCourses;
use App\Jobs\ApiUpdates\CreateOrUpdateCourse;
use App\Jobs\ApiUpdates\PersonApiUpdate;
use App\Jobs\ApiUpdates\UserApiUpdate;
use App\Livewire\Auth\Login;
use App\Livewire\Tutor\Courses\CoursesListPreview;
use App\Models\Person;
use App\Models\User;
use App\Services\ApiUvs\ApiUvsService;
use App\Services\ApiUvs\PersonUvsSyncService;
use App\Services\ApiUvs\VerifiedTutorLinks;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Lecturer course lists must follow UVS assignments made after the first import:
 * a lecturer login reloads the tutor program and re-checks every listed course,
 * long sessions reload it hourly, and a lost queue row never blocks a course forever.
 */
class TutorCourseSyncTriggerTest extends TestCase
{
    private const PERSON_ID = '5-0000777';

    private const STAFF_ID = '5-000077700';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
            $app['config']->set([
                'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array',
                'session.driver' => 'array', 'activitylog.dispatch_enabled' => false,
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        $this->travelTo(Carbon::parse('2026-11-20 10:00', 'Europe/Berlin'));
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->nullable();
            $table->integer('status')->nullable();
        });
        foreach ([
            '2025_09_10_152937_create_persons_table.php', '2025_11_28_005941_add_teilnehmer_fields_to_persons_table.php',
            '2026_02_07_120000_add_deleted_at_to_persons_table.php', '2025_09_10_152938_create_courses_table.php',
            '2025_10_23_172321_add_educational_materials_to_courses_table.php', '2026_02_16_130000_add_sync_status_to_courses_table.php',
            '2026_11_06_120000_add_lecturer_plan_to_courses.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Bus::fake();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_tutor_login_reloads_program_and_rechecks_courses_even_when_unchanged(): void
    {
        $person = $this->tutorPerson($this->user());
        $this->api(status: $this->tutorStatus(), program: $this->program());

        $this->login();

        Bus::assertDispatched(CheckPersonsCourses::class, fn (CheckPersonsCourses $job) => $job->personPk === $person->id
            && $job->withoutCooldown === false);
        $fresh = Person::withTrashed()->find($person->id);
        $this->assertFalse($fresh->trashed());
        $this->assertSame('tutor', $fresh->role);
        $this->assertSame($this->program(), $fresh->programdata);
        $this->assertSame('tutor', User::sole()->role);
    }

    public function test_tutor_login_stores_new_assignment_from_uvs(): void
    {
        $person = $this->tutorPerson($this->user());
        $assigned = $this->program(['26T61A-1-TSDG611' => '2026/11/23']);
        $this->api(status: $this->tutorStatus(), program: $assigned);

        $this->login();

        $this->assertSame($assigned, $person->fresh()->programdata);
        Bus::assertDispatchedTimes(CheckPersonsCourses::class, 1);
    }

    public function test_tutor_login_without_staff_id_keeps_previous_behaviour(): void
    {
        $person = $this->tutorPerson($this->user());
        $api = $this->api(status: ['is_tutor' => true, 'mitarbeiter_id' => null, 'has_teaching_history' => true]);
        $api->shouldNotReceive('getTutorProgramDataByPersonId');

        $this->login();

        Bus::assertNotDispatched(CheckPersonsCourses::class);
        $fresh = Person::withTrashed()->find($person->id);
        $this->assertFalse($fresh->trashed());
        $this->assertSame('tutor', $fresh->role);
        $this->assertSame($this->program(), $fresh->programdata);
    }

    public function test_unchanged_program_is_rechecked_only_when_forced(): void
    {
        $person = $this->tutorPerson($this->user());
        $api = Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('getTutorProgramDataByPersonId')->twice()->with(self::PERSON_ID)
            ->andReturn(['ok' => true, 'status' => 200, 'data' => ['ok' => true, 'data' => $this->program()]]);
        $this->app->instance(ApiUvsService::class, $api);

        $result = app(PersonUvsSyncService::class)->sync($person, $this->tutorStatus());
        $this->assertFalse($result['course_sync_dispatched']);
        Bus::assertNotDispatched(CheckPersonsCourses::class);

        $result = app(PersonUvsSyncService::class)->sync($person->fresh(), $this->tutorStatus(), forceCourseCheck: true);
        $this->assertTrue($result['course_sync_dispatched']);
        Bus::assertDispatched(CheckPersonsCourses::class, fn (CheckPersonsCourses $job) => $job->personPk === $person->id
            && $job->withoutCooldown === false);
    }

    public function test_course_check_imports_every_tutor_course_inside_the_window(): void
    {
        $person = $this->tutorPerson($this->user(), [
            'programdata' => $this->program([
                '26T61A-1-TSDG611' => '2026/11/23',
                '29T01A-1-TSDG611' => '2029/01/08',
                '26T60A-1-TSDG611' => null,
            ]),
        ]);

        (new CheckPersonsCourses($person->id))->handle();

        $dispatched = Bus::dispatched(CreateOrUpdateCourse::class)->map(fn (CreateOrUpdateCourse $job) => $job->klassenId)->sort()->values()->all();
        $this->assertSame(['26T57A-1-TSD611', '26T58A-1-TSDG611', '26T61A-1-TSDG611'], $dispatched);
    }

    public function test_course_list_reloads_a_stale_tutor_program_at_most_hourly(): void
    {
        $user = $this->user();
        $person = $this->tutorPerson($user, ['last_api_update' => now()->subMinutes(61)]);
        Auth::login($user);

        (new CoursesListPreview)->mount(true);
        Bus::assertDispatched(PersonApiUpdate::class, fn (PersonApiUpdate $job) => $job->personPk === $person->id);

        Bus::fake();
        Person::withoutEvents(fn () => $person->forceFill(['last_api_update' => now()->subMinutes(59)])->save());
        (new CoursesListPreview)->mount();
        Bus::assertNotDispatched(PersonApiUpdate::class);
    }

    public function test_lost_queue_rows_block_course_jobs_for_one_hour_only(): void
    {
        $person = $this->tutorPerson($this->user());

        CreateOrUpdateCourse::dispatch('26T61A-1-TSDG611');
        CheckPersonsCourses::dispatch($person->id);
        // The rows above "vanish" without being processed: nothing releases the locks.
        CreateOrUpdateCourse::dispatch('26T61A-1-TSDG611');
        CheckPersonsCourses::dispatch($person->id);
        Bus::assertDispatchedTimes(CreateOrUpdateCourse::class, 1);
        Bus::assertDispatchedTimes(CheckPersonsCourses::class, 1);

        $this->travel(3601)->seconds();
        CreateOrUpdateCourse::dispatch('26T61A-1-TSDG611');
        CheckPersonsCourses::dispatch($person->id);
        Bus::assertDispatchedTimes(CreateOrUpdateCourse::class, 2);
        Bus::assertDispatchedTimes(CheckPersonsCourses::class, 2);
    }

    public function test_email_refresh_does_not_replace_an_identity_link_confirmed_during_the_import(): void
    {
        $emailAccount = $this->user();
        $confirmedAccount = User::create([
            'name' => 'Confirmed Lecturer', 'email' => 'confirmed@example.test',
            'password' => Hash::make('synthetic-password'), 'role' => 'tutor',
        ]);
        $person = $this->tutorPerson($emailAccount, ['user_id' => null]);
        $confirmed = false;
        Person::retrieved(function (Person $retrieved) use ($person, $confirmedAccount, &$confirmed): void {
            if (! $confirmed && $retrieved->id === $person->id) {
                $confirmed = true;
                DB::table('persons')->where('id', $person->id)->update(['user_id' => $confirmedAccount->id]);
            }
        });

        $api = Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('getParticipantbyMail')->once()->with($emailAccount->email)->andReturn([
            'ok' => true, 'data' => ['person' => [
                'person_id' => self::PERSON_ID, 'person_nr' => '0000777', 'institut_id' => '5',
                'vorname' => 'Synthetic', 'nachname' => 'Lecturer',
            ]],
        ]);
        $this->app->instance(ApiUvsService::class, $api);

        (new UserApiUpdate($emailAccount->id))->handle();

        $this->assertTrue($confirmed);
        $this->assertSame($confirmedAccount->id, $person->fresh()->user_id);
        Bus::assertNotDispatched(CheckPersonsCourses::class);
    }

    public function test_user_sync_imports_an_approved_tutor_id_without_a_matching_email(): void
    {
        $user = $this->user();
        $user->forceFill(['status' => true])->saveQuietly();
        $primary = $this->tutorPerson($user);
        $alias = '2-0000002';
        config()->set('api_sync.verified_tutor_links', [$alias => self::PERSON_ID]);
        $api = Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('getParticipantbyMail')->once()->with($user->email)->andReturn(['ok' => true, 'data' => []]);
        $api->shouldReceive('getPersonStatus')->once()->with(self::PERSON_ID)
            ->andReturn(['ok' => true, 'data' => ['data' => $this->tutorStatus()]]);
        $api->shouldReceive('getTutorProgramDataByPersonId')->once()->with(self::PERSON_ID)
            ->andReturn(['ok' => true, 'data' => ['data' => $this->program()]]);
        $aliasStatus = ['is_tutor' => true, 'mitarbeiter_id' => '2-000000200', 'person_id' => $alias];
        $aliasProgram = [
            'tutor' => $aliasStatus + ['vorname' => 'Synthetic', 'nachname' => 'Lecturer'],
            'courses' => [['klassen_id' => 'TEST-H', 'beginn' => '2026/11/20']],
        ];
        $api->shouldReceive('getPersonStatus')->twice()->with($alias)
            ->andReturn(['ok' => true, 'data' => ['data' => $aliasStatus]]);
        $api->shouldReceive('getTutorProgramDataByPersonId')->twice()->with($alias)
            ->andReturn(['ok' => true, 'data' => ['data' => $aliasProgram]]);
        $this->app->instance(ApiUvsService::class, $api);

        (new UserApiUpdate($user->id))->handle();

        $secondary = $user->persons()->where('person_id', $alias)->sole();
        $this->assertSame($aliasProgram, $secondary->programdata);
        $this->assertSame($this->program(), $primary->fresh()->programdata);
        Bus::assertDispatched(CheckPersonsCourses::class, fn ($job) => $job->personPk === $secondary->id);
    }

    public function test_verified_tutor_sync_leaves_an_existing_other_account_link_intact(): void
    {
        $user = $this->user();
        $user->forceFill(['status' => true])->saveQuietly();
        $this->tutorPerson($user);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password', 'role' => 'tutor']);
        $alias = $this->tutorPerson($other, ['person_id' => '2-0000002']);
        config()->set('api_sync.verified_tutor_links', [$alias->person_id => self::PERSON_ID]);
        $api = Mockery::mock(ApiUvsService::class);

        $this->assertTrue(app(VerifiedTutorLinks::class)->sync($user, $api)->isEmpty());
        $this->assertEquals($other->id, $alias->fresh()->user_id);
    }

    private function login(): void
    {
        $login = new Login;
        $login->email = 'lecturer@example.test';
        $login->login('synthetic-password');
        $this->assertTrue(Auth::check());
    }

    private function user(): User
    {
        return User::create([
            'name' => 'Synthetic Lecturer', 'email' => 'lecturer@example.test',
            'password' => Hash::make('synthetic-password'), 'role' => 'tutor',
        ]);
    }

    private function tutorPerson(User $user, array $overrides = []): Person
    {
        return Person::withoutEvents(fn () => Person::forceCreate(array_merge([
            'user_id' => $user->id, 'person_id' => self::PERSON_ID, 'person_nr' => '0000777', 'institut_id' => '5',
            'vorname' => 'Synthetic', 'nachname' => 'Lecturer', 'role' => 'tutor',
            'programdata' => $this->program(), 'statusdata' => $this->tutorStatus(),
            'last_api_update' => now()->subMinutes(5),
        ], $overrides)));
    }

    /** Tutor program as the UVS API returns it (dates with slashes). */
    private function program(array $extraCourses = []): array
    {
        $courses = ['26T58A-1-TSDG611' => '2026/11/09', '26T57A-1-TSD611' => '2026/11/02'];

        return [
            'tutor' => ['mitarbeiter_id' => self::STAFF_ID, 'person_id' => self::PERSON_ID, 'institut_id' => '5', 'status' => 0],
            'themes' => [],
            'courses' => collect($extraCourses + $courses)
                ->map(fn ($begin, $classId) => ['klassen_id' => $classId, 'beginn' => $begin, 'ende' => null, 'status' => 0])
                ->values()->all(),
        ];
    }

    private function tutorStatus(): array
    {
        return ['is_tutor' => true, 'mitarbeiter_id' => self::STAFF_ID, 'mitarbeiter_vertrag_ky' => 'IS', 'person_id' => self::PERSON_ID];
    }

    private function api(array $status, ?array $program = null): \Mockery\MockInterface
    {
        $api = Mockery::mock(ApiUvsService::class);
        $api->shouldReceive('getPersonStatus')->once()->with(self::PERSON_ID)
            ->andReturn(['ok' => true, 'status' => 200, 'data' => ['ok' => true, 'data' => $status]]);
        if ($program !== null) {
            $api->shouldReceive('getTutorProgramDataByPersonId')->once()->with(self::PERSON_ID)
                ->andReturn(['ok' => true, 'status' => 200, 'data' => ['ok' => true, 'data' => $program]]);
        }
        $this->app->instance(ApiUvsService::class, $api);

        return $api;
    }
}
