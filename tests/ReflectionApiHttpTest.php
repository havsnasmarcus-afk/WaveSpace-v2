<?php
declare(strict_types=1);

require_once __DIR__ . '/SessionTestCase.php';

/**
 * GET /api/v1/reflections/{id} over real HTTP (headers, routing, JSON error format).
 * Needs a running server with the same database and key, otherwise the tests are skipped:
 *   WAVESPACE_API_KEY=testkey DATABASE_URL=postgresql://$USER@localhost:5432/wavespace_test \
 *     PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 -t public tests/dev_router.php
 *   WS_API_BASE=http://127.0.0.1:8099 WS_API_KEY=testkey composer test
 * The data must be committed so the server can see it; it is deleted again in tearDown.
 */
final class ReflectionApiHttpTest extends SessionTestCase
{
    private string $base;
    private string $key;
    private int $reflectionId;
    private string $token;

    protected function setUp(): void
    {
        $this->base = rtrim((string) getenv('WS_API_BASE'), '/');
        $this->key = (string) getenv('WS_API_KEY');
        if ($this->base === '' || $this->key === '') {
            $this->markTestSkipped('Set WS_API_BASE and WS_API_KEY to run the HTTP tests against a local server.');
        }
        parent::setUp();
        $sid = $this->finishedSession();
        $this->reflectionId = ReflectionService::save($this->pdo, $this->owner, $sid, 'Over HTTP', 'Testing the wire.')['reflection']['id'];
        $this->token = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflectionId)['token'];
        $this->pdo->commit();
    }

    protected function tearDown(): void
    {
        if (isset($this->owner)) {
            // free the two lockers again, then remove the users (cascades to subscriptions, sessions, reflections)
            $this->pdo->prepare("UPDATE lockers SET status = 'available' WHERE id IN
                (SELECT locker_id FROM subscriptions WHERE user_id IN (:a, :b))")->execute([':a' => $this->owner, ':b' => $this->stranger]);
            $this->pdo->prepare('DELETE FROM users WHERE id IN (:a, :b)')->execute([':a' => $this->owner, ':b' => $this->stranger]);
        }
    }

    /** @return array{0:int,1:array} status + decoded JSON */
    private function get(string $path, array $headers, string $method = 'GET', ?array $json = null): array
    {
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
                                                 'content' => $json === null ? '' : json_encode($json),
                                                 'timeout' => 10, 'ignore_errors' => true]]);
        $body = file_get_contents($this->base . $path, false, $ctx);
        $hdrs = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        preg_match('#^HTTP/\S+ (\d{3})#', $hdrs[0], $m);
        return [(int) $m[1], json_decode((string) $body, true) ?? []];
    }

    private function auth(): array
    {
        return ['Authorization: Bearer ' . $this->key, 'X-Transfer-Token: ' . $this->token];
    }

    public function testMissingKeyGives401(): void
    {
        [$s, $j] = $this->get("/api/v1/reflections/{$this->reflectionId}", ['X-Transfer-Token: ' . $this->token]);
        $this->assertSame([401, 'unauthorized'], [$s, $j['error']['code']]);
    }

    public function testWrongKeyGives401AndDoesNotBurnTheToken(): void
    {
        [$s] = $this->get("/api/v1/reflections/{$this->reflectionId}", ['Authorization: Bearer wrong', 'X-Transfer-Token: ' . $this->token]);
        $this->assertSame(401, $s);
        [$s2] = $this->get("/api/v1/reflections/{$this->reflectionId}", $this->auth());
        $this->assertSame(200, $s2);
    }

    public function testValidThenReused(): void
    {
        [$s, $j] = $this->get("/api/v1/reflections/{$this->reflectionId}", $this->auth());
        $this->assertSame(200, $s);
        $this->assertSame(['id', 'transfer_id', 'title', 'body', 'created_at', 'updated_at', 'version', 'beach', 'session', 'source'], array_keys($j));
        [$s2, $j2] = $this->get("/api/v1/reflections/{$this->reflectionId}", $this->auth());
        $this->assertSame([409, 'token_used'], [$s2, $j2['error']['code']]);
    }

    public function testNotFoundAndBadId(): void
    {
        $this->assertSame(404, $this->get('/api/v1/reflections/999999999', $this->auth())[0]);
        $this->assertSame(404, $this->get('/api/v1/reflections/0', $this->auth())[0]);
        // bigger than a 32-bit integer: a clean 404, never a database error
        $this->assertSame(404, $this->get('/api/v1/reflections/2147483648', $this->auth())[0]);
        $this->assertSame(404, $this->get('/api/v1/reflection-updates/99999999999', ['Authorization: Bearer ' . $this->key])[0]);
    }

    public function testTooLargeRequestIsRefused(): void
    {
        [$s, $j] = $this->get("/api/v1/reflections/{$this->reflectionId}",
            ['Authorization: Bearer ' . $this->key, 'Idempotency-Key: big-12345678'], 'PATCH',
            ['transfer_id' => 1, 'title' => 'x', 'body' => str_repeat('a', ReflectionService::MAX_REQUEST_BYTES), 'expected_version' => 1]);
        $this->assertSame([413, 'too_large'], [$s, $j['error']['code']]);
    }

    // ---- PATCH /api/v1/reflections/{id} + GET /api/v1/reflection-updates/{id} (US10) ----------

    public function testUpdateInWaveSpaceOverHttp(): void
    {
        [$s, $imported] = $this->get("/api/v1/reflections/{$this->reflectionId}", $this->auth());
        $this->assertSame(200, $s);
        $path = "/api/v1/reflections/{$this->reflectionId}";
        $body = ['transfer_id' => $imported['transfer_id'], 'title' => 'Edited in Writy', 'body' => 'New text',
                 'expected_version' => $imported['version']];
        $key = ['Authorization: Bearer ' . $this->key, 'Idempotency-Key: http-test-' . $this->reflectionId];

        $this->assertSame(401, $this->get($path, ['Idempotency-Key: x-12345678'], 'PATCH', $body)[0]);
        [$s, $j] = $this->get($path, $key, 'PATCH', $body);
        $this->assertSame([202, 'awaiting_confirmation'], [$s, $j['status']]);
        $this->assertStringContainsString('/account.html?update=' . $j['update_id'], $j['confirm_url']);
        [$s2, $j2] = $this->get($path, $key, 'PATCH', $body);                     // retry
        $this->assertSame([200, $j['update_id']], [$s2, $j2['update_id']]);

        [$s3, $st] = $this->get("/api/v1/reflection-updates/{$j['update_id']}", ['Authorization: Bearer ' . $this->key]);
        $this->assertSame([200, 'awaiting_confirmation'], [$s3, $st['status']]);

        [$s4, $c] = $this->get($path, ['Authorization: Bearer ' . $this->key, 'Idempotency-Key: http-other-' . $this->reflectionId],
                               'PATCH', ['expected_version' => 99] + $body);
        $this->assertSame([409, 'version_conflict', 1], [$s4, $c['error']['code'], $c['error']['current_version']]);
        $this->assertSame(405, $this->get($path, $key, 'DELETE')[0]);
    }
}
