<?php

namespace App\Jobs;

use App\Models\DatasetExport;
use App\Models\ExportItem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class BuildDatasetExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [1, 5];
    }

    public function __construct(public DatasetExport $export) {}

    public function handle(): void
    {
        $started = hrtime(true);
        $export = $this->export->fresh(['items.artifact']);
        if (! $export || ! in_array($export->status, ['queued', 'processing'], true)) {
            return;
        }

        $bytes = $export->items->sum(fn (ExportItem $item) => $item->artifact->size_bytes);
        $context = ['export_id' => $export->id, 'project_id' => $export->project_id, 'attempt' => $this->attempts(),
            'artifact_count' => $export->items->count(), 'source_bytes' => $bytes];
        try {
            $published = $this->publish($export, $bytes);
        } catch (Throwable $exception) {
            Log::warning('export.attempt_failed', $context + ['error_type' => $exception::class, 'duration_ms' => (hrtime(true) - $started) / 1e6]);
            throw $exception;
        }
        Log::info($published ? 'export.completed' : 'export.superseded', $context + ['duration_ms' => (hrtime(true) - $started) / 1e6]);
    }

    private function publish(DatasetExport $export, int $bytes): bool
    {
        if ($export->items->count() > config('kourier.export.max_items') || $bytes > config('kourier.export.max_bytes')) {
            throw new RuntimeException('Export exceeds the configured limits.');
        }

        $diskName = config('kourier.storage.disk');
        DatasetExport::whereKey($export->id)->where('status', 'queued')->update([
            'status' => 'processing', 'completed_at' => null, 'failure_reason' => null,
            'path' => null, 'manifest_path' => null,
        ]);

        // Each attempt owns its files. A late delivery cannot overwrite or delete a winner.
        $directory = trim(config('kourier.storage.export_path'), '/').'/'.$export->id.'/'.Str::uuid();
        $zipPath = $directory.'/dataset-export-'.$export->id.'.zip';
        $manifestPath = $directory.'/manifest.csv';
        $disk = Storage::disk($diskName);
        $manifest = $this->buildManifest($export);
        $tempZip = tempnam(sys_get_temp_dir(), 'kourier-export-');
        if ($tempZip === false) {
            throw new RuntimeException('Unable to allocate temporary archive.');
        }

        $sources = [];
        try {
            $this->buildArchive($export, $manifest, $tempZip, $sources);
            $size = filesize($tempZip);
            $contents = fopen($tempZip, 'rb');
            if ($contents === false) {
                throw new RuntimeException('Unable to read archive.');
            }

            try {
                if (! $size || ! $disk->put($manifestPath, $manifest) || ! $disk->put($zipPath, $contents)
                    || $disk->size($manifestPath) !== strlen($manifest) || $disk->size($zipPath) !== $size) {
                    throw new RuntimeException('Unable to publish export files.');
                }
            } catch (Throwable $exception) {
                $disk->deleteDirectory($directory);
                throw $exception;
            } finally {
                if (is_resource($contents)) {
                    fclose($contents);
                }
            }

            $published = DatasetExport::whereKey($export->id)->where('status', 'processing')->update([
                'status' => 'completed', 'disk' => $diskName, 'path' => $zipPath,
                'manifest_path' => $manifestPath, 'completed_at' => now(),
            ]);
            if (! $published) {
                $disk->deleteDirectory($directory);
            }

            return (bool) $published;
        } finally {
            foreach ([...$sources, $tempZip] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** @param list<string> $sources */
    private function buildArchive(DatasetExport $export, string $manifest, string $path, array &$sources): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create archive.');
        }

        if (! $zip->addFromString('manifest.csv', $manifest)) {
            throw new RuntimeException('Unable to add manifest.');
        }
        foreach ($export->items as $item) {
            $artifact = $item->artifact;
            // libzip reads the files at close, so retain verified snapshots until then.
            $snapshot = tempnam(sys_get_temp_dir(), 'kourier-source-');
            if ($snapshot === false) {
                throw new RuntimeException('Unable to allocate artifact snapshot.');
            }
            $sources[] = $snapshot;
            $input = Storage::disk($artifact->disk)->readStream($artifact->path);
            if (! is_resource($input)) {
                throw new RuntimeException('Unable to read artifact.');
            }
            try {
                $output = fopen($snapshot, 'wb');
                if ($output === false) {
                    throw new RuntimeException('Unable to open artifact snapshot.');
                }
                try {
                    if (stream_copy_to_stream($input, $output, $artifact->size_bytes + 1) !== $artifact->size_bytes || ! fflush($output)) {
                        throw new RuntimeException('Artifact size mismatch.');
                    }
                } finally {
                    fclose($output);
                }
            } finally {
                fclose($input);
            }
            if ($artifact->checksum !== null && hash_file('sha256', $snapshot) !== $artifact->checksum) {
                throw new RuntimeException('Artifact checksum mismatch.');
            }
            if (! $zip->addFile($snapshot, $this->entryName($item))) {
                throw new RuntimeException('Unable to add artifact.');
            }
        }
        if (! $zip->close()) {
            throw new RuntimeException('Unable to finalize archive.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        $failed = DatasetExport::whereKey($this->export->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed', 'failure_reason' => 'Could not build the package. Check the source files and retry.',
            'path' => null, 'manifest_path' => null, 'completed_at' => null,
        ]);
        if ($failed) {
            Log::error('export.failed', ['export_id' => $this->export->id, 'project_id' => $this->export->project_id, 'error_type' => $exception ? $exception::class : null]);
        }
    }

    private function buildManifest(DatasetExport $export): string
    {
        if ($export->items->isEmpty()) {
            throw new RuntimeException('Cannot export an empty selection.');
        }
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new RuntimeException('Unable to allocate manifest.');
        }
        try {
            $header = ['artifact_id', 'original_filename', 'mime_type', 'size_bytes', 'checksum', 'review_status', 'archive_path'];
            if (fputcsv($handle, $header, escape: '') === false) {
                throw new RuntimeException('Unable to write manifest header.');
            }
            foreach ($export->items as $item) {
                $artifact = $item->artifact;
                if ($artifact->project_id !== $export->project_id) {
                    throw new RuntimeException('Invalid artifact selection.');
                }
                $row = [$artifact->id, $artifact->original_filename, $artifact->mime_type, $artifact->size_bytes,
                    $artifact->checksum, $artifact->review_status, $this->entryName($item)];
                if (fputcsv($handle, $row, escape: '') === false) {
                    throw new RuntimeException('Unable to write manifest entry.');
                }
            }
            $manifest = rewind($handle) ? stream_get_contents($handle) : false;
            if ($manifest === false || $manifest === '') {
                throw new RuntimeException('Unable to read manifest.');
            }

            return $manifest;
        } finally {
            fclose($handle);
        }
    }

    private function entryName(ExportItem $item): string
    {
        return 'artifacts/'.$item->artifact_id.'-'.basename(str_replace('\\', '/', $item->original_filename));
    }
}
