{{-- What can be done with the picked person, or the last change with a way back, held at the bottom of the screen so it is in
     reach on a phone. It goes after the page's content, in the same block. For a page that uses EditsRosterEntries and
     WritesDayNotes. Needs: $picked, $swapsSign and $lastSwap. --}}
@php($notePicked = $this->canWriteNotes() ? $this->notePicked() : null)

@if ($picked !== null)
    <div class="ui-pick" role="region" aria-label="الموظف المختار" wire:key="pick-panel">
        <div class="ui-pick-inner">
            <div class="ui-pick-who">
                <div>
                    <b>{{ $picked['name'] }}</b>
                    <span class="ui-chip kind-{{ $picked['kind'] }}">{{ $picked['state'] }}</span>
                    <span class="ui-muted">{{ $picked['day'] }}</span>
                </div>
                <button type="button" class="ui-step" wire:click="clearSwapFirst" aria-label="إلغاء الاختيار"><x-filament::icon icon="heroicon-m-x-mark" /></button>
            </div>

            @if ($swapsSign)
                <p>اضغط على الموظف الثاني ليأخذ كل منهما نداء الآخر. النوبات لا تتغير.</p>
            @else
                <p class="ui-muted">للتبديل اضغط على موظف آخر، أو انقله إلى:</p>

                <div class="ui-pick-row">
                    @foreach ($picked['targets'] as $target)
                        <button type="button" class="ui-target kind-{{ $target['kind'] }}" wire:click="moveHere(@js($picked['date']), @js($target['shift']), @js($target['off']))">{{ $target['label'] }}</button>
                    @endforeach
                </div>

                @if ($picked['can_leave'] || $picked['can_cover'] || $picked['can_sign'] || $notePicked !== null)
                    <div class="ui-pick-row">
                        @includeWhen($notePicked !== null, 'filament.rosters.note-buttons')
                        @if ($picked['can_leave'])
                            <button type="button" class="ui-target" wire:click="openForPicked('giveLeave')">إعطاء إجازة</button>
                        @endif
                        @if ($picked['can_cover'])
                            <button type="button" class="ui-target" wire:click="openForPicked('suggestCover')">اختيار بديل</button>
                        @endif
                        @if ($picked['can_sign'])
                            <button type="button" class="ui-target" wire:click="startSignSwap">تبديل النداء</button>
                            <button type="button" class="ui-target" wire:click="openForPicked('changeSign')">تغيير النداء</button>
                        @endif
                    </div>
                @endif
            @endif
        </div>
    </div>
@elseif ($notePicked !== null)
    <div class="ui-pick" role="region" aria-label="المختارون للمهمة" wire:key="note-panel">
        <div class="ui-pick-inner">
            <div class="ui-pick-who">
                <div>
                    <b>{{ implode('، ', $notePicked['names']) }}</b>
                    <span class="ui-muted">{{ $notePicked['day'] }}</span>
                </div>
                <button type="button" class="ui-step" wire:click="clearNotePicks" aria-label="إلغاء الاختيار"><x-filament::icon icon="heroicon-m-x-mark" /></button>
            </div>

            <p class="ui-muted">لإعطاء المهمة نفسها لأكثر من موظف اضغط على أسمائهم.</p>

            <div class="ui-pick-row">
                @include('filament.rosters.note-buttons', ['main' => true])
            </div>
        </div>
    </div>
@elseif ($lastSwap !== null)
    <div class="ui-pick is-done" role="status" wire:key="undo-panel">
        <div class="ui-pick-inner">
            <div class="ui-pick-who">
                <div>
                    <b>{{ $lastSwap['title'] }}</b> <span>{{ $lastSwap['label'] }}</span>
                    @if (filled($lastSwap['note'] ?? null))
                        <span class="ui-muted block">{{ $lastSwap['note'] }}</span>
                    @endif
                </div>
                <div class="ui-pick-row">
                    <button type="button" class="ui-target" wire:click="undoLastSwap">تراجع</button>
                    <button type="button" class="ui-step" wire:click="dismissLastSwap" aria-label="إغلاق"><x-filament::icon icon="heroicon-m-x-mark" /></button>
                </div>
            </div>
        </div>
    </div>
@endif
