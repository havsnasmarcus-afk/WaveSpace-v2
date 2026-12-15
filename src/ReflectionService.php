<?php
declare(strict_types=1);

/** An error of the public reflections API, with its HTTP status and machine-readable code. */
final class ApiProblem extends RuntimeException
{
    public int $status;
    public string $errorCode;

    public function __construct(int $status, string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
}

/**
 * Reflections after a surf session (SPEC US9) and their transfer to Writy (integration flow, docs/integration.md).
 *  - Always saved in WaveSpace first, so nothing is lost if Writy is down.
 *  - "Save to Writy" creates a random one-time token (stored only as a SHA-256 hash, valid 10 minutes).
 *  - Writy fetches the reflection with our API key + that token; the token is burnt in the same SQL statement
 *    that checks it, so two simultaneous requests can never both succeed.
 */
final class ReflectionService
{
    public const TOKEN_TTL_MINUTES = 10;
    public const MAX_TITLE = 200;
    public const MAX_BODY = 20000;

    /**
     * Creates or updates the reflection of a CLOSED session that belongs to the user.
     * @return array{errors: string[], reflection: ?array}
     */
    public static function save(PDO $pdo, int $userId, int $sessionId, string $title, string $body): array
    {
        $title = trim($title);
        $body  = trim($body);
        $errors = [];
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            $errors[] = 'Give your reflection a title (max ' . self::MAX_TITLE . ' characters).';
        }
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            $errors[] = 'Write something about your session (max ' . self::MAX_BODY . ' characters).';
        }
        $st = $pdo->prepare('SELECT closed_at IS NOT NULL AS closed FROM locker_sessions WHERE id = :id AND user_id = :u');
        $st->execute([':id' => $sessionId, ':u' => $userId]);
        $session = $st->fetch();
        if (!$session) {
            $errors[] = 'That session does not belong to you.';
        } elseif (!$session['closed']) {
            $errors[] = 'Close your locker first – the reflection is for after your session.';
        }
        if (!$errors && self::importedForSession($pdo, $sessionId)) {
            $errors[] = 'This reflection is already in Writy – continue writing it there.';
        }
        if ($errors) {
            return ['errors' => $errors, 'reflection' => null];
        }
        $st = $pdo->prepare('INSERT INTO reflections (session_id, user_id, title, body) VALUES (:s, :u, :t, :b)
                             ON CONFLICT (session_id) DO UPDATE SET title = EXCLUDED.title, body = EXCLUDED.body, updated_at = NOW()
                             WHERE reflections.user_id = EXCLUDED.user_id
                             RETURNING id, title, body');
        $st->execute([':s' => $sessionId, ':u' => $userId, ':t' => $title, ':b' => $body]);
        $r = $st->fetch();
        return ['errors' => [], 'reflection' => ['id' => (int) $r['id'], 'title' => $r['title'], 'body' => $r['body']]];
    }

