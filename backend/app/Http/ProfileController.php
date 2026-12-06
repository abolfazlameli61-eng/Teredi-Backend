<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class ProfileController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function getProfile(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $requestedUserId = trim((string) ($_GET['user_id'] ?? ''));
        if ($requestedUserId !== '' && $requestedUserId !== $user['id']) {
            $stmt = $this->pdo->prepare(
                'SELECT id, username, display_name, bio, avatar_media_id, is_verified, created_at
                 FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1'
            );
            $stmt->execute(['id' => $requestedUserId]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT id, username, display_name, phone, bio, avatar_media_id, is_verified, created_at
                 FROM users WHERE id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $user['id']]);
        }
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$profile) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }
        Response::success(['profile' => $profile]);
    }

    public function updateProfile(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $allowed = ['username', 'display_name', 'bio'];
        if (!$body || array_diff(array_keys($body), $allowed)) {
            Response::error('VALIDATION_ERROR', 'Only username, display_name and bio can be updated.', 422);
            return;
        }

        $current = $this->pdo->prepare('SELECT username, display_name, bio FROM users WHERE id = :id LIMIT 1');
        $current->execute(['id' => $user['id']]);
        $profile = $current->fetch(PDO::FETCH_ASSOC);
        if (!$profile) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }

        $username = array_key_exists('username', $body) ? strtolower(trim((string) $body['username'])) : $profile['username'];
        $displayName = array_key_exists('display_name', $body) ? trim((string) $body['display_name']) : $profile['display_name'];
        $bio = array_key_exists('bio', $body) ? trim((string) $body['bio']) : $profile['bio'];

        if (!preg_match('/^[a-z][a-z0-9_]{2,31}$/', $username)) {
            Response::error('INVALID_USERNAME', 'Username must be 3–32 characters, start with a letter, and contain only lowercase letters, numbers or underscores.', 422);
            return;
        }
        if ($displayName === '' || mb_strlen($displayName) > 80 || mb_strlen($bio) > 160) {
            Response::error('VALIDATION_ERROR', 'Display name is required (max 80 characters) and bio must be at most 160 characters.', 422);
            return;
        }

        $update = $this->pdo->prepare(
            'UPDATE users SET username = :username, display_name = :display_name, bio = :bio,
             updated_at = UTC_TIMESTAMP(6) WHERE id = :id'
        );
        try {
            $update->execute([
                'username' => $username,
                'display_name' => $displayName,
                'bio' => $bio,
                'id' => $user['id'],
            ]);
        } catch (\PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::error('USERNAME_TAKEN', 'This username is already in use.', 409);
                return;
            }
            throw $exception;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, username, display_name, phone, bio, avatar_media_id, is_verified, created_at
             FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $user['id']]);
        Response::success(['profile' => $stmt->fetch(PDO::FETCH_ASSOC), 'updated' => true]);
    }

    public function uploadAvatar(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $file = $_FILES['avatar'] ?? null;
        if (!is_array($file)) {
            Response::error('UPLOAD_REQUIRED', 'A profile image file named avatar is required.', 422);
            return;
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                Response::error('PAYLOAD_TOO_LARGE', 'The avatar exceeds the server upload limit.', 413);
            } else {
                Response::error('UPLOAD_FAILED', 'The avatar upload did not complete successfully.', 422);
            }
            return;
        }
        if (!is_uploaded_file((string) $file['tmp_name']) || (int) $file['size'] < 1 || (int) $file['size'] > 5 * 1024 * 1024) {
            Response::error('INVALID_UPLOAD', 'Image must be a valid upload no larger than 5 MB.', 422);
            return;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file((string) $file['tmp_name']);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $image = @getimagesize((string) $file['tmp_name']);
        if (!isset($extensions[$mime]) || !$image || (int) $image[0] > 6000 || (int) $image[1] > 6000 || ((int) $image[0] * (int) $image[1]) > 16000000) {
            Response::error('INVALID_IMAGE', 'Only valid JPEG, PNG or WebP images up to 6000×6000 are accepted.', 422);
            return;
        }

        $root = dirname(__DIR__, 2) . '/storage/uploads/avatars';
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            Response::error('UPLOAD_STORAGE_UNAVAILABLE', 'Image storage is unavailable.', 503);
            return;
        }

        $mediaId = bin2hex(random_bytes(16));
        $fileName = $mediaId . '.' . $extensions[$mime];
        $relativeKey = 'avatars/' . $user['id'] . '/' . $fileName;
        $userDirectory = $root . '/' . $user['id'];
        if (!is_dir($userDirectory) && !mkdir($userDirectory, 0750, true) && !is_dir($userDirectory)) {
            Response::error('UPLOAD_STORAGE_UNAVAILABLE', 'Image storage is unavailable.', 503);
            return;
        }
        [$destination, $storedExtension, $mime, $storedWidth, $storedHeight] = $this->optimizeAvatarUpload(
            (string) $file['tmp_name'],
            $mime,
            $userDirectory,
            $mediaId,
            $extensions[$mime],
            (int) $image[0],
            (int) $image[1]
        );
        if ($destination === null) return;
        $originalName = $this->safeAvatarFileName((string) ($file['name'] ?? 'avatar'));
        $fileName = pathinfo($originalName, PATHINFO_FILENAME) . '.' . $storedExtension;
        $relativeKey = 'avatars/' . $user['id'] . '/' . basename($destination);

        $oldMediaId = null;

        try {
            $this->pdo->beginTransaction();
            $account = $this->pdo->prepare(
                'SELECT storage_quota_bytes, avatar_media_id
                 FROM users WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
            );
            $account->execute(['id' => $user['id']]);
            $accountRow = $account->fetch(PDO::FETCH_ASSOC);
            if (!$accountRow) {
                $this->pdo->rollBack();
                @unlink($destination);
                Response::error('ACCOUNT_NOT_FOUND', 'Account is unavailable.', 404);
                return;
            }
            $oldMediaId = $accountRow['avatar_media_id'];
            $usage = $this->pdo->prepare(
                'SELECT COALESCE(SUM(size_bytes), 0) FROM media_files
                 WHERE owner_id = :owner AND (:old_media_null = 1 OR id <> :old_media_id)'
            );
            $usage->execute([
                'owner' => $user['id'],
                'old_media_null' => $oldMediaId === null ? 1 : 0,
                'old_media_id' => $oldMediaId ?? '',
            ]);
            $usedBytes = (int) $usage->fetchColumn();
            $newSize = (int) filesize($destination);
            if ($usedBytes + $newSize > (int) $accountRow['storage_quota_bytes']) {
                $this->pdo->rollBack();
                @unlink($destination);
                Response::error('STORAGE_QUOTA_EXCEEDED', 'Your storage quota has been reached.', 413, [
                    'used_bytes' => $usedBytes,
                    'quota_bytes' => (int) $accountRow['storage_quota_bytes'],
                    'requested_bytes' => $newSize,
                ]);
                return;
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO media_files
                 (id, owner_id, storage_key, file_name, mime_type, media_type, size_bytes, width, height, created_at)
                 VALUES (:id, :owner, :storage, :name, :mime, \'avatar\', :size, :width, :height, UTC_TIMESTAMP(6))'
            );
            $insert->execute([
                'id' => $mediaId,
                'owner' => $user['id'],
                'storage' => $relativeKey,
                'name' => $fileName,
                'mime' => $mime,
                'size' => (int) filesize($destination),
                'width' => $storedWidth,
                'height' => $storedHeight,
            ]);
            $update = $this->pdo->prepare('UPDATE users SET avatar_media_id = :media, updated_at = UTC_TIMESTAMP(6) WHERE id = :id');
            $update->execute(['media' => $mediaId, 'id' => $user['id']]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            @unlink($destination);
            throw $exception;
        }

        if (is_string($oldMediaId) && $oldMediaId !== '' && $oldMediaId !== $mediaId) {
            $this->deleteOldAvatar($oldMediaId, $user['id']);
        }
        Response::success(['avatar_media_id' => $mediaId, 'avatar_url' => '/api/v1/media?id=' . rawurlencode($mediaId)]);
    }

    public function serveMedia(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $id = trim((string) ($_GET['id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT storage_key, mime_type, size_bytes FROM media_files
             WHERE id = :id AND media_type = \'avatar\' LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $media = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$media) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }
        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        $path = $base ? realpath($base . '/' . $media['storage_key']) : false;
        if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
            Response::error('MEDIA_NOT_FOUND', 'Media not found.', 404);
            return;
        }
        header('Content-Type: ' . $media['mime_type']);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }

    private function safeAvatarFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);
        return mb_substr($name !== '' ? $name : 'avatar', 0, 160);
    }

    private function optimizeAvatarUpload(
        string $temporaryPath,
        string $sourceMime,
        string $directory,
        string $mediaId,
        string $sourceExtension,
        int $width,
        int $height
    ): array {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            $destination = $directory . '/' . $mediaId . '.' . $sourceExtension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store profile image.', 500);
                return [null, $sourceExtension, $sourceMime, $width, $height];
            }
            return [$destination, $sourceExtension, $sourceMime, $width, $height];
        }

        $contents = file_get_contents($temporaryPath);
        $source = $contents !== false ? @imagecreatefromstring($contents) : false;
        if ($source === false) {
            Response::error('INVALID_IMAGE', 'The profile image could not be decoded.', 422);
            return [null, $sourceExtension, $sourceMime, $width, $height];
        }

        $scale = min(1, 512 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            imagedestroy($source);
            Response::error('IMAGE_PROCESSING_FAILED', 'Profile image optimization is unavailable.', 503);
            return [null, $sourceExtension, $sourceMime, $width, $height];
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($source);

        if (function_exists('imagewebp')) {
            $extension = 'webp';
            $mime = 'image/webp';
            $destination = $directory . '/' . $mediaId . '.webp';
            $saved = imagewebp($canvas, $destination, 78);
        } elseif ($sourceMime === 'image/jpeg' && function_exists('imagejpeg')) {
            $extension = 'jpg';
            $mime = 'image/jpeg';
            $destination = $directory . '/' . $mediaId . '.jpg';
            $saved = imagejpeg($canvas, $destination, 80);
        } elseif ($sourceMime === 'image/png' && function_exists('imagepng')) {
            $extension = 'png';
            $mime = 'image/png';
            $destination = $directory . '/' . $mediaId . '.png';
            $saved = imagepng($canvas, $destination, 8);
        } else {
            imagedestroy($canvas);
            $destination = $directory . '/' . $mediaId . '.' . $sourceExtension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store profile image.', 500);
                return [null, $sourceExtension, $sourceMime, $width, $height];
            }
            return [$destination, $sourceExtension, $sourceMime, $width, $height];
        }

        imagedestroy($canvas);
        if (!$saved) {
            @unlink($destination);
            Response::error('IMAGE_PROCESSING_FAILED', 'Profile image could not be optimized.', 500);
            return [null, $sourceExtension, $sourceMime, $width, $height];
        }
        if ((int) filesize($destination) >= (int) filesize($temporaryPath)) {
            @unlink($destination);
            $destination = $directory . '/' . $mediaId . '.' . $sourceExtension;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                Response::error('UPLOAD_FAILED', 'Unable to store original profile image.', 500);
                return [null, $sourceExtension, $sourceMime, $width, $height];
            }
            return [$destination, $sourceExtension, $sourceMime, $width, $height];
        }
        return [$destination, $extension, $mime, $targetWidth, $targetHeight];
    }

    private function deleteOldAvatar(string $mediaId, string $ownerId): void
    {
        $stmt = $this->pdo->prepare('SELECT storage_key FROM media_files WHERE id = :id AND owner_id = :owner AND media_type = \'avatar\'');
        $stmt->execute(['id' => $mediaId, 'owner' => $ownerId]);
        $key = $stmt->fetchColumn();
        if (!$key) return;
        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        $path = $base ? realpath($base . '/' . $key) : false;
        if ($base && $path && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) @unlink($path);
        $delete = $this->pdo->prepare('DELETE FROM media_files WHERE id = :id AND owner_id = :owner');
        $delete->execute(['id' => $mediaId, 'owner' => $ownerId]);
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
