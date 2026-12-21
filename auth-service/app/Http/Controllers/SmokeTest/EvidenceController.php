<?php

namespace App\Http\Controllers\SmokeTest;

use App\Http\Requests\SmokeTest\SmokeRequest;
use App\Models\SmokeTest\SmokeAttachment;
use App\Models\SmokeTest\SmokeItem;
use App\Models\SmokeTest\SmokeResult;
use App\Services\ImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EvidenceController extends SmokeController
{
    private function target(int $id, int $version): SmokeResult
    {
        $item = SmokeItem::findOrFail(SmokeResult::findOrFail($id)->item_id);
        $current = $this->workflow->current($item->run_id, $item->id, $version);
        abort_if($current->id !== $id, 409, 'Previous attempts are read-only.');

        return $current;
    }

    public function comment(SmokeRequest $request, int $result)
    {
        return DB::transaction(function () use ($request, $result) {
            $current = $this->target($result, $request->integer('version'));
            $comment = $current->comments()->create(['user_id' => $request->user()->id, 'body' => $request->validated('body')]);
            $this->audit('result.commented', 'result', $result, ['comment_id' => $comment->id]);

            return $this->respond($comment, 201);
        });
    }

    public function upload(SmokeRequest $request, int $result, ImageService $images)
    {
        try {
            $bytes = $images->convertToWebp($request->file('screenshot'));
        } catch (\InvalidArgumentException) {
            $bytes = null;
        }
        if (! $bytes) {
            throw ValidationException::withMessages(['screenshot' => 'Use a valid PNG or JPEG screenshot.']);
        }
        $path = 'smoke-tests/'.Str::uuid().'.webp';
        try {
            return DB::transaction(function () use ($request, $result, $path, $bytes) {
                $current = $this->target($result, $request->integer('version'));
                $digest = hash('sha256', $bytes);
                abort_if($current->attachments()->where('digest', $digest)->exists(), 409, 'Screenshot already attached.');
                abort_unless(Storage::disk('local')->put($path, $bytes, 'private'), 500, 'Could not save screenshot.');
                $attachment = $current->attachments()->create(['path' => $path, 'digest' => $digest, 'user_id' => $request->user()->id]);
                $this->audit('result.attached', 'result', $result, ['attachment_id' => $attachment->id]);

                return $this->respond($attachment, 201);
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
    }

    public function download(SmokeRequest $request, int $attachment)
    {
        $record = SmokeAttachment::findOrFail($attachment);
        abort_unless(preg_match('~\Asmoke-tests/([a-f0-9-]{36})\.webp\z~i', $record->path, $match) && Str::isUuid($match[1]), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($record->path), 404);
        $this->audit('attachment.downloaded', 'attachment', $attachment);

        return $disk->download($record->path, "screenshot-$attachment.webp", [
            'Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
