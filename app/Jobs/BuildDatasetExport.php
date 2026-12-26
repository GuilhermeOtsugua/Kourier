<?php

namespace App\Jobs;

use App\Models\DatasetExport;
use App\Models\ExportItem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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
        $export = $this->export->fresh(['items.artifact']);
        if (! $export || ! in_array($export->status, ['queued', 'processing'], true)) {
            return;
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

        try {
            $this->buildArchive($export, $manifest, $tempZip);
            $contents = file_get_contents($tempZip);
            if ($contents === false || $contents === '') {
                throw new RuntimeException('Unable to read archive.');
            }

            try {
                if (! $disk->put($manifestPath, $manifest) || ! $disk->put($zipPath, $contents)
                    || $disk->size($manifestPath) !== strlen($manifest) || $disk->size($zipPath) !== strlen($contents)) {
                    throw new RuntimeException('Unable to publish export files.');
                }
            } catch (Throwable $exception) {
                $disk->deleteDirectory($directory);
                throw $exception;
            }

            $published = DatasetExport::whereKey($export->id)->where('status', 'processing')->update([
                'status' => 'completed', 'disk' => $diskName, 'path' => $zipPath,
                'manifest_path' => $manifestPath, 'completed_at' => now(),
            ]);
            if (! $published) {
                $disk->deleteDirectory($directory);
            }
        } finally {
            unlink($tempZip);
        }
    }

    private function buildArchive(DatasetExport $export, string $manifest, string $path): void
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
            $contents = Storage::disk($artifact->disk)->get($artifact->path);
            if ($contents === null || strlen($contents) !== $artifact->size_bytes) {
                throw new RuntimeException('Missing or incomplete artifact.');
            }
            if ($artifact->checksum !== null && hash('sha256', $contents) !== $artifact->checksum) {
                throw new RuntimeException('Artifact checksum mismatch.');
            }
            if (! $zip->addFromString($this->entryName($item), $contents)) {
                throw new RuntimeException('Unable to add artifact.');
            }
        }
        if (! $zip->close()) {
            throw new RuntimeException('Unable to finalize archive.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        DatasetExport::whereKey($this->export->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed', 'failure_reason' => 'Could not build the package. Check the source files and retry.',
            'path' => null, 'manifest_path' => null, 'completed_at' => null,
        ]);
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
