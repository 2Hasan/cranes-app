{{-- The bar of a page that uses SwapsRosterEntries, fixed to the bottom so the next step is in reach on a phone.
     Needs: $swapFirst, $lastSwap, and $shiftMenu (true adds the roster page's shift and cover buttons). --}}
@if ($swapFirst !== null)
    <div class="fixed inset-x-0 bottom-0 z-40 border-t border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 shadow-lg dark:border-amber-700 dark:bg-amber-900 dark:text-amber-100">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2">
            <span>المختار: {{ $this->swapFirstLabel() }}. اضغط على شخص آخر لتبديل نوبتيهما{{ ($gridMode ?? null) === 'matrix' ? '' : '، أو على «انقل هنا» لنقله لخانة فاضية' }}.</span>
            <div class="flex flex-wrap gap-2">
                @if ($shiftMenu)
                    <button type="button" wire:click="editSwapFirst"
                        class="rounded-lg bg-white px-3 py-2 font-semibold text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white">تعديل النوبة</button>
                    @if ($this->swapFirstCanCover())
                        <button type="button" wire:click="coverSwapFirst"
                            class="rounded-lg bg-white px-3 py-2 font-semibold text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white">بديل</button>
                    @endif
                @endif
                <button type="button" wire:click="clearSwapFirst"
                    class="rounded-lg bg-gray-900 px-3 py-2 font-semibold text-white dark:bg-white dark:text-gray-900">إلغاء</button>
            </div>
        </div>
    </div>
    <div class="h-24"></div>
@elseif ($lastSwap !== null)
    <div class="fixed inset-x-0 bottom-0 z-40 border-t border-teal-300 bg-teal-50 p-3 text-sm text-teal-900 shadow-lg dark:border-teal-700 dark:bg-teal-900 dark:text-teal-100">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2">
            <span>{{ $lastSwap['title'] ?? 'تم التبديل' }}: {{ $lastSwap['label'] }}</span>
            <div class="flex gap-2">
                <button type="button" wire:click="undoLastSwap"
                    class="rounded-lg bg-gray-900 px-3 py-2 font-semibold text-white dark:bg-white dark:text-gray-900">تراجع</button>
                <button type="button" wire:click="dismissLastSwap"
                    class="rounded-lg bg-white px-3 py-2 font-semibold text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white">إغلاق</button>
            </div>
        </div>
    </div>
    <div class="h-24"></div>
@endif
