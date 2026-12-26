<?php

use App\Jobs\BuildDatasetExport;
use App\Models\Artifact;
use App\Models\AuditEvent;
use App\Models\DatasetExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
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

it('recovers through the database queue and serves only the verified package', function () {
    $user = $this->export->requester;
    $project = $this->export->project;
    $project->team()->associate($user->currentTeam);
    $project->save();
    $this->export->update(['name' => 'Recovery']);
    $url = route('exports.download', [$user->currentTeam, $project, $this->export]);
    $this->actingAs($user);
    $broken = Mockery::mock($this->target);
    $broken->shouldReceive('put')->once()->andReturnFalse();
    Storage::set('packages', $broken);
    BuildDatasetExport::dispatch($this->export)->onConnection('database')->onQueue('recovery');
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0);
    $worker->runNextJob('database', 'recovery', $options);
    expect(DB::table('jobs')->where('queue', 'recovery')->value('attempts'))->toBe(1)
        ->and($this->export->refresh()->status)->toBe('processing')
        ->and($this->export->completed_at)->toBeNull();
    $this->get($url)->assertNotFound();

    Storage::set('packages', $this->target);
    $this->travel(2)->seconds();
    $worker->runNextJob('database', 'recovery', $options);
    expect(DB::table('jobs')->where('queue', 'recovery')->count())->toBe(0)
        ->and($this->export->refresh()->status)->toBe('completed');
    $signed = $this->get($url)->assertRedirect()->headers->get('Location');
    $download = $this->get($signed)->assertDownload('Recovery.zip');
    expect($download->streamedContent())->toBe($this->target->get($this->export->path))
        ->and(AuditEvent::where('event', 'export.downloaded')->count())->toBe(1);
});

it('exhausts three database attempts without publishing a partial package', function () {
    $broken = Mockery::mock($this->target);
    $broken->shouldReceive('put')->times(3)->andReturnFalse();
    Storage::set('packages', $broken);
    BuildDatasetExport::dispatch($this->export)->onConnection('database')->onQueue('outage');
    foreach ([0, 2, 6] as $index => $seconds) {
        $this->travel($seconds)->seconds();
        app('queue.worker')->runNextJob('database', 'outage', new WorkerOptions(sleep: 0));
        expect($this->export->refresh()->status)->toBe($index === 2 ? 'failed' : 'processing')
            ->and($this->export->completed_at)->toBeNull()
            ->and($this->export->path)->toBeNull();
    }
    expect(DB::table('jobs')->where('queue', 'outage')->count())->toBe(0)
        ->and($this->target->allFiles())->toBeEmpty();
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
