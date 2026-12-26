<?php

use App\Models\Artifact;
use App\Models\ArtifactLabel;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rolls back the label and review together if auditing fails', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $artifact = Artifact::factory()->for($project)->create();
    AuditEvent::creating(fn () => throw new RuntimeException('Audit unavailable'));
    $this->withoutExceptionHandling()->actingAs($user);
    expect(fn () => $this->post(route('artifact-labels.store', [$user->currentTeam, $project, $artifact]), [
        'key' => 'discipline', 'value' => 'dressage', 'review_status' => 'approved',
    ]))->toThrow(RuntimeException::class, 'Audit unavailable');
    expect($artifact->refresh()->review_status)->toBe('pending')->and($artifact->labels()->count())->toBe(0);
});

it('lets an authorized project member label and review an artifact', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()
        ->for($team)
        ->for($user, 'creator')
        ->create();
    $artifact = Artifact::factory()
        ->for($project)
        ->for($user, 'uploader')
        ->create();

    $response = $this
        ->actingAs($user)
        ->post(route('artifact-labels.store', [$team, $project, $artifact]), [
            'key' => 'discipline',
            'value' => 'dressage',
            'notes' => 'Reviewed for training export.',
            'review_status' => 'approved',
        ]);

    $label = ArtifactLabel::query()->first();

    $response->assertRedirect(route('projects.show', [$team, $project]));

    expect($label)
        ->not->toBeNull()
        ->artifact_id->toBe($artifact->id)
        ->created_by_id->toBe($user->id)
        ->key->toBe('discipline')
        ->value->toBe('dressage')
        ->notes->toBe('Reviewed for training export.');

    expect($artifact->fresh()->review_status)->toBe('approved');
});
