<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/database.php';

/** Create one deduplicated notification for a specific user. */
function notification_send(PDO $pdo, int $userId, string $category, string $title, string $message, ?string $link, string $eventKey): bool
{
    try {
        $st = $pdo->prepare(
            'INSERT IGNORE INTO Notifications (user_id, category, title, message, link, event_key)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $userId,
            mb_substr($category, 0, 30),
            mb_substr($title, 0, 120),
            mb_substr($message, 0, 255),
            $link,
            mb_substr($eventKey, 0, 120),
        ]);
        return $st->rowCount() > 0;
    } catch (Throwable $ex) {
        error_log('Notification send failed: ' . $ex->getMessage());
        return false;
    }
}

function notification_send_users(PDO $pdo, array $userIds, string $category, string $title, string $message, ?string $link, string $eventKey): int
{
    $sent = 0;
    foreach (array_values(array_unique(array_map('intval', $userIds))) as $userId) {
        if ($userId > 0 && notification_send($pdo, $userId, $category, $title, $message, $link, $eventKey)) {
            $sent++;
        }
    }
    return $sent;
}

function notification_role_users(PDO $pdo, string $role): array
{
    $st = $pdo->prepare("SELECT user_id FROM Users WHERE `role` = ? AND status = 'active'");
    $st->execute([$role]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function notification_frontdesk_users(PDO $pdo): array
{
    $st = $pdo->query(
        "SELECT u.user_id
         FROM Users u
         WHERE u.`role` = 'staff' AND u.status = 'active'
           AND NOT EXISTS (
               SELECT 1 FROM Staff s
               WHERE s.staff_id = u.staff_id AND LOWER(TRIM(s.role)) = 'groomer'
           )"
    );
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function notification_owner_users(PDO $pdo, int $ownerId): array
{
    $st = $pdo->prepare("SELECT user_id FROM Users WHERE `role` = 'client' AND owner_id = ? AND status = 'active'");
    $st->execute([$ownerId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function notification_vet_users(PDO $pdo, ?int $vetId): array
{
    if (!$vetId) {
        return [];
    }
    $st = $pdo->prepare("SELECT user_id FROM Users WHERE `role` = 'vet' AND vet_id = ? AND status = 'active'");
    $st->execute([$vetId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function notification_audience_filter_sql(): string
{
    return "
        NOT (
            u.`role` = 'staff'
            AND EXISTS (
                SELECT 1 FROM Staff s
                WHERE s.staff_id = u.staff_id AND LOWER(TRIM(s.role)) = 'groomer'
            )
            AND (
                COALESCE(n.link, '') LIKE 'vet/%'
                OR (
                    n.category = 'appointment'
                    AND CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED) > 0
                    AND EXISTS (
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED)
                          AND COALESCE(s.service_category, '') <> 'Grooming & Hygiene'
                    )
                    AND NOT EXISTS (
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED)
                          AND s.service_category = 'Grooming & Hygiene'
                    )
                )
            )
        )
        AND NOT (
            u.`role` = 'vet'
            AND (
                COALESCE(n.link, '') LIKE 'staff/groomer/%'
                OR (
                    n.category = 'appointment'
                    AND CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED) > 0
                    AND EXISTS (
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED)
                          AND s.service_category = 'Grooming & Hygiene'
                    )
                    AND NOT EXISTS (
                        SELECT 1
                        FROM AppointmentServices aps
                        JOIN Services s ON s.service_id = aps.service_id
                        WHERE aps.appointment_id = CAST(SUBSTRING_INDEX(COALESCE(n.event_key, ''), '_', -1) AS UNSIGNED)
                          AND COALESCE(s.service_category, '') <> 'Grooming & Hygiene'
                    )
                )
            )
        )
    ";
}

function notification_unread_count(PDO $pdo, int $userId): int
{
    $st = $pdo->prepare(
        'SELECT COUNT(*)
         FROM Notifications n
         JOIN Users u ON u.user_id = n.user_id
         WHERE n.user_id = ? AND n.is_read = 0 AND ' . notification_audience_filter_sql()
    );
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

function notification_recent(PDO $pdo, int $userId, int $limit = 8): array
{
    $limit = max(1, min(50, $limit));
    $st = $pdo->prepare(
        'SELECT n.notification_id, n.category, n.title, n.message, n.link, n.is_read, n.created_at
         FROM Notifications n
         JOIN Users u ON u.user_id = n.user_id
         WHERE n.user_id = ? AND ' . notification_audience_filter_sql() . '
         ORDER BY n.created_at DESC, n.notification_id DESC LIMIT ' . (int) $limit
    );
    $st->execute([$userId]);
    return $st->fetchAll();
}

function notification_mark_read(PDO $pdo, int $userId, int $notificationId): void
{
    $pdo->prepare(
        'UPDATE Notifications SET is_read = 1, read_at = NOW()
         WHERE notification_id = ? AND user_id = ?'
    )->execute([$notificationId, $userId]);
}

function notification_mark_all_read(PDO $pdo, int $userId): void
{
    $pdo->prepare(
        'UPDATE Notifications SET is_read = 1, read_at = NOW()
         WHERE user_id = ? AND is_read = 0'
    )->execute([$userId]);
}