    /**
     * Starts "Save to Writy": a fresh one-time token for the user's reflection. Older unused tokens are cancelled,
     * so only the newest link can ever import it.
     * @return array{transfer_id: int, token: string, reflection_id: int}
     */
    public static function createTransfer(PDO $pdo, int $userId, int $reflectionId): array
    {
        $st = $pdo->prepare('SELECT id FROM reflections WHERE id = :r AND user_id = :u');
        $st->execute([':r' => $reflectionId, ':u' => $userId]);
        if ($st->fetchColumn() === false) {
            throw new SessionDenied('That reflection does not belong to you.');
        }
        $pdo->prepare('UPDATE writy_transfers SET expires_at = LEAST(expires_at, NOW()) WHERE reflection_id = :r AND used_at IS NULL')
            ->execute([':r' => $reflectionId]);
        $token = bin2hex(random_bytes(32));
        $st = $pdo->prepare("INSERT INTO writy_transfers (reflection_id, user_id, token_hash, expires_at)
                             VALUES (:r, :u, :h, NOW() + make_interval(mins => :m)) RETURNING id");
        $st->execute([':r' => $reflectionId, ':u' => $userId, ':h' => hash('sha256', $token), ':m' => self::TOKEN_TTL_MINUTES]);
        return ['transfer_id' => (int) $st->fetchColumn(), 'token' => $token, 'reflection_id' => $reflectionId];
    }

    /**
     * GET /api/v1/reflections/{id} – called by Writy's SERVER. The API key is checked by the endpoint before this.
     * Errors: 404 not found, 403 token missing / not for this reflection, 409 already used, 410 expired.
     * @throws ApiProblem
     */
    public static function fetchForWrity(PDO $pdo, int $reflectionId, string $token): array
    {
        $st = $pdo->prepare("SELECT r.id, r.title, r.body,
                    to_char(r.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                    to_char(ls.opened_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS opened_at,
                    to_char(ls.closed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS closed_at,
                    l.id AS beach_id, l.name AS beach_name
                FROM reflections r
                JOIN locker_sessions ls ON ls.id = r.session_id
                JOIN subscriptions sub ON sub.id = ls.subscription_id
                JOIN lockers k ON k.id = sub.locker_id
                JOIN locations l ON l.id = k.location_id
                WHERE r.id = :r");
        $st->execute([':r' => $reflectionId]);
        $r = $st->fetch();
        if (!$r) {
            throw new ApiProblem(404, 'not_found', 'Reflection not found.');
        }
        $hash = preg_match('/^[0-9a-f]{64}$/', $token) ? hash('sha256', $token) : '';
        $st = $pdo->prepare('SELECT id, reflection_id FROM writy_transfers WHERE token_hash = :h');
        $st->execute([':h' => $hash]);
        $t = $st->fetch();
        if (!$t || (int) $t['reflection_id'] !== $reflectionId) {
            throw new ApiProblem(403, 'token_mismatch', 'The transfer token is missing or does not belong to this reflection.');
        }
        // Check and burn the token in ONE statement: only one caller can ever win
        $st = $pdo->prepare('UPDATE writy_transfers SET used_at = NOW()
                             WHERE id = :t AND used_at IS NULL AND expires_at > NOW() RETURNING id');
        $st->execute([':t' => $t['id']]);
        if ($st->fetchColumn() === false) {
            $st = $pdo->prepare('SELECT used_at IS NOT NULL AS used FROM writy_transfers WHERE id = :t');
            $st->execute([':t' => $t['id']]);
            if ($st->fetchColumn()) {
                throw new ApiProblem(409, 'token_used', 'This transfer token has already been used.');
            }
            throw new ApiProblem(410, 'token_expired', 'This transfer token has expired. Start "Save to Writy" again in WaveSpace.');
        }
        // Only what Writy needs: no e-mail, password, payment or access-code data
        return [
            'id'          => (int) $r['id'],
            'transfer_id' => (int) $t['id'],
            'title'       => $r['title'],
            'body'        => $r['body'],
            'created_at'  => $r['created_at'],
            'beach'       => ['id' => (int) $r['beach_id'], 'name' => $r['beach_name']],
            'session'     => ['opened_at' => $r['opened_at'], 'closed_at' => $r['closed_at']],
            'source'      => 'wavespace',
        ];
    }

    /** Id of the user's reflection for a session, if one exists. */
    public static function idForSession(PDO $pdo, int $userId, int $sessionId): ?int
    {
        $st = $pdo->prepare('SELECT id FROM reflections WHERE session_id = :s AND user_id = :u');
        $st->execute([':s' => $sessionId, ':u' => $userId]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Transfers of the user's reflection that Writy has already received (token used) – newest first. */
    public static function sentTransfers(PDO $pdo, int $userId, int $reflectionId): array
    {
        $st = $pdo->prepare("SELECT id, writy_status, continue_url FROM writy_transfers
                             WHERE reflection_id = :r AND user_id = :u AND used_at IS NOT NULL AND writy_status <> 'failed'
                             ORDER BY id DESC");
        $st->execute([':r' => $reflectionId, ':u' => $userId]);
        return $st->fetchAll();
    }

    /** Stores what Writy told us about an import. */
    public static function recordWrityStatus(PDO $pdo, int $transferId, string $status, ?string $continueUrl): void
    {
        $pdo->prepare('UPDATE writy_transfers SET writy_status = :s, continue_url = :c, checked_at = NOW() WHERE id = :t')
            ->execute([':s' => $status, ':c' => $continueUrl, ':t' => $transferId]);
    }

    private static function importedForSession(PDO $pdo, int $sessionId): bool
    {
        $st = $pdo->prepare("SELECT 1 FROM writy_transfers t JOIN reflections r ON r.id = t.reflection_id
                             WHERE r.session_id = :s AND t.writy_status = 'imported'");
        $st->execute([':s' => $sessionId]);
        return $st->fetchColumn() !== false;
    }
}
