@props(['status', 'prefix' => ''])
@php
    $tone = match ($status) {
        'ready', 'completed', 'approved' => 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
        'rejected', 'failed' => 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200',
        'pending' => 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
        default => 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200',
    };
@endphp
<span class="inline-flex rounded-full px-2 py-1 text-xs font-medium {{ $tone }}">{{ $prefix }}{{ ucfirst($status) }}</span>
