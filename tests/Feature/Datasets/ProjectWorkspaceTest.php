<?php

use App\Jobs\BuildDatasetExport;
use App\Livewire\ProjectWorkspace;
use App\Models\Artifact;
use App\Models\AuditEvent;
use App\Models\DatasetExport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('preserves selections across pages and stops polling after completion', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $artifacts = Artifact::factory()->count(11)->for($project)->create(['processing_status' => 'ready']);
    $export = DatasetExport::factory()->for($project)->create();
    $selection = [(string) $artifacts->last()->id];
    $page = Livewire::actingAs($user)->test(ProjectWorkspace::class, ['project' => $project])
        ->assertSeeHtml('wire:poll.5s')->set('selected', $selection)->set('packageName', 'My kit')
        ->call('setPage', 2, 'files')->assertSet('selected', $selection)->assertSet('packageName', 'My kit')
        ->assertSee($artifacts->first()->original_filename);
    $export->update(['status' => 'completed']);
    $page->call('$refresh')->assertDontSeeHtml('wire:poll.5s')->assertSee('Download ZIP');
    Livewire::actingAs(User::factory()->create())->test(ProjectWorkspace::class, ['project' => $project])->assertForbidden();
});

it('allows one audited retry only within the owning project', function () {
    Queue::fake();
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $export = DatasetExport::factory()->for($project)->create(['status' => 'failed']);
    $url = route('exports.retry', [$user->currentTeam, $project, $export]);
    $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
    $this->actingAs($user)->post(route('exports.retry', [$user->currentTeam, $project, DatasetExport::factory()->create()]))->assertNotFound();
    $this->post($url)->assertRedirect();
    $this->post($url)->assertStatus(409);
    Queue::assertPushed(BuildDatasetExport::class, 1);
    expect($export->refresh()->status)->toBe('queued')->and(AuditEvent::where('event', 'export.retried')->count())->toBe(1);
});
