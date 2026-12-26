<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDatasetExportRequest;
use App\Jobs\BuildDatasetExport;
use App\Models\Artifact;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DatasetExportController extends Controller
{
    /**
     * Store a dataset export request for selected artifacts.
     */
    public function store(StoreDatasetExportRequest $request, Team $current_team, Project $project): RedirectResponse
    {
        abort_unless($project->team_id === $current_team->id, 404);

        $validated = $request->validated();
        $artifactIds = $request->collect('artifact_ids')
            ->map(fn (mixed $artifactId): int => (int) $artifactId)
            ->unique()
            ->values();

        $export = DB::transaction(function () use ($project, $request, $validated, $artifactIds) {
            $artifacts = $project->artifacts()->whereIn('id', $artifactIds)->orderBy('id')->get();
            if ($artifacts->count() !== $artifactIds->count()) {
                throw ValidationException::withMessages(['artifact_ids' => 'Select files from this project.']);
            }
            if ($artifacts->sum('size_bytes') > config('kourier.export.max_bytes')) {
                throw ValidationException::withMessages(['artifact_ids' => 'This package exceeds the export size limit. Select fewer files.']);
            }

            $export = $project->exports()->create([
                'requested_by_id' => $request->user()->id,
                'name' => $validated['name'],
                'status' => 'queued',
            ]);

            $artifacts->each(fn (Artifact $artifact) => $export->items()->create([
                'artifact_id' => $artifact->id,
                'original_filename' => $artifact->original_filename,
            ]));

            AuditEvent::recordForRequest($request, 'export.requested', $project, $export, [
                'name' => $export->name,
                'artifact_count' => $artifacts->count(),
            ]);

            return $export;
        });

        BuildDatasetExport::dispatch($export);

        return redirect()->route('projects.show', [$current_team, $project]);
    }
}
