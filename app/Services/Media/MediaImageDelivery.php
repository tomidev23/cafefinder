<?php

namespace App\Services\Media;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MediaImageDelivery
{
    public function response(
        Request $request,
        string $diskName,
        string $objectKey,
        int $sizeBytes,
        string $identity,
        CarbonImmutable $lastModified,
        bool $isPublic,
        string $filename,
    ): StreamedResponse|Response {
        try {
            $disk = Storage::disk($diskName);
            $exists = $disk->exists($objectKey);
        } catch (Throwable $exception) {
            Log::warning('Managed image could not be opened for delivery.', [
                'disk' => $diskName,
                'object_key_hash' => hash('sha256', $objectKey),
                'exception' => $exception::class,
            ]);

            abort(503);
        }

        abort_unless($exists, 404);

        try {
            $stream = $request->isMethod('HEAD') ? null : $disk->readStream($objectKey);
        } catch (Throwable $exception) {
            Log::warning('Managed image stream could not be opened for delivery.', [
                'disk' => $diskName,
                'object_key_hash' => hash('sha256', $objectKey),
                'exception' => $exception::class,
            ]);

            abort(503);
        }

        abort_unless($request->isMethod('HEAD') || is_resource($stream), 404);

        $etag = '"'.hash('sha256', $identity.':'.$sizeBytes.':'.$lastModified->getTimestamp()).'"';
        $cacheControl = $isPublic
            ? 'public, max-age=0, must-revalidate'
            : 'private, no-store, max-age=0';
        $headers = [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) $sizeBytes,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
            'Last-Modified' => $lastModified->toRfc7231String(),
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];
        $response = response()->stream(function () use ($stream): void {
            if (! is_resource($stream)) {
                return;
            }

            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, Response::HTTP_OK, $headers);

        if ($response->isNotModified($request)) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            return $response;
        }

        return $response;
    }
}
