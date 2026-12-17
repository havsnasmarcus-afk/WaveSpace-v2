<?php
declare(strict_types=1);

/** An error of the public reflections API, with its HTTP status and machine-readable code. */
final class ApiProblem extends RuntimeException
{
    public int $status;
    public string $errorCode;
    /** Extra machine-readable details, e.g. ['current_version' => 3] for a version conflict. */
    public array $extra;

    public function __construct(int $status, string $errorCode, string $message, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->extra = $extra;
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
    public const TOKEN_TTL_MINUTES = 30;        // enough for registering on Writy + a Render cold start
    public const UPDATE_TTL_MINUTES = 30;       // how long an "Update in WaveSpace" proposal waits for the owner
    public const MAX_TITLE = 200;
    public const MAX_BODY = 20000;
    /** IDs and versions are PostgreSQL INTEGER: positive 32-bit. Anything bigger is rejected, never sent to the DB. */
    public const MAX_ID = 2147483647;
    /** Largest request body accepted from Writy (a 20 000-character body fits easily). */
    public const MAX_REQUEST_BYTES = 262144;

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
                             ON CONFLICT (session_id) DO UPDATE SET title = EXCLUDED.title, body = EXCLUDED.body, updated_at = NOW(),
                                                                    version = reflections.version + 1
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
        $st = $pdo->prepare("SELECT r.id, r.title, r.body, r.version,
                    to_char(r.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                    to_char(r.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at,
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
            'updated_at'  => $r['updated_at'],
            'version'     => (int) $r['version'],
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

    // ------------------------------------------------------------------------------------------
    // "Update in WaveSpace" (SPEC US10): Writy PROPOSES new text, the WaveSpace owner CONFIRMS it.
    // A service API key + reflection id alone can never change a reflection.
    // ------------------------------------------------------------------------------------------

    private const ISO = "'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"'";

    /**
     * PATCH /api/v1/reflections/{id} (called by Writy's server). Stores a proposal that waits for the owner.
     * @param array $in  transfer_id, title, body, expected_version (decoded JSON body)
     * @return array{created: bool, update: array}
     * @throws ApiProblem 404 not_found · 403 not_linked · 409 version_conflict · 422 invalid / idempotency_key_reused
     */
    public static function requestUpdate(PDO $pdo, int $reflectionId, array $in, string $idempotencyKey, ?string $returnUrl): array
    {
        $transferId = filter_var($in['transfer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ReflectionService::MAX_ID]]);
        $expected   = filter_var($in['expected_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ReflectionService::MAX_ID]]);
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        $body  = is_string($in['body'] ?? null) ? trim($in['body']) : '';
        $problems = [];
        if ($transferId === false || $transferId === null) {
            $problems[] = 'transfer_id (integer) is required.';
        }
        if ($expected === false || $expected === null) {
            $problems[] = 'expected_version (integer) is required.';
        }
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            $problems[] = 'title must be 1-' . self::MAX_TITLE . ' characters.';
        }
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            $problems[] = 'body must be 1-' . self::MAX_BODY . ' characters.';
        }
        if (!preg_match('/^[A-Za-z0-9_.:\-]{8,100}$/', $idempotencyKey)) {
            $problems[] = 'Idempotency-Key header (8-100 characters: letters, digits, _ . : -) is required.';
        }
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare('SELECT version FROM reflections WHERE id = :r FOR UPDATE');
            $st->execute([':r' => $reflectionId]);
            $version = $st->fetchColumn();
            if ($version === false) {
                throw new ApiProblem(404, 'not_found', 'Reflection not found.');
            }
            if ($problems) {
                throw new ApiProblem(422, 'invalid', implode(' ', $problems));
            }
            // only the import this proposal comes from may propose changes (transfer-specific authorization)
            $st = $pdo->prepare('SELECT 1 FROM writy_transfers WHERE id = :t AND reflection_id = :r AND used_at IS NOT NULL');
            $st->execute([':t' => $transferId, ':r' => $reflectionId]);
            if ($st->fetchColumn() === false) {
                throw new ApiProblem(403, 'not_linked', 'This reflection was not imported into Writy with that transfer.');
            }
            // a retry with the same Idempotency-Key returns the first answer instead of a second proposal
            $st = $pdo->prepare('SELECT id, transfer_id, title, body, base_version FROM reflection_updates
                                 WHERE reflection_id = :r AND idempotency_key = :k');
            $st->execute([':r' => $reflectionId, ':k' => $idempotencyKey]);
            if ($prev = $st->fetch()) {
                if ((int) $prev['transfer_id'] !== $transferId || $prev['title'] !== $title || $prev['body'] !== $body
                    || (int) $prev['base_version'] !== $expected) {
                    throw new ApiProblem(422, 'idempotency_key_reused', 'This Idempotency-Key was already used for a different change.');
                }
                if ($own) {
                    $pdo->commit();
                }
                return ['created' => false, 'update' => self::updateStatus($pdo, (int) $prev['id'])];
            }
            if ((int) $version !== $expected) {
                throw new ApiProblem(409, 'version_conflict', 'WaveSpace has a different version of this reflection.',
                    ['current_version' => (int) $version]);
            }
            // only the newest proposal can be confirmed
            $pdo->prepare("UPDATE reflection_updates SET status = 'superseded', decided_at = NOW()
                           WHERE reflection_id = :r AND status = 'awaiting_confirmation'")->execute([':r' => $reflectionId]);
            $st = $pdo->prepare('INSERT INTO reflection_updates (reflection_id, transfer_id, title, body, base_version, idempotency_key, return_url, expires_at)
                                 VALUES (:r, :t, :ti, :b, :v, :k, :u, NOW() + make_interval(mins => :m)) RETURNING id');
            $st->execute([':r' => $reflectionId, ':t' => $transferId, ':ti' => $title, ':b' => $body, ':v' => $expected,
                          ':k' => $idempotencyKey, ':u' => $returnUrl, ':m' => self::UPDATE_TTL_MINUTES]);
            $id = (int) $st->fetchColumn();
            if ($own) {
                $pdo->commit();
            }
            return ['created' => true, 'update' => self::updateStatus($pdo, $id)];
        } catch (Throwable $t) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }

    /**
     * GET /api/v1/reflection-updates/{id}: what happened to a proposal. 'expired' = the owner did not decide in time.
     * @throws ApiProblem 404
     */
    public static function updateStatus(PDO $pdo, int $updateId): array
    {
        $st = $pdo->prepare('SELECT id, reflection_id, status, base_version, applied_version, expires_at < NOW() AS expired,
                    to_char(created_at AT TIME ZONE \'UTC\', ' . self::ISO . ') AS created_at,
                    to_char(expires_at AT TIME ZONE \'UTC\', ' . self::ISO . ') AS expires_at,
                    to_char(decided_at AT TIME ZONE \'UTC\', ' . self::ISO . ') AS decided_at
                FROM reflection_updates WHERE id = :id');
        $st->execute([':id' => $updateId]);
        $u = $st->fetch();
        if (!$u) {
            throw new ApiProblem(404, 'not_found', 'Update request not found.');
        }
        $status = $u['status'] === 'awaiting_confirmation' && $u['expired'] ? 'expired' : $u['status'];
        return [
            'update_id'       => (int) $u['id'],
            'reflection_id'   => (int) $u['reflection_id'],
            'status'          => $status,
            'base_version'    => (int) $u['base_version'],
            'applied_version' => $u['applied_version'] === null ? null : (int) $u['applied_version'],
            'created_at'      => $u['created_at'],
            'expires_at'      => $u['expires_at'],
            'decided_at'      => $u['decided_at'],
        ];
    }

    /** For the owner's confirmation screen in "My locker": current text next to the proposed text. */
    public static function previewUpdate(PDO $pdo, int $userId, int $updateId): array
    {
        $st = $pdo->prepare('SELECT u.id, u.title AS new_title, u.body AS new_body, u.base_version, u.return_url,
                    r.id AS reflection_id, r.user_id, r.title, r.body, r.version, ls.subscription_id, ls.opened_at, l.name AS beach
                FROM reflection_updates u JOIN reflections r ON r.id = u.reflection_id
                JOIN locker_sessions ls ON ls.id = r.session_id JOIN subscriptions s ON s.id = ls.subscription_id
                JOIN lockers k ON k.id = s.locker_id JOIN locations l ON l.id = k.location_id
                WHERE u.id = :id');
        $st->execute([':id' => $updateId]);
        $u = $st->fetch();
        if (!$u || (int) $u['user_id'] !== $userId) {
            throw new SessionDenied('This update is for a reflection in another WaveSpace account.');
        }
        return [
            'update'          => self::updateStatus($pdo, $updateId),
            'reflection_id'   => (int) $u['reflection_id'],
            'subscription_id' => (int) $u['subscription_id'],
            'beach'           => $u['beach'],
            'session_opened_at' => $u['opened_at'],
            'current'         => ['title' => $u['title'], 'body' => $u['body'], 'version' => (int) $u['version']],
            'proposed'        => ['title' => $u['new_title'], 'body' => $u['new_body'], 'base_version' => (int) $u['base_version']],
            'return_url'      => $u['return_url'],
        ];
    }

    /**
     * The owner applies or rejects a proposal. Safe to call twice (a double click returns the first decision).
     * Applies only if nobody changed the reflection since Writy read it (version check) – never a silent overwrite.
     * @return array the update status (+ return_url)
     */
    public static function decideUpdate(PDO $pdo, int $userId, int $updateId, bool $apply): array
    {
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare('SELECT u.status, u.base_version, u.title, u.body, u.return_url, u.expires_at < NOW() AS expired,
                        r.id AS reflection_id, r.user_id, r.version
                    FROM reflection_updates u JOIN reflections r ON r.id = u.reflection_id
                    WHERE u.id = :id FOR UPDATE OF u, r');
            $st->execute([':id' => $updateId]);
            $u = $st->fetch();
            if (!$u || (int) $u['user_id'] !== $userId) {
                throw new SessionDenied('This update is for a reflection in another WaveSpace account.');
            }
            if ($u['status'] === 'awaiting_confirmation' && !$u['expired']) {
                if (!$apply) {
                    $pdo->prepare("UPDATE reflection_updates SET status = 'rejected', decided_at = NOW() WHERE id = :id")
                        ->execute([':id' => $updateId]);
                } elseif ((int) $u['base_version'] !== (int) $u['version']) {
                    $pdo->prepare("UPDATE reflection_updates SET status = 'conflict', decided_at = NOW() WHERE id = :id")
                        ->execute([':id' => $updateId]);
                } else {
                    $st = $pdo->prepare('UPDATE reflections SET title = :t, body = :b, version = version + 1, updated_at = NOW()
                                         WHERE id = :r RETURNING version');
                    $st->execute([':t' => $u['title'], ':b' => $u['body'], ':r' => $u['reflection_id']]);
                    $pdo->prepare("UPDATE reflection_updates SET status = 'applied', decided_at = NOW(), applied_version = :v WHERE id = :id")
                        ->execute([':v' => (int) $st->fetchColumn(), ':id' => $updateId]);
                }
            }
            if ($own) {
                $pdo->commit();
            }
            return self::updateStatus($pdo, $updateId) + ['return_url' => $u['return_url']];
        } catch (Throwable $t) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }
}
