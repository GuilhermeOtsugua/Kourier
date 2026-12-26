<?php

use App\Jobs\BuildDatasetExport;
use App\Models\Artifact;
use App\Models\DatasetExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Random\Engine\Mt19937;
use Random\Randomizer;

uses(RefreshDatabase::class);

it('measures PHP heap growth while building an incompressible export', function () {
    config(['kourier.storage.disk' => 'local']);
    $disk = Storage::fake('local');
    $export = DatasetExport::factory()->create();
    $random = new Randomizer(new Mt19937(42));
    $bytes = getenv('KOURIER_BENCH') === '1' ? 8 * 1024 * 1024 : 65536;
    for ($i = 0; $i < 3; $i++) {
        $data = $random->getBytes($bytes);
        $artifact = Artifact::factory()->for($export->project)->create([
            'size_bytes' => $bytes, 'checksum' => hash('sha256', $data),
        ]);
        $disk->put($artifact->path, $data);
        unset($data);
        $export->items()->create(['artifact_id' => $artifact->id, 'original_filename' => $artifact->original_filename]);
    }
    $job = new BuildDatasetExport($export);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $start = memory_get_usage();
    $job->handle();
    $peak = memory_get_peak_usage() - $start;
    if (getenv('KOURIER_BENCH') === '1') {
        fwrite(STDERR, "PHP heap growth: {$peak} bytes\n");
    }
    expect($export->refresh()->status)->toBe('completed')
        ->and($disk->size($export->path))->toBeGreaterThan($bytes * 3);
});
