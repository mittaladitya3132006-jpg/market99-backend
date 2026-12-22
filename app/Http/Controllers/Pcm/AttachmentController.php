<?php

namespace App\Http\Controllers\Pcm;

use App\Exceptions\PcmException;
use App\Services\Pcm\AccessService;
use App\Services\Pcm\LineStatus;
use App\Services\Pcm\SettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AttachmentController extends PcmController
{
    public function __construct(private AccessService $access, private SettingService $settings) {}

    /** Multiple files per line; mobile camera photos allowed (jpg/png) and PDFs. */
    public function upload(Request $request, int $id)
    {
        $user = $this->user($request);
        $line = $this->access->line($id);
        $this->access->assertOwnStore($user, (int) $line->STORE_ID);
        $context = $request->input('context', 'ENTRY');
        $allowed = $line->LINE_STATUS === LineStatus::DRAFT
            || ($line->LINE_STATUS === LineStatus::QUERY && $context === 'QUERY_REPLY')
            || ($line->LINE_STATUS === LineStatus::PENDING && ! $line->FIRST_ACTION_DONE);
        if (! $allowed) {
            throw new PcmException('ATTACH_LOCKED', 'Attachments cannot be changed at this stage');
        }
        $request->validate([
            'files'   => 'required|array|min:1|max:20',
            'files.*' => 'file|mimes:' . $this->settings->get('ATTACHMENT_TYPES', 'jpg,jpeg,png,pdf')
                         . '|max:' . $this->settings->int('ATTACHMENT_MAX_KB', 5120),
            'context' => 'nullable|in:ENTRY,QUERY_REPLY',
        ]);

        $disk = config('pcm.attachment_disk');
        $saved = [];
        foreach ($request->file('files') as $file) {
            $path = $file->storeAs("pcm/{$line->STORE_ID}/{$line->LINE_ID}", Str::uuid() . '.' . $file->extension(), $disk);
            $saved[] = DB::table('PCM_ATTACHMENT')->insertGetId([
                'LINE_ID' => $id, 'FILE_NAME' => mb_substr($file->getClientOriginalName(), 0, 200), 'FILE_PATH' => $path,
                'MIME_TYPE' => $file->getMimeType(), 'FILE_SIZE_KB' => (int) ceil($file->getSize() / 1024),
                'CONTEXT' => $context, 'UPLOADED_BY' => $user->USER_ID,
            ]);
        }

        return $this->ok(['attachment_ids' => $saved], 201);
    }

    public function download(Request $request, int $id)
    {
        $a = DB::table('PCM_ATTACHMENT')->where('ATTACHMENT_ID', $id)->where('IS_DELETED', 0)->first() ?? throw PcmException::notFound();
        $line = $this->access->line((int) $a->LINE_ID);
        $this->access->assertCanView($this->user($request), (int) $line->STORE_ID);

        return Storage::disk(config('pcm.attachment_disk'))->response($a->FILE_PATH, $a->FILE_NAME);
    }

    public function delete(Request $request, int $id)
    {
        $a = DB::table('PCM_ATTACHMENT')->where('ATTACHMENT_ID', $id)->where('IS_DELETED', 0)->first() ?? throw PcmException::notFound();
        $line = $this->access->line((int) $a->LINE_ID);
        $this->access->assertOwnStore($this->user($request), (int) $line->STORE_ID);
        if (! ($line->LINE_STATUS === LineStatus::DRAFT || ($line->LINE_STATUS === LineStatus::PENDING && ! $line->FIRST_ACTION_DONE))) {
            throw new PcmException('ATTACH_LOCKED', 'Attachments cannot be removed at this stage');
        }
        DB::table('PCM_ATTACHMENT')->where('ATTACHMENT_ID', $id)->update(['IS_DELETED' => 1]);

        return $this->ok(true);
    }
}
