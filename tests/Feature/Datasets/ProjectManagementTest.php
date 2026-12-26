<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('paginates projects newest first inside the selected team', function () {
    $user = User::factory()->create();
    $projects = Project::factory()->count(13)->for($user->currentTeam)->create();
    $other = Project::factory()->create(['name' => 'Other tenant project 998']);
    $projects->first()->update(['name' => 'Older project 001']);
    $projects->last()->update(['name' => 'Newer project 013']);
    $url = route('projects.index', $user->currentTeam);
    $this->actingAs($user)->get($url)->assertOk()->assertSee($projects->last()->name)
        ->assertDontSee($projects->first()->name)->assertDontSee($other->name);
    $this->get($url.'?page=2')->assertOk()->assertSee($projects->first()->name);
});

it('lets an authenticated team member create a dataset project', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this
        ->actingAs($user)
        ->post(route('projects.store', $team), [
            'name' => 'Racehorse sensor intake',
            'description' => 'Secure intake for sample motion/audio artifacts.',
        ]);

    $project = Project::query()->first();

    $response->assertRedirect(route('projects.show', [$team, $project]));

    expect($project)
        ->not->toBeNull()
        ->name->toBe('Racehorse sensor intake')
        ->description->toBe('Secure intake for sample motion/audio artifacts.')
        ->team_id->toBe($team->id)
        ->created_by_id->toBe($user->id);
});
