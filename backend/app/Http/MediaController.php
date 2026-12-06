<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use App\Services\MediaAccessPolicy;
use PDO;
use Throwable;

final class MediaController
{
    private PDO $pdo;
    private AuthService $auth;

    private const IMAGE_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const VOICE_TYPES = [
        'audio/ogg' => 'ogg',
        'audio/webm' => 'webm',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/x-m4a' => 'm4a',
        'audio/3gpp' => '3gp',
    ];

    private const FILE_TYPES = [
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/octet-stream' => 'bin',
        'application/x-7z-compressed' => '7z',
        'application/vnd.rar' => 'rar',
        'application/x-rar-compressed' => 'rar',
        'application/rtf' => 'rtf',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function upload(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            Response::error('UPLOAD_REQUIRED', 'A file named file is required.', 422);
            return;
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                Response::error('PAYLOAD_TOO_LARGE', 'The uploaded file exceeds the server upload limit.', 413);
            } else {
                Response::error('UPLOAD_FAILED', 'The file upload did not complete successfully.', 422);
            }
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        if (!is_uploaded_file((string) ($file['tmp_name'] ?? '')) || $size < 1) {
            Response::error('INVALID_UPLOAD', 'The uploaded file is invalid.', 422);
            return;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file((string) $file['tmp_name']);
        if (!is_string($mime)) {
            Response::error('INVALID_MEDIA_TYPE', 'The file type could not be identified.', 415);
            return;
        }

        if (isset(self::IMAGE_TYPES[$mime])) {
            $mediaType = 'image';
            $maxBytes = 10 * 1024 * 1024;
        } elseif (isset(self::VOICE_TYPES[$mime])) {
            $mediaType = 'voice';
            $maxBytes = 20 * 1024 * 1024;
        } elseif (isset(self::FILE_TYPES[$mime])) {
            $mediaType = 'file';
            $maxBytes = 25 * 1024 * 1024;
        } else {
            Response::error('UNSUPPORTED_MEDIA_TYPE', 'This image, audio or document format is not supported.', 415);
            return;
        }

        if ($size > $maxBytes) {
            Response::error('PAYLOAD_TOO_LARGE', 'The uploaded file exceeds the allowed size for this media type.', 413);
            return;
        }

        $durationMs = null;
        if ($mediaType === 'voice' && isset($_POST['duration_ms'])) {
            $rawDuration = (string) $_POST['duration_ms'];
            if (!preg_match('/^[0-9]{1,7}$/', $rawDuration)
                || (int) $rawDuration < 100 || (int) $rawDuration > 3600000) {
                Response::error('VALIDATION_ERROR', 'Voice duration must be between 100 and 3600000 milliseconds.', 422);
                return;
            }
            $durationMs = (int) $rawDuration;
        }

        $mediaId = bin2hex(random_bytes(16));
        $root = dirname(__DIR__, 2) . '/storage/uploads/messages/' . $user['id'];
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            Response::error('UPLOAD_STORAGE_UNAVAILABLE', 'Media storage is unavailable.', 503);
            return;
        }

        $extension = $mediaType === 'image' ? self::IMAGE_TYPES[$mime]
            : ($mediaType === 'voice' ? self::VOICE_TYPES[$mime] : self::FILE_TYPES[$mime]);
        $storedMime = $mime;
        $width = null;
        $height = null;
        $destination = $root . '/' . $mediaId . '.' . $extension;

        if ($mediaType === 'image') {
            $imageInfo = @getimagesize((string) $file['tmp_name']);
            if (!$imageInfo || (int) $imageInfo[0] < 1 || (int) $imageInfo[1] < 1
                || (int) $imageInfo[0] > 6000 || (int) $imageInfo[1] > 6000
                || ((int) $imageInfo[0] * (int) $imageInfo[1]) > 16000000) {
                Response::error('INVALID_IMAGE', 'Images must be valid and no larger than 6000×6000 pixels.', 422);
                return;
            }
            $width = (int) $imageInfo[0];
            $height = (int) $imageInfo[1];
            [$destination, $extension, $storedMime, $width, $height] = $this->storeOptimizedImage(
                (string) $file['tmp_name'],
                $mime,
                $root,
                $mediaId,
                $width,
                $height
            );
        } elseif (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
            Response::error('UPLOAD_FAILED', 'Unable to store the uploaded file.', 500);
            return;
        }

        $storedSize = (int) filesize($destination);
        $fileName = $this->safeFileName((string) ($file['name'] ?? ($mediaId . '.' . $extension)));
        if ($fileName === '') $fileName = $mediaId . '.' . $extension;
        if ($mediaType === 'image' && strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== $extension) {
            $fileName = pathinfo($fileName, PATHINFO_FILENAME) . '.' . $extension;
        }

        try {
            // Lock the account row so concurrent uploads cannot exceed the storage quota.
            $this->pdo->beginTransaction();
            $quotaQuery = $this->pdo->prepare(
                'SELECT storage_quota_bytes FROM users WHERE id = :user AND deleted_at IS NULL FOR UPDATE'
            );
            $quotaQuery->execute(['user' => $user['id']]);
            $quotaBytes = $quotaQuery->fetchColumn();
            if ($quotaBytes === false) {
                $this->pdo->rollBack();
                @unlink($destination);
                Response::error('ACCOUNT_NOT_FOUND', 'Account is unavailable.', 404);
                return;
            }
            $usageQuery = $this->pdo->prepare('SELECT COALESCE(SUM(size_bytes), 0) FROM media_files WHERE owner_id = :user');
            $usageQuery->execute(['user' => $user['id']]);
            $usedBytes = (int) $usageQuery->fetchColumn();
            if ($usedBytes + $storedSize > (int) $quotaBytes) {
                $this->pdo->rollBack();
                @unlink($destination);
                Response::error('STORAGE_QUOTA_EXCEEDED', 'Your storage quota has been reached.', 413, [
                    'used_bytes' => $usedBytes,
                    'quota_bytes' => (int) $quotaBytes,
                    'requested_bytes' => $storedSize,
                ]);
                return;
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO media_files
                 (id, owner_id, storage_key, file_name, mime_type, media_type, size_bytes, width, height, duration_ms, created_at)
                 VALUES (:id, :owner, :storage, :name, :mime, :type, :size, :width, :height, :duration, UTC_TIMESTAMP(6))'
            );
            $insert->execute([
                'id' => $mediaId,
                'owner' => $user['id'],
                'storage' => 'messages/' . $user['id'] . '/' . basename($destination),
                'name' => $fileName,
                'mime' => $storedMime,
                'type' => $mediaType,
                'size' => $storedSize,
                'width' => $width,
                'height' => $height,
                'duration' => $durationMs,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            @unlink($destination);
            throw $exception;
        }

        try { $this->cleanupOrphanMedia(); } catch (Throwable $cleanupError) { error_log('[media-cleanup] Cleanup skipped: ' . get_class($cleanupError)); }

        Response::success([
            'media_id' => $mediaId,
            'media_type' => $mediaType,
            'file_name' => $fileName,
            'mime_type' => $storedMime,
            'size_bytes' => $storedSize,
            'width' => $width,
            'height' => $height,
            'duration_ms' => $durationMs,
            'media_url' => '/api/v1/media?id=' . rawurlencode($mediaId),
        ], 201);
    }

    public function serve(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $id = trim((string) ($_GET['id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, owner_id, storage_key, file_name, mime_type, media_type
             FROM media_files WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $media = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$media) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }

        $accessPolicy = new MediaAccessPolicy($this->pdo);
        if (!$accessPolicy->canView(
            (string) $media['id'],
            (string) $media['owner_id'],
            (string) $media['media_type'],
            (string) $user['id']
        )) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }

        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        $path = $base ? realpath($base . '/' . $media['storage_key']) : false;
        if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }

        $inline = in_array($media['media_type'], ['avatar', 'image', 'voice'], true);
        $name = $this->safeFileName((string) $media['file_name']);
        header('Content-Type: ' . $media['mime_type']);
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
            . "; filename*=UTF-8''" . rawurlencode($name));
        if ((string) $media['media_type'] === 'avatar') {
            // Profile avatars are intentionally public and can be cached.
            header('Cache-Control: public, max-age=3600');
        } else {
            // Membership can be revoked while the browser is still open; do not
            // leave private chat files available from a stale local HTTP cache.
            header('Cache-Control: private, no-store, max-age=0');
        }
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }

