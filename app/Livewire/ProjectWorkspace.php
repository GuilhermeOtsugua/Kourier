<?php

namespace App\Livewire;

use App\Models\Project;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithPagination;

class ProjectWorkspace extends Component
{
    use WithPagination;

    public Project $project;

    /** @var list<string> */
    public array $selected = [];

    public string $packageName = '';

    public function render(): View
    {
        Gate::authorize('view', $this->project);
        $artifacts = $this->project->artifacts()->with('labels')->latest('id')->paginate(10, pageName: 'files');
        $exports = $this->project->exports()->withCount('items')->latest('id')->paginate(5, pageName: 'packages');
        $active = ['queued', 'processing'];

        return view('livewire.project-workspace', [
            'team' => $this->project->team,
            'artifacts' => $artifacts,
            'exports' => $exports,
            'poll' => $artifacts->getCollection()->whereIn('processing_status', $active)->isNotEmpty()
                || $exports->getCollection()->whereIn('status', $active)->isNotEmpty(),
        ]);
    }
}
