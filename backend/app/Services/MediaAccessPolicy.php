<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

final class MediaAccessPolicy
{
    public function __construct(private PDO $pdo)
    {
    }

    public function canView(
        string $mediaId,
        string $ownerId,
        string $mediaType,
        string $viewerId
    ): bool {
        // Profile avatars are intentionally public throughout Teredi.
        if ($mediaType === 'avatar') return true;

        // A deleted message must not keep a media object artificially linked.
        $linked = $this->pdo->prepare(
            'SELECT 1 FROM messages WHERE media_id = :message_media AND deleted_at IS NULL
             UNION ALL
             SELECT 1 FROM chats WHERE photo_media_id = :chat_media
             LIMIT 1'
        );
        $linked->execute(['message_media' => $mediaId, 'chat_media' => $mediaId]);
        if (!$linked->fetchColumn()) {
            return hash_equals($ownerId, $viewerId);
        }

        // Linked media follows the visibility of the resource that references it.
        // An uploader who has since left a private chat does not retain access.
        $access = $this->pdo->prepare(
            'SELECT 1 FROM messages m
             INNER JOIN chats c ON c.id = m.chat_id
             LEFT JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = :message_user
             LEFT JOIN channels ch ON ch.chat_id = m.chat_id
             WHERE m.media_id = :message_media AND m.deleted_at IS NULL
               AND (cm.user_id IS NOT NULL OR (c.type = \'channel\' AND ch.visibility = \'public\'))
             UNION ALL
             SELECT 1 FROM chats c
             LEFT JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :chat_user
             LEFT JOIN channels ch ON ch.chat_id = c.id
             WHERE c.photo_media_id = :chat_media
               AND (cm.user_id IS NOT NULL OR (c.type = \'channel\' AND ch.visibility = \'public\'))
             LIMIT 1'
        );
        $access->execute([
            'message_media' => $mediaId,
            'message_user' => $viewerId,
            'chat_media' => $mediaId,
            'chat_user' => $viewerId,
        ]);
        return (bool) $access->fetchColumn();
    }
}