    private function cleanupOrphanMedia(): void
    {
        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        if ($base === false) return;

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->query(
                'SELECT mf.id, mf.storage_key
                 FROM media_files mf
                 WHERE mf.media_type IN (\'image\', \'voice\', \'file\', \'avatar\')
                   AND mf.created_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)
                   AND NOT EXISTS (
                       SELECT 1 FROM messages m
                       WHERE m.media_id = mf.id AND m.deleted_at IS NULL
                   )
                   AND NOT EXISTS (SELECT 1 FROM chats c WHERE c.photo_media_id = mf.id)
                   AND NOT EXISTS (SELECT 1 FROM users u WHERE u.avatar_media_id = mf.id)
                 ORDER BY mf.created_at ASC LIMIT 20 FOR UPDATE'
            );
            $orphans = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($orphans) {
                $delete = $this->pdo->prepare('DELETE FROM media_files WHERE id = :id');
                foreach ($orphans as $orphan) {
                    $delete->execute(['id' => $orphan['id']]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        foreach ($orphans ?? [] as $orphan) {
            $path = realpath($base . '/' . (string) $orphan['storage_key']);
            if ($path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function storeOptimizedImage(
        string $temporaryPath,
        string $sourceMime,
        string $directory,
        string $mediaId,
        int $width,
        int $height
    ): array {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            $extension = self::IMAGE_TYPES[$sourceMime];
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store the uploaded image.', 500);
                exit;
            }
            return [$destination, $extension, $sourceMime, $width, $height];
        }

        $contents = file_get_contents($temporaryPath);
        $source = $contents !== false ? @imagecreatefromstring($contents) : false;
        if ($source === false) {
            Response::error('INVALID_IMAGE', 'The uploaded image could not be decoded.', 422);
            exit;
        }

        $scale = min(1, 1920 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            imagedestroy($source);
            Response::error('IMAGE_PROCESSING_FAILED', 'Image optimization is unavailable.', 503);
            exit;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($source);

        if (function_exists('imagewebp')) {
            $extension = 'webp';
            $mime = 'image/webp';
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            $saved = imagewebp($canvas, $destination, 80);
        } elseif ($sourceMime === 'image/jpeg' && function_exists('imagejpeg')) {
            $extension = 'jpg';
            $mime = 'image/jpeg';
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            $saved = imagejpeg($canvas, $destination, 82);
        } elseif ($sourceMime === 'image/png' && function_exists('imagepng')) {
            $extension = 'png';
            $mime = 'image/png';
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            $saved = imagepng($canvas, $destination, 8);
        } else {
            imagedestroy($canvas);
            $extension = self::IMAGE_TYPES[$sourceMime];
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store the uploaded image.', 500);
                exit;
            }
            return [$destination, $extension, $sourceMime, $width, $height];
        }

        imagedestroy($canvas);
        if (!$saved) {
            @unlink($destination);
            Response::error('IMAGE_PROCESSING_FAILED', 'The image could not be optimized.', 500);
            exit;
        }
        if ((int) filesize($destination) >= (int) filesize($temporaryPath)) {
            @unlink($destination);
            $extension = self::IMAGE_TYPES[$sourceMime];
            $mime = $sourceMime;
            $destination = $directory . '/' . $mediaId . '.' . $extension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store the original image.', 500);
                exit;
            }
            return [$destination, $extension, $mime, $width, $height];
        }
        return [$destination, $extension, $mime, $targetWidth, $targetHeight];
    }

    private function safeFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);
        return mb_substr($name, 0, 180);
    }

    private function authenticatedUser(): ?array
    {
        $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = trim((string) ($headers['Authorization'] ?? ''));
        }
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', $header, $matches)) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }
        $user = $this->auth->authenticateAccessToken($matches[1]);
        if ($user === null) Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
        return $user;
    }
}
