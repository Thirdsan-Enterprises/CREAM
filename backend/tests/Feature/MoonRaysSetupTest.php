<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One codebase, one server per client: a Moon Rays server seeds Moon Rays. */
class MoonRaysSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_moon_rays_server_starts_with_its_four_branches(): void
    {
        config(['app.brand' => 'moonrays']);
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class); // safe to run again

        $stores = Store::orderBy('id')->get()->keyBy('code');
        $this->assertSame(['KIGONGI', 'POLICE', 'KISORO', 'NTINDA'], $stores->keys()->all());
        $this->assertSame(1, Store::where('is_main', true)->count());
        $this->assertTrue($stores['KIGONGI']->has_rooms);
        $this->assertTrue($stores['NTINDA']->has_bar);
        $this->assertFalse($stores['KISORO']->has_rooms);
        $this->assertTrue($stores->every(fn ($s) => $s->sells));
        $this->assertSame(1, User::where('role', User::ROLE_ADMIN)->count());
        $this->assertFalse(Store::where('code', 'KIRA')->exists(), 'no Cream branches');
    }

    public function test_the_owner_marks_which_branches_have_rooms_or_a_bar(): void
    {
        config(['app.brand' => 'moonrays']);
        $this->seed(DatabaseSeeder::class);
        $owner = User::where('role', User::ROLE_ADMIN)->first();
        $kisoro = Store::where('code', 'KISORO')->first();

        $this->actingAs($owner)->patchJson("/api/stores/{$kisoro->id}", ['has_bar' => true])
            ->assertOk()->assertJsonPath('has_bar', true);
    }

    public function test_a_cream_server_still_seeds_cream(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertTrue(Store::where('code', 'KIRA')->where('is_main', true)->exists());
    }
}
