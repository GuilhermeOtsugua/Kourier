<?php

use App\Jobs\BuildDatasetExport;
use App\Models\Artifact;
use App\Models\DatasetExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['kourier.storage.disk' => 'packages']);
    $this->source = Storage::fake('local');
    $this->target = Storage::fake('packages');
    $this->export = DatasetExport::factory()->create();
    $this->artifact = Artifact::factory()->for($this->export->project)->create([
        'size_bytes' => 4, 'checksum' => hash('sha256', 'data'),
    ]);
    $this->source->put($this->artifact->path, 'data');
    $this->export->items()->create([
        'artifact_id' => $this->artifact->id, 'original_filename' => $this->artifact->original_filename,
    ]);
    $this->job = new BuildDatasetExport($this->export);
});

it('rejects a silent write failure then recovers and ignores redelivery', function (string $suffix) {
    $disk = Mockery::mock($this->target);
    $disk->shouldReceive('put')->andReturnUsing(fn ($path, $value) => ! str_ends_with($path, $suffix) && $this->target->put($path, $value));
    Storage::set('packages', $disk);

    expect(fn () => $this->job->handle())->toThrow(RuntimeException::class, 'publish');
    expect($this->export->refresh()->status)->toBe('processing')
        ->and($this->export->completed_at)->toBeNull()
        ->and($this->export->path)->toBeNull()
        ->and($this->target->allFiles())->toBeEmpty();

    Storage::set('packages', $this->target);
    $this->job->handle();
    $completed = $this->export->refresh()->getAttributes();
    expect($this->export->status)->toBe('completed');
    $zip = new ZipArchive;
    expect($zip->open($this->target->path($this->export->path)))->toBeTrue()
        ->and($zip->getFromName('manifest.csv'))->toBe($this->target->get($this->export->manifest_path))
        ->and($zip->getFromIndex(1))->toBe('data');
    $zip->close();

    $this->source->delete($this->artifact->path);
    $this->job->handle();
    $this->job->failed(new RuntimeException('stale failure'));
    expect($this->export->refresh()->getAttributes())->toBe($completed)
        ->and($this->target->allFiles())->toHaveCount(2);
})->with(['manifest.csv', '.zip']);

it('rejects altered bytes and marks terminal failure without exposing storage details', function () {
    Log::spy();
    $this->source->put($this->artifact->path, 'oops');
    expect(fn () => $this->job->handle())->toThrow(RuntimeException::class, 'checksum');
    $this->job->failed(new RuntimeException('private storage details'));
    Log::shouldHaveReceived('warning')->with('export.attempt_failed', Mockery::on(fn ($context) => $context['export_id'] === $this->export->id && $context['source_bytes'] === 4 && $context['attempt'] === 1
        && $context['duration_ms'] >= 0 && $context['artifact_count'] === 1))->once();
    Log::shouldHaveReceived('error')->with('export.failed', Mockery::type('array'))->once();
    expect($this->export->refresh()->status)->toBe('failed')
        ->and($this->export->failure_reason)->not->toContain('private storage details')
        ->and($this->export->completed_at)->toBeNull()
        ->and($this->target->allFiles())->toBeEmpty();
});
