<?php

namespace App\Http\Controllers;

use App\Models\LeaveAttachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a leave attachment to someone allowed to see it: the people who approve leave, and the employee who
 * submitted the request. The file sits on the private disk and is never served by a public URL.
 */
class LeaveAttachmentController extends Controller
{
    public function download(Request $request, LeaveAttachment $attachment): StreamedResponse
    {
        $user = $request->user();
        $leaveRequest = $attachment->request()->with('employee')->firstOrFail();
        $isOwner = $user !== null && $leaveRequest->employee->user_id !== null
            && (int) $leaveRequest->employee->user_id === (int) $user->getKey();

        abort_unless($user !== null && ($user->can('leave.approve') || $isOwner), 403);
        abort_unless(Storage::disk('local')->exists($attachment->path), 404);

        return Storage::disk('local')->download($attachment->path, $attachment->original_name);
    }
}
