<ul class="space-y-2">
    @forelse ($attachments as $attachment)
        <li>
            <a href="{{ route('leave-attachments.download', $attachment) }}" class="text-primary-600 underline" target="_blank" rel="noopener">{{ $attachment->original_name }}</a>
        </li>
    @empty
        <li class="text-gray-500">لا توجد مرفقات.</li>
    @endforelse
</ul>
