<x-filament-widgets::widget>
    @php
        $requiredSteps = collect($steps)->where('required', true);
        $doneCount = $requiredSteps->where('done', true)->count();
        $nextIndex = collect($steps)->search(fn (array $step): bool => ! $step['done']);
    @endphp

    <x-filament::section collapsible>
        <x-slot name="heading">
            خطوات البدء
        </x-slot>

        <x-slot name="description">
            أنجزت {{ $doneCount }} من {{ $requiredSteps->count() }} خطوات أساسية. تختفي هذه البطاقة بعد إكمالها.
        </x-slot>

        <ol class="grid gap-3 md:grid-cols-2">
            @foreach ($steps as $index => $step)
                <li>
                    <a href="{{ $step['url'] }}"
                        class="flex items-start gap-3 rounded-lg border p-3 transition hover:bg-gray-50 dark:hover:bg-white/5 {{ $index === $nextIndex ? 'border-primary-500 ring-1 ring-primary-500' : 'border-gray-200 dark:border-white/10' }}">
                        @if ($step['done'])
                            <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 h-5 w-5 shrink-0 text-success-600" />
                        @elseif ($index === $nextIndex)
                            <x-filament::icon icon="heroicon-o-arrow-right-circle" class="mt-0.5 h-5 w-5 shrink-0 text-primary-600" />
                        @else
                            <x-filament::icon icon="heroicon-o-clock" class="mt-0.5 h-5 w-5 shrink-0 text-gray-400" />
                        @endif

                        <span class="min-w-0">
                            <span class="block font-semibold {{ $step['done'] ? 'text-gray-500' : '' }}">
                                {{ $step['label'] }}
                                @unless ($step['required'])
                                    <span class="text-xs font-normal text-gray-500">(اختياري)</span>
                                @endunless
                            </span>
                            <span class="block text-sm text-gray-500">{{ $step['hint'] }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ol>
    </x-filament::section>
</x-filament-widgets::widget>
