<x-layouts::app :title="$project->name">
    <div class="mx-auto max-w-6xl space-y-6">
        <div>
            <a class="text-sm text-zinc-500 hover:underline" href="{{ route('projects.index', $team) }}" wire:navigate>&larr; Dataset projects</a>
            <h1 class="mt-3 text-2xl font-semibold tracking-tight">{{ $project->name }}</h1>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $project->description }}</p>
        </div>
        @if ($errors->any())
            <div role="alert" class="rounded-xl border border-red-400 p-4 text-sm">{{ $errors->first() }}</div>
        @endif
        <form class="flex flex-wrap items-end gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" method="POST" action="{{ route('artifacts.store', [$team, $project]) }}" enctype="multipart/form-data">
            @csrf
            <div class="min-w-0 flex-1 basis-64">
                <flux:input type="file" name="artifact" label="Private artifact · up to 50 MiB" required />
            </div>
            <flux:button type="submit" variant="primary">Upload artifact</flux:button>
        </form>
        <livewire:project-workspace :project="$project" />
    </div>
</x-layouts::app>
