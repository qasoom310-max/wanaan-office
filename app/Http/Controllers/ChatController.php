<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\MessageFile;
use App\Office\Channels;
use App\Office\ChatPoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends Controller
{
    /** Open a file from a chat the person may read. */
    public function file(Request $request, MessageFile $file): StreamedResponse
    {
        $message = $file->message;
        $allowed = match (true) {
            $message->channel === Message::EVERYONE => $message->owner_id === null,
            Channels::isBossOnly($message->channel) => $message->owner_id === null && $request->user()->isBoss(),
            default => $message->owner_id === $request->user()->id,
        };
        abort_unless($allowed, 404);

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $file->mime,
            // Shown in the browser (pictures, PDF) but never run as a page.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
            'X-Content-Type-Options' => 'nosniff',
        ], $file->isImage() || $file->isPdf() ? 'inline' : 'attachment');
    }

    /**
     * Save the message first, then let the right agent work on it. A message counts as
     * sent only once it is saved; nothing that happens to the agent can lose it.
     */
    public function store(Request $request, ChatPoster $poster): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'string', 'max:60'],
            'body' => ['nullable', 'string', 'max:8000', 'required_without:files'],
            'files' => ['nullable', 'array', 'max:'.MessageFile::PER_MESSAGE],
            'files.*' => ['file', 'mimes:'.MessageFile::ACCEPT, 'max:'.MessageFile::MAX_KB],
        ], ['files.*.mimes' => 'Pictures, PDF, Excel, CSV or text files only.', 'files.*.max' => 'Each file can be at most 10 MB.']);

        $posted = $poster->post($request->user(), $data['channel'], (string) ($data['body'] ?? ''), array_values($request->file('files', [])));

        return response()->json(['id' => $posted['message']->id]);
    }
}
