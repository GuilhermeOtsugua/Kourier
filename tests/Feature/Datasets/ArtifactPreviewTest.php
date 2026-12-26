<?php

use App\Jobs\ProcessArtifactPreview;
use App\Models\Artifact;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('does not treat an unreadable file as a ready preview', function () {
    $artifact = Artifact::factory()->create(['mime_type' => 'text/csv']);
    $disk = Mockery::mock(Storage::fake('local'));
    $disk->shouldReceive('exists')->andReturnTrue();
    $disk->shouldReceive('get')->andReturnNull();
    Storage::set('local', $disk);
    $job = new ProcessArtifactPreview($artifact);
    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'preview');
    $job->failed(null);
    expect($artifact->refresh()->processing_status)->toBe('failed');
});

it('processes lightweight preview metadata for an uploaded artifact', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $project = Project::factory()
        ->for($user->currentTeam)
        ->for($user, 'creator')
        ->create();

    Storage::disk('local')->put('datasets/artifacts/sample.csv', "timestamp,value\n1,42\n");

    $artifact = Artifact::factory()
        ->for($project)
        ->for($user, 'uploader')
        ->create([
            'disk' => 'local',
            'path' => 'datasets/artifacts/sample.csv',
            'original_filename' => 'sample.csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 21,
            'processing_status' => 'queued',
            'preview_metadata' => null,
        ]);

    (new ProcessArtifactPreview($artifact))->handle();

    $artifact->refresh();

    expect($artifact->processing_status)->toBe('ready')
        ->and($artifact->preview_metadata)->toMatchArray([
            'filename' => 'sample.csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 21,
            'line_count' => 2,
        ]);
});
