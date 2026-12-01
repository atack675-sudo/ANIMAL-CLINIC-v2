<?php

function appointment_record_status_history(
    PDO $pdo,
    int $appointmentId,
    ?string $previousStatus,
    string $newStatus,
    int $userId,
    ?string $reason
): void {
    $historyStatement = $pdo->prepare(
        'SELECT history_id
         FROM AppointmentStatusHistory
         WHERE appointment_id = ? AND previous_status <=> ? AND new_status = ?
           AND changed_by_user_id = ?
         ORDER BY history_id DESC
         LIMIT 1 FOR UPDATE'
    );
    $historyStatement->execute([$appointmentId, $previousStatus, $newStatus, $userId]);
    $historyId = $historyStatement->fetchColumn();
    if ($historyId) {
        $pdo->prepare('UPDATE AppointmentStatusHistory SET reason = ? WHERE history_id = ?')
            ->execute([$reason, (int) $historyId]);
        return;
    }

    $pdo->prepare(
        'INSERT INTO AppointmentStatusHistory
            (appointment_id, previous_status, new_status, changed_by_user_id, reason)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$appointmentId, $previousStatus, $newStatus, $userId, $reason]);
}
