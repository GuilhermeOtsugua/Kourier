<div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_21rem]">
    @if ($poll)
        <span wire:poll.5s class="sr-only">Refreshing active jobs</span>
    @endif
    <section class="min-w-0 space-y-3" aria-label="Artifacts">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold">Artifacts <span class="text-zinc-500">{{ $artifacts->total() }}</span></h2>
            @if ($artifacts->isNotEmpty())
                @php($approved = $artifacts->getCollection()->where('review_status', 'approved')->pluck('id')->map(fn ($id) => (string) $id)->values())
                <button type="button" class="cursor-pointer text-sm font-medium text-emerald-700 hover:underline dark:text-emerald-300"
                    x-on:click="$wire.selected = [...$wire.selected.filter(id => !@js(array_map('strval', $artifacts->getCollection()->modelKeys())).includes(id)), ...@js($approved)]">
                    Select approved on this page
                </button>
            @endif
        </div>
        @forelse ($artifacts as $artifact)
            <article wire:key="artifact-{{ $artifact->id }}" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="flex items-center justify-between gap-3">
                    <label class="flex min-w-0 items-center gap-3 font-medium">
                        <input type="checkbox" wire:model="selected" value="{{ $artifact->id }}" class="size-4 shrink-0 accent-emerald-600">
                        <span class="break-all">{{ $artifact->original_filename }}</span>
                    </label>
                    <flux:button size="sm" variant="ghost" :href="route('artifacts.download', [$team, $project, $artifact])">Download</flux:button>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs text-zinc-600 dark:text-zinc-400">
                    <x-dataset-status :status="$artifact->review_status" />
                    <x-dataset-status :status="$artifact->processing_status" prefix="Preview: " />
                    <span>{{ $artifact->mime_type }} · {{ number_format($artifact->size_bytes) }} bytes</span>
                    @isset($artifact->preview_metadata['line_count'])
                        <span>· {{ number_format($artifact->preview_metadata['line_count']) }} {{ Str::plural('line', $artifact->preview_metadata['line_count']) }}</span>
                    @endisset
                </div>
                @if ($artifact->processing_status === 'failed')
                    <p class="text-sm">Preview unavailable. Check the file and upload a fresh copy if needed.</p>
                @endif
                <div class="flex flex-wrap gap-2 text-xs">
                    @foreach ($artifact->labels as $label)
                        <span class="rounded bg-zinc-100 px-2 py-1 dark:bg-zinc-800">{{ $label->key }}: {{ $label->value }}</span>
                    @endforeach
                </div>
                <details class="text-sm" wire:ignore.self>
                    <summary class="cursor-pointer font-medium">Review and label</summary>
                    <form class="mt-3 grid gap-3 sm:grid-cols-2" method="POST" action="{{ route('artifact-labels.store', [$team, $project, $artifact]) }}">
                        @csrf
                        <flux:input name="key" label="Label" required />
                        <flux:input name="value" label="Value" required />
                        <label>Review status
                            <select class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white p-2 dark:bg-zinc-900" name="review_status">
                                @foreach (['pending', 'approved', 'rejected'] as $status)
                                    <option value="{{ $status }}" @selected($artifact->review_status === $status)>{{ ucfirst($status) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <flux:button class="self-end" type="submit">Save review</flux:button>
                    </form>
                </details>
            </article>
        @empty
            <p class="text-sm text-zinc-500">Upload a file to start your dataset.</p>
        @endforelse
        {{ $artifacts->links() }}
    </section>
    <aside class="min-w-0 space-y-4">
        <form class="space-y-4 rounded-xl border border-emerald-600/30 bg-emerald-500/5 p-5" method="POST" action="{{ route('exports.store', [$team, $project]) }}">
            @csrf
            <h2 class="font-semibold">Build a package</h2>
            <p class="text-sm"><span x-text="$wire.selected.length">0</span> selected across all pages</p>
            <template x-for="id in $wire.selected" :key="id">
                <input type="hidden" name="artifact_ids[]" :value="id">
            </template>
            <flux:input name="name" wire:model="packageName" label="Export name" placeholder="Training set" required maxlength="255" />
            <p class="text-xs text-zinc-600 dark:text-zinc-400">Up to {{ config('kourier.export.max_items') }} files · {{ Illuminate\Support\Number::fileSize(config('kourier.export.max_bytes')) }} total. All selected files are included, regardless of review status.</p>
            <div class="flex items-center gap-3">
                <flux:button type="submit" variant="primary" x-bind:disabled="!$wire.selected.length" wire:loading.attr="disabled">Request export</flux:button>
                <button type="button" class="cursor-pointer text-sm hover:underline" x-on:click="$wire.selected = []">Clear</button>
            </div>
        </form>
        <h2 class="font-semibold">Exports <span class="text-zinc-500">{{ $exports->total() }}</span></h2>
        @forelse ($exports as $export)
            <article wire:key="export-{{ $export->id }}" class="space-y-2 rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                <h3 class="break-words font-medium">{{ $export->name }}</h3>
                <div class="flex items-center gap-2"><x-dataset-status :status="$export->status" /> {{ $export->items_count }} {{ Str::plural('artifact', $export->items_count) }}</div>
                @if ($export->status === 'completed')
                    <flux:button size="sm" :href="route('exports.download', [$team, $project, $export])">Download ZIP</flux:button>
                @elseif ($export->status === 'failed')
                    <p>Check that the source files are available before retrying.</p>
                    @can('export', $project)
                        <form method="POST" action="{{ route('exports.retry', [$team, $project, $export]) }}">
                            @csrf
                            <flux:button type="submit" size="sm">Retry export</flux:button>
                        </form>
                    @endcan
                @endif
            </article>
        @empty
            <p class="text-sm text-zinc-500">Your ZIP packages will appear here.</p>
        @endforelse
        {{ $exports->links() }}
    </aside>
</div>
