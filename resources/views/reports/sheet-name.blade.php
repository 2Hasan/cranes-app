{{-- A name on the printed sheet. Under it, each on its own line: that they cover or what day off of theirs was cut, then
     their task that day. A cut and a task each have a colour, and with both the task keeps its own inside the cell.
     Needs: $cell (or null). Takes $span, the columns it covers, $width and $size (see sheet-style). The lines keep their
     size inline: the PDF maker drops a block's style in a cell. --}}
@php($isCut = isset($cell['cut']))
@php($tags = implode('، ', array_filter([($cell['cover'] ?? false) ? 'تغطية' : null, $cell['cut'] ?? null])))
@php($small = 'font-size: '.(12 * ($size ?? 1)).'px; font-weight: ')
<td class="{{ $isCut ? 'name cut' : (isset($cell['note']) ? 'name noted' : 'name') }}" colspan="{{ $span ?? 1 }}" @isset($width) style="width: {{ $width }}" @endisset>{{ $cell['name'] ?? '' }}@if ($tags !== '')<br><span class="tag" style="{{ $small }}{{ $isCut ? 'bold; color: #0b3354' : 'normal' }}">{{ $tags }}</span>@endif @isset($cell['note'])<br><span style="{{ $small }}normal{{ $isCut ? '; background-color: #fff27a' : '' }}">{!! nl2br(e($cell['note'])) !!}</span>@endisset</td>
