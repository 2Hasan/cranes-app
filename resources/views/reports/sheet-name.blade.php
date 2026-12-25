{{-- A name on the printed sheet, marked and with the task under it when there is one that day. Needs: $cell (or null).
     Takes $span, the columns it covers. The note keeps its size inline: the PDF maker drops a block's style in a cell. --}}
<td class="{{ isset($cell['note']) ? 'name noted' : 'name' }}" colspan="{{ $span ?? 1 }}">{{ $cell['name'] ?? '' }}@if ($cell['cover'] ?? false) <span class="tag">تغطية</span>@endif @isset($cell['note'])<br><span style="font-size: 11px; font-weight: normal">{!! nl2br(e($cell['note'])) !!}</span>@endisset</td>
