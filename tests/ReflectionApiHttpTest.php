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
    private function get(string $path, array $headers): array
    {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers),
                                                 'timeout' => 10, 'ignore_errors' => true]]);
        $body = file_get_contents($this->base . $path, false, $ctx);
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m);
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
        $this->assertSame(['id', 'transfer_id', 'title', 'body', 'created_at', 'beach', 'session', 'source'], array_keys($j));
        [$s2, $j2] = $this->get("/api/v1/reflections/{$this->reflectionId}", $this->auth());
        $this->assertSame([409, 'token_used'], [$s2, $j2['error']['code']]);
    }

    public function testNotFoundAndBadId(): void
    {
        $this->assertSame(404, $this->get('/api/v1/reflections/999999999', $this->auth())[0]);
        $this->assertSame(404, $this->get('/api/v1/reflections/0', $this->auth())[0]);
    }
}
