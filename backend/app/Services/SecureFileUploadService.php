<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

class SecureFileUploadService
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024; // 5 MB
    public const MAX_HERO_BYTES = 10 * 1024 * 1024; // 10 MB
    public const MAX_DOCUMENT_BYTES = 20 * 1024 * 1024; // 20 MB
    public const MAX_BATCH_FILES = 15;

    public const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/jpg'  => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    public const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public const ALLOWED_VIDEO_MIMES = [
        'video/mp4'       => 'mp4',
        'video/webm'      => 'webm',
        'video/quicktime' => 'mov',
    ];

    public const ALLOWED_DOCUMENT_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar',
    ];

    public const ALLOWED_DOCUMENT_MIMES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/zip',
        'application/x-zip-compressed',
        'application/x-rar-compressed',
        'application/vnd.rar',
        'application/octet-stream',
    ];

    /**
     * Validate, decode, resize, and store a raster image as WebP with server-generated filename.
     *
     * @return array{path: string, filename: string, mime_type: string, size: int}
     */
    public static function storeSafeRasterImage(
        UploadedFile $file,
        string $directory,
        string $field = 'image',
        int $maxBytes = self::MAX_IMAGE_BYTES,
        int $maxWidth = 1920,
        string $disk = 'public'
    ): array {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([$field => ['File yang diunggah tidak valid atau rusak.']]);
        }

        if ($file->getSize() > $maxBytes) {
            $maxMb = (int) round($maxBytes / (1024 * 1024));
            throw ValidationException::withMessages([$field => ["Ukuran file tidak boleh melebihi {$maxMb} MB."]]);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $mime = strtolower((string) $file->getMimeType());

        if ($mime === 'image/svg+xml' || $ext === 'svg' || !in_array($ext, self::ALLOWED_IMAGE_EXTENSIONS, true) || !array_key_exists($mime, self::ALLOWED_IMAGE_MIMES)) {
            throw ValidationException::withMessages([$field => ['Format gambar tidak diizinkan. Gunakan JPG, PNG, WebP, atau GIF yang valid.']]);
        }

        $rawBytes = $file->get();
        if (self::containsExecutableSignature($rawBytes)) {
            throw ValidationException::withMessages([$field => ['Konten berkas mengandung skrip berbahaya dan ditolak.']]);
        }

        return self::encodeAndStoreImageBytes($rawBytes, $directory, $field, $maxWidth, $disk);
    }

    /**
     * Validate and store a base64-encoded raster image Data URL safely.
     *
     * @return array{path: string, filename: string, mime_type: string, size: int}
     */
    public static function storeSafeBase64Image(
        string $dataUrl,
        string $directory,
        string $field = 'cover_image',
        int $maxBytes = self::MAX_IMAGE_BYTES,
        int $maxWidth = 1920,
        string $disk = 'public'
    ): array {
        if (!preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,([A-Za-z0-9+\/\r\n]+=*)$/', $dataUrl, $matches)) {
            throw ValidationException::withMessages([$field => ['Format gambar base64 tidak valid atau tidak diizinkan. Gunakan JPG, PNG, WebP, atau GIF.']]);
        }

        $decoded = base64_decode($matches[2], true);
        if ($decoded === false || $decoded === '') {
            throw ValidationException::withMessages([$field => ['Data gambar base64 rusak atau tidak dapat didekode.']]);
        }

        if (strlen($decoded) > $maxBytes) {
            $maxMb = (int) round($maxBytes / (1024 * 1024));
            throw ValidationException::withMessages([$field => ["Ukuran gambar tidak boleh melebihi {$maxMb} MB."]]);
        }

        if (self::containsExecutableSignature($decoded)) {
            throw ValidationException::withMessages([$field => ['Konten gambar mengandung skrip berbahaya dan ditolak.']]);
        }

        $detectedMime = self::detectMimeFromBytes($decoded);
        if ($detectedMime === null || !array_key_exists($detectedMime, self::ALLOWED_IMAGE_MIMES)) {
            throw ValidationException::withMessages([$field => ['Isi berkas bukan gambar raster yang valid (MIME tidak cocok).']]);
        }

        return self::encodeAndStoreImageBytes($decoded, $directory, $field, $maxWidth, $disk);
    }

    /**
     * Validate and store an uploaded video with MIME-derived extension and server-generated filename.
     *
     * @return array{path: string, filename: string, mime_type: string, size: int}
     */
    public static function storeSafeVideo(
        UploadedFile $file,
        string $directory,
        string $field = 'image',
        int $maxBytes = self::MAX_IMAGE_BYTES,
        string $disk = 'public'
    ): array {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([$field => ['File video yang diunggah tidak valid atau rusak.']]);
        }

        if ($file->getSize() > $maxBytes) {
            $maxMb = (int) round($maxBytes / (1024 * 1024));
            throw ValidationException::withMessages([$field => ["Ukuran file tidak boleh melebihi {$maxMb} MB."]]);
        }

        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower($file->getClientOriginalExtension());

        if (!array_key_exists($mime, self::ALLOWED_VIDEO_MIMES)) {
            throw ValidationException::withMessages([$field => ['Format video tidak diizinkan. Gunakan MP4, WebM, atau MOV.']]);
        }

        $safeExt = self::ALLOWED_VIDEO_MIMES[$mime];
        if ($ext !== '' && $ext !== $safeExt) {
            throw ValidationException::withMessages([$field => ['Ekstensi file video tidak sesuai dengan tipe konten sebenarnya.']]);
        }

        $header = substr((string) $file->get(), 0, 1024);
        if (self::containsExecutableSignature($header)) {
            throw ValidationException::withMessages([$field => ['Konten video mengandung skrip berbahaya dan ditolak.']]);
        }

        $filename = Str::uuid()->toString() . '.' . $safeExt;
        $path = $file->storeAs(trim($directory, '/'), $filename, $disk);

        return [
            'path'      => $path,
            'filename'  => $filename,
            'mime_type' => $mime,
            'size'      => (int) $file->getSize(),
        ];
    }

    /**
     * Validate and store a document using a server-generated filename.
     * Internal documents are stored on the private `local` disk; public documents on `public`.
     *
     * @return array{path: string, stored_filename: string, display_filename: string, mime_type: string, size: int, disk: string}
     */
    public static function storeSafeDocument(
        UploadedFile $file,
        string $visibility = 'public',
        string $field = 'file'
    ): array {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([$field => ['Berkas dokumen tidak valid atau rusak.']]);
        }

        if ($file->getSize() > self::MAX_DOCUMENT_BYTES) {
            throw ValidationException::withMessages([$field => ['Ukuran dokumen maksimal 20 MB.']]);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $mime = strtolower((string) $file->getMimeType());

        if (!in_array($ext, self::ALLOWED_DOCUMENT_EXTENSIONS, true)) {
            throw ValidationException::withMessages([$field => ['Ekstensi dokumen tidak diizinkan.']]);
        }

        if (!in_array($mime, self::ALLOWED_DOCUMENT_MIMES, true)) {
            throw ValidationException::withMessages([$field => ['Tipe konten dokumen tidak valid atau tidak sesuai dengan ekstensi.']]);
        }

        $headBytes = substr((string) $file->get(), 0, 2048);
        if (self::containsExecutableSignature($headBytes)) {
            throw ValidationException::withMessages([$field => ['Dokumen terindikasi mengandung skrip berbahaya dan ditolak.']]);
        }

        $disk = $visibility === 'internal' ? 'local' : 'public';
        $storedFilename = Str::uuid()->toString() . '.' . $ext;
        $path = $file->storeAs('documents', $storedFilename, $disk);

        return [
            'path'             => $path,
            'stored_filename'  => $storedFilename,
            'display_filename' => self::sanitizeDisplayFilename($file->getClientOriginalName(), $ext),
            'mime_type'        => $mime,
            'size'             => (int) $file->getSize(),
            'disk'             => $disk,
        ];
    }

    /**
     * Safely delete a file within an explicit directory prefix on a given storage disk.
     * Prevents directory traversal (`..`) and cross-directory arbitrary deletions.
     */
    public static function safeDeleteDiskPath(?string $storedPath, string $allowedPrefix, string $disk = 'public'): bool
    {
        $relative = self::extractSafeRelativePath($storedPath, $allowedPrefix);
        if ($relative === null) {
            return false;
        }

        if (Storage::disk($disk)->exists($relative)) {
            return Storage::disk($disk)->delete($relative);
        }

        return false;
    }

    /**
     * Extract and validate a single-level relative storage path under `$allowedPrefix`.
     */
    public static function extractSafeRelativePath(?string $storedPath, string $allowedPrefix): ?string
    {
        if (empty($storedPath)) {
            return null;
        }

        if (str_contains($storedPath, '..') || str_contains($storedPath, '\\') || str_contains($storedPath, "\0")) {
            return null;
        }

        $normalized = $storedPath;
        if (str_starts_with($normalized, '/storage/')) {
            $normalized = substr($normalized, 9);
        } elseif (str_starts_with($normalized, 'storage/')) {
            $normalized = substr($normalized, 8);
        }

        $normalized = ltrim($normalized, '/');
        $prefix = trim($allowedPrefix, '/');

        if (!preg_match('#^' . preg_quote($prefix, '#') . '/[A-Za-z0-9._-]+$#', $normalized)) {
            return null;
        }

        return $normalized;
    }

    /**
     * Validate any single-folder relative path inside storage (no traversal).
     */
    public static function isSafeRelativePath(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }

        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0") || str_contains($path, '://')) {
            return false;
        }

        return (bool) preg_match('#^[A-Za-z0-9/_.-]+$#', ltrim($path, '/'));
    }

    /**
     * Sanitize a display filename for safe storage and Content-Disposition headers.
     */
    public static function sanitizeDisplayFilename(string $originalName, string $fallbackExt = 'bin'): string
    {
        $clean = basename(str_replace(['\\', "\0", "\r", "\n", '"'], ['', '', '', '', ''], $originalName));
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $clean) ?? '');

        if ($clean === '' || $clean === '.' || $clean === '..') {
            return 'document.' . $fallbackExt;
        }

        return Str::limit($clean, 200, '');
    }

    /**
     * Decode bytes with GD and re-encode to strip polyglot payloads and EXIF/script metadata.
     *
     * @return array{path: string, filename: string, mime_type: string, size: int}
     */
    private static function encodeAndStoreImageBytes(
        string $rawBytes,
        string $directory,
        string $field,
        int $maxWidth,
        string $disk
    ): array {
        try {
            $manager = new ImageManager(new Driver());
            $image = $manager->decode($rawBytes);

            if ($image->width() > $maxWidth) {
                $image->scale($maxWidth);
            }

            $encoded = (string) $image->encode(new WebpEncoder(80, true));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([$field => ['Berkas gambar rusak atau bukan gambar raster yang valid.']]);
        }

        $filename = Str::uuid()->toString() . '.webp';
        $path = trim($directory, '/') . '/' . $filename;

        Storage::disk($disk)->put($path, $encoded);

        return [
            'path'      => $path,
            'filename'  => $filename,
            'mime_type' => 'image/webp',
            'size'      => strlen($encoded),
        ];
    }

    private static function detectMimeFromBytes(string $bytes): ?string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($bytes);

        return is_string($mime) ? strtolower($mime) : null;
    }

    private static function containsExecutableSignature(string $bytes): bool
    {
        $sample = ltrim(substr($bytes, 0, 2048));

        return (bool) preg_match('/<\?(php|=)|\<\s*(script|svg|html|iframe|object|embed)\b/i', $sample);
    }
}
