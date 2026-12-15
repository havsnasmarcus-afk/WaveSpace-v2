<?php
declare(strict_types=1);

/** Something the user may not do (not their locker, locker not active, …). The message is safe to show. */
final class SessionDenied extends RuntimeException
{
}

/**
 * Simulated locker hardware (SPEC US8). A "session" starts when the user opens the locker and ends when they close it.
 * Safe against double clicks, refreshes and two tabs: the database allows only one open session per locker
 * (partial unique index), and close only changes a session that is still open.
 */
final class LockerSessionService
{
    private const COLS = "s.id, s.subscription_id, s.user_id,
        to_char(s.opened_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS opened_at,
        to_char(s.closed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS closed_at";

    /**
     * Opens the locker. Opening an already open locker returns that same session (no second row).
     * @return array{session: array, changed: bool}
     */
    public static function open(PDO $pdo, int $subscriptionId, int $userId): array
    {
        $own = self::ownedSubscription($pdo, $subscriptionId, $userId);
        if ($own['status'] !== 'active') {
            throw new SessionDenied('This locker is not active any more, so it cannot be opened.');
        }
        $st = $pdo->prepare('INSERT INTO locker_sessions (subscription_id, user_id) VALUES (:s, :u)
                             ON CONFLICT (subscription_id) WHERE closed_at IS NULL DO NOTHING RETURNING id');
        $st->execute([':s' => $subscriptionId, ':u' => $userId]);
        $changed = $st->fetchColumn() !== false;
        return ['session' => self::openSession($pdo, $subscriptionId), 'changed' => $changed];
    }

    /**
     * Closes the locker and ends the session. Closing twice returns the session that was just closed (no change).
     * @return array{session: array, changed: bool}
     */
    public static function close(PDO $pdo, int $subscriptionId, int $userId): array
    {
        self::ownedSubscription($pdo, $subscriptionId, $userId);
        $st = $pdo->prepare('UPDATE locker_sessions SET closed_at = NOW()
                             WHERE subscription_id = :s AND user_id = :u AND closed_at IS NULL RETURNING id');
        $st->execute([':s' => $subscriptionId, ':u' => $userId]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            return ['session' => self::find($pdo, (int) $id), 'changed' => true];
        }
        $last = $pdo->prepare('SELECT id FROM locker_sessions WHERE subscription_id = :s AND user_id = :u ORDER BY opened_at DESC, id DESC LIMIT 1');
        $last->execute([':s' => $subscriptionId, ':u' => $userId]);
        $lastId = $last->fetchColumn();
        if ($lastId === false) {
            throw new SessionDenied('This locker is not open.');
        }
        return ['session' => self::find($pdo, (int) $lastId), 'changed' => false];
    }

    /** The open session of a locker, or null when it is closed. */
    public static function openSession(PDO $pdo, int $subscriptionId): ?array
    {
        $st = $pdo->prepare('SELECT ' . self::COLS . ' FROM locker_sessions s WHERE s.subscription_id = :s AND s.closed_at IS NULL');
        $st->execute([':s' => $subscriptionId]);
        return self::shape($st->fetch() ?: null);
    }

    public static function find(PDO $pdo, int $sessionId): ?array
    {
        $st = $pdo->prepare('SELECT ' . self::COLS . ' FROM locker_sessions s WHERE s.id = :id');
        $st->execute([':id' => $sessionId]);
        return self::shape($st->fetch() ?: null);
    }

    /**
     * Session history of one user, newest first, with the reflection and its Writy status (for "My locker").
     * @return array<int, array[]> keyed by subscription id
     */
    public static function history(PDO $pdo, int $userId): array
    {
        $st = $pdo->prepare('SELECT ' . self::COLS . ",
                    r.id AS r_id, r.title AS r_title, r.body AS r_body,
                    t.writy_status, t.continue_url, t.used_at IS NOT NULL AS sent
                FROM locker_sessions s
                LEFT JOIN reflections r ON r.session_id = s.id
                LEFT JOIN LATERAL (SELECT writy_status, continue_url, used_at FROM writy_transfers
                                   WHERE reflection_id = r.id
                                   ORDER BY (writy_status = 'imported') DESC, (used_at IS NOT NULL) DESC, id DESC LIMIT 1) t ON TRUE
                WHERE s.user_id = :u ORDER BY s.opened_at DESC, s.id DESC LIMIT 100");
        $st->execute([':u' => $userId]);
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $session = self::shape($row);
            $session['reflection'] = $row['r_id'] === null ? null : [
                'id'           => (int) $row['r_id'],
                'title'        => $row['r_title'],
                'body'         => $row['r_body'],
                'writy_status' => $row['writy_status'] === 'imported' ? 'imported' : ($row['sent'] ? 'sent' : 'not_sent'),
                'continue_url' => $row['writy_status'] === 'imported' ? $row['continue_url'] : null,
            ];
            $out[(int) $row['subscription_id']][] = $session;
        }
        return $out;
    }

    /** @return array{status: string} the subscription, if it belongs to the user */
    private static function ownedSubscription(PDO $pdo, int $subscriptionId, int $userId): array
    {
        $st = $pdo->prepare('SELECT status FROM subscriptions WHERE id = :s AND user_id = :u');
        $st->execute([':s' => $subscriptionId, ':u' => $userId]);
        $row = $st->fetch();
        if (!$row) {
            throw new SessionDenied('That locker does not belong to you.');
        }
        return $row;
    }

    private static function shape(?array $r): ?array
    {
        if ($r === null) {
            return null;
        }
        return [
            'id' => (int) $r['id'], 'subscription_id' => (int) $r['subscription_id'],
            'opened_at' => $r['opened_at'], 'closed_at' => $r['closed_at'], 'is_open' => $r['closed_at'] === null,
        ];
    }
}
