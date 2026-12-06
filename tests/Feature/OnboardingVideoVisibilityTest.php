<?php

namespace Tests\Feature;

use App\Livewire\User\Onboarding;
use App\Models\OnboardingVideo;
use App\Models\Person;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OnboardingVideoVisibilityTest extends TestCase
{
    public function createApplication(): \Illuminate\Foundation\Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array',
                'queue.default' => 'sync',
                'session.driver' => 'array',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role');
            $table->timestamps();
        });
        Schema::create('persons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->json('programdata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('onboarding_videos', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->boolean('is_active')->default(true);
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->morphs('fileable');
            $table->string('type');
            $table->string('name');
            $table->string('path');
            $table->string('disk')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_01_15_081042_create_onboarding_video_views_table.php'))->up();
        Storage::fake('public');
        Storage::disk('public')->put('test.mp4', 'test video');
    }

    public function test_both_groups_get_their_own_videos_and_the_navigation_uses_the_same_rule(): void
    {
        $education = OnboardingVideo::create(['title' => 'Weiterbildung', 'settings' => ['type' => 'weiterbildung']]);
        $retraining = OnboardingVideo::create(['title' => 'Umschulung', 'settings' => ['type' => 'umschulung']]);
        $all = OnboardingVideo::create(['title' => 'Alle', 'settings' => ['type' => null]]);

        foreach ([$education, $retraining, $all] as $video) {
            $video->files()->create(['type' => 'onboarding_video', 'name' => 'test.mp4', 'path' => 'test.mp4', 'disk' => 'public']);
        }

        foreach ([0 => [$education->id, $all->id], 24 => [$education->id, $all->id], 25 => [$education->id, $all->id], 26 => [$retraining->id, $all->id]] as $count => $expected) {
            $user = User::create(['name' => 'Test '.$count, 'role' => 'guest']);
            Person::withoutEvents(fn () => Person::create([
                'user_id' => $user->id,
                'programdata' => ['tn_baust' => array_fill(0, $count, [])],
            ]));
            $this->actingAs($user);

            $component = new Onboarding();
            $visible = (new \ReflectionMethod($component, 'filterVideos'))->invoke($component, OnboardingVideo::all());

            $this->assertEqualsCanonicalizing($expected, $visible->pluck('id')->all());
            $this->assertTrue($user->isVideoActive());

            $component->mount();
            $html = $component->render()->with([
                'selectedVideoId' => $component->selectedVideoId,
                'startAtSeconds' => $component->startAtSeconds,
            ])->render();
            $this->assertStringContainsString('Alle', $html);
            $this->assertSame($count <= 25, (bool) preg_match('/>\s*Weiterbildung\s*</u', $html));
            $this->assertSame($count > 25, (bool) preg_match('/>\s*Umschulung\s*</u', $html));
        }

        $user = User::create(['name' => 'Ohne Person', 'role' => 'guest']);
        $this->actingAs($user);
        $this->assertFalse($education->isVisibleTo($user));
        $this->assertFalse($retraining->isVisibleTo($user));
        $this->assertTrue($all->isVisibleTo($user));
    }
}
