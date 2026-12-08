<?php

namespace App\Http\Controllers;

use App\Enums\BahanStatus;
use App\Models\AuditLog;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\User;
use App\Services\BahanStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Muat turun pukal (ZIP) semua bahan Diluluskan bagi satu event, distrim terus dari storage. */
class BahanZipController extends Controller
{
    public function __invoke(Request $request, BahanStorage $storage, string $id): StreamedResponse|JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = Event::query()->visibleTo($me)->find($id);
        $items = $event
            ? Bahan::query()->where('event_id', $event->id)->where('status', BahanStatus::Diluluskan->value)->orderBy('tarikh')->get()
            : collect();
        if (! $event || $items->isEmpty()) {
            return response()->json(['error' => 'not_found', 'message' => 'Tiada bahan diluluskan untuk event ini.'], 404);
        }

        AuditLog::record($me->id, 'bahan.zip', 'event', $event->id, ['nama' => $event->nama, 'bil' => $items->count()]);
        foreach ($items as $b) {
            $b->recordAccess($me, 'zip');
        }

        $zipName = Str::slug(Str::limit($event->nama, 80, '')).'-bahan.zip';

        return response()->stream(function () use ($items, $storage) {
            @set_time_limit(0);
            // Media sudah dimampatkan: STORE (tanpa mampatan) lebih pantas & jimat CPU.
            $zip = new ZipStream(sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::STORE, defaultEnableZeroHeader: true);
            $used = [];
            foreach ($items as $b) {
                $name = $b->downloadName();
                $base = pathinfo($name, PATHINFO_FILENAME);
                $ext = pathinfo($name, PATHINFO_EXTENSION);
                for ($i = 2; isset($used[strtolower($name)]); $i++) {
                    $name = "{$base} ({$i}).{$ext}";
                }
                $used[strtolower($name)] = true;

                $stream = $storage->readStream($b->storage_key);
                $zip->addFileFromStream(fileName: $name, stream: $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                flush();
            }
            $zip->finish();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$zipName.'"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
