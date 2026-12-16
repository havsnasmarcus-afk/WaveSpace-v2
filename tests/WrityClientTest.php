<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/WrityClient.php';

/**
 * Integration risks with Writy (SPEC US7), tested with a fake Writy – no network, no database.
 * Contract: docs/WRITY_API.md
 */
final class WrityClientTest extends TestCase
{
    private ArrayStoryCache $cache;
    private array $calls = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayStoryCache();   // production uses DbStoryCache (table writy_story_cache)
        $this->calls = [];
    }

    /** A fake Writy that answers with the given status/body (or throws, to simulate a timeout). */
    private function client($status, string $body = '', string $key = 'k3y'): WrityClient
    {
        $transport = function (string $url, array $headers, int $timeout) use ($status, $body) {
            $this->calls[] = ['url' => $url, 'headers' => $headers];
            if ($status instanceof Throwable) {
                throw $status;
            }
            return ['status' => $status, 'body' => $body];
        };
        return new WrityClient('https://writy.test', $key, $this->cache, $transport);
    }

    private function body(array $stories): string
    {
        return json_encode(['data' => $stories, 'meta' => ['api_version' => '1']]);
    }

    private function story(array $over = []): array
    {
        return $over + ['id' => 42, 'title' => 'Dawn patrol at Carcavelos', 'excerpt' => 'Glassy waves before work.',
                        'author' => ['display_name' => 'Rita'], 'created_at' => '2026-12-10T07:30:00Z',
                        'updated_at' => '2026-12-11T09:00:00Z', 'url' => 'https://writy.test/?page=story&id=42', 'beach_id' => 3];
    }

    // ---- contract ------------------------------------------------------------------------------

    public function testValidStoryFollowsTheContract(): void
    {
        $r = $this->client(200, $this->body([$this->story()]))->latest(5);
        $this->assertSame('live', $r['source']);
        $this->assertFalse($r['stale']);
        $this->assertSame([
            'id' => '42', 'title' => 'Dawn patrol at Carcavelos', 'excerpt' => 'Glassy waves before work.', 'author' => 'Rita',
            'created_at' => '2026-12-10T07:30:00+00:00', 'updated_at' => '2026-12-11T09:00:00+00:00',
            'url' => 'https://writy.test/?page=story&id=42', 'beach_id' => 3,
        ], $r['stories'][0]);
    }

    public function testSendsApiKeyAndLimit(): void
    {
        $this->client(200, $this->body([]))->latest(7);
        $this->assertSame('https://writy.test/api/v1/stories?limit=7', $this->calls[0]['url']);
        $this->client(200, $this->body([]))->latest(7, 3);
        $this->assertSame('https://writy.test/api/v1/stories?limit=7&beach_id=3', $this->calls[1]['url']);
        $this->assertContains('Authorization: Bearer k3y', $this->calls[0]['headers']);
    }

    public function testLimitIsCapped(): void
    {
        $this->client(200, $this->body([]))->latest(500);
        $this->assertStringEndsWith('limit=' . WrityClient::MAX_LIMIT, $this->calls[0]['url']);
    }

    // ---- inconsistent / unsafe data from Writy -------------------------------------------------

    public function testStoriesWithoutIdOrTitleAreSkipped(): void
    {
        $r = $this->client(200, $this->body([['title' => 'no id'], ['id' => 7], $this->story(['id' => 8]), 'not an object']))->latest(10);
        $this->assertSame(['8'], array_column($r['stories'], 'id'));
    }

    public function testHtmlIsStrippedAndLongTextShortened(): void
    {
        $s = WrityClient::normalize($this->story(['excerpt' => null, 'body' => '<p>Hello <script>x</script><b>surfers</b></p>' . str_repeat(' wave', 100)]));
        $this->assertStringStartsWith('Hello xsurfers wave', $s['excerpt']);
        $this->assertStringNotContainsString('<', $s['excerpt']);
        $this->assertLessThanOrEqual(280, mb_strlen($s['excerpt']));
        $this->assertStringEndsWith('…', $s['excerpt']);
    }

    public function testDangerousLinksAndBadFieldsAreDropped(): void
    {
        $s = WrityClient::normalize($this->story(['url' => 'javascript:alert(1)', 'created_at' => 'yesterday-ish??', 'beach_id' => 'abc', 'author' => '']));
        $this->assertNull($s['url']);
        $this->assertNull($s['created_at']);
        $this->assertNull($s['beach_id']);
        $this->assertSame('A Writy writer', $s['author']);
    }

    // ---- Writy failing -------------------------------------------------------------------------

    public function testWrongApiKeyIsReported(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('refused our API key');
        $this->client(401, '{"error":"unauthorized"}')->latest();
    }

    public function testServerErrorIsReported(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('HTTP 500');
        $this->client(500, 'boom')->latest();
    }

    public function testNonJsonAnswerBreaksTheContract(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('unexpected format');
        $this->client(200, '<!doctype html><title>Writy</title>')->latest();  // e.g. Writy's HTML home page
    }

    public function testTimeoutWithoutCacheIsReported(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('did not answer');
        $this->client(new RuntimeException('timed out'))->latest();
    }

    // ---- resilience: cache -------------------------------------------------------------------

    public function testFreshCacheAvoidsCallingWrity(): void
    {
        $this->client(200, $this->body([$this->story()]))->latest(5);
        $r = $this->client(500)->latest(5);              // Writy broken now, but cache is fresh
        $this->assertSame('cache', $r['source']);
        $this->assertFalse($r['stale']);
        $this->assertCount(1, $this->calls);              // second client never called Writy
    }

    public function testExpiredPreviewsAreNotShownWhenWrityIsDown(): void
    {
        // contract v1.1: after 60 s a preview may have been withdrawn, so it is never shown again without Writy
        $this->client(200, $this->body([$this->story()]))->latest(5);
        $this->cache->items['stories:all']['saved'] -= WrityClient::CACHE_TTL + 1;
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('did not answer in time');
        $this->client(new RuntimeException('timed out'))->latest(5);
    }

    public function testExpiredPreviewsAreReplacedByLiveOnes(): void
    {
        $this->client(200, $this->body([$this->story(['id' => 1])]))->latest(5);
        $this->cache->items['stories:all']['saved'] -= WrityClient::CACHE_TTL + 1;
        $r = $this->client(200, $this->body([]))->latest(5);     // the author withdrew it in the meantime
        $this->assertSame([[], 'live'], [$r['stories'], $r['source']]);
    }

    public function testStoryAboutAnotherBeachIsNeverShownOnThisBeach(): void
    {
        $r = $this->client(200, $this->body([$this->story(['id' => 1, 'beach_id' => 3]), $this->story(['id' => 2, 'beach_id' => 5])]))->latest(5, 3);
        $this->assertSame(['1'], array_column($r['stories'], 'id'));
    }

    // ---- import status (step 5 of the "Save to Writy" flow) ------------------------------------

    public function testImportedReturnsContinueLink(): void
    {
        $r = $this->client(200, json_encode(['transfer_id' => 9, 'status' => 'imported', 'continue_url' => 'https://writy.test/?page=story&id=5']))->importStatus(9);
        $this->assertSame(['status' => 'imported', 'continue_url' => 'https://writy.test/?page=story&id=5'], $r);
        $this->assertSame('https://writy.test/api/v1/imports/9', $this->calls[0]['url']);
    }

    public function testNotImportedYetIsPending(): void
    {
        $this->assertSame(['status' => 'pending', 'continue_url' => null], $this->client(404, '{"error":{"code":"not_found"}}')->importStatus(9));
    }

    public function testContinueLinkToAnotherSiteIsRejected(): void
    {
        $r = $this->client(200, json_encode(['status' => 'imported', 'continue_url' => 'https://evil.test/phish']))->importStatus(9);
        $this->assertSame('imported', $r['status']);
        $this->assertNull($r['continue_url']);
    }

    public function testUnknownImportStatusBreaksTheContract(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->client(200, json_encode(['status' => 'done!']))->importStatus(9);
    }

    public function testSlowWrityDuringImportCheckIsReported(): void
    {
        $this->expectException(WrityUnavailable::class);
        $this->expectExceptionMessage('did not answer in time');
        $this->client(new RuntimeException('Operation timed out after 10 seconds'))->importStatus(9);
    }

    public function testTimeoutIsTenSeconds(): void
    {
        $this->assertSame(10, WrityClient::TIMEOUT);
    }

    public function testAuthorAsObjectWithNameOrDisplayName(): void
    {
        $r = $this->client(200, $this->body([
            $this->story(['id' => 1, 'author' => ['name' => 'Rita S.']]),
            $this->story(['id' => 2, 'author' => ['display_name' => 'Joe']]),
        ]))->latest(5);
        $this->assertSame(['Rita S.', 'Joe'], array_column($r['stories'], 'author'));
    }

    public function testKeysOnlyTravelOverHttps(): void
    {
        new WrityClient('http://127.0.0.1:8099/mock-writy', 'k', $this->cache);   // local tests are fine
        $this->expectException(InvalidArgumentException::class);
        new WrityClient('http://writy.example', 'k', $this->cache);
    }

    public function testOnlyWritysOwnPagesCountAsWrity(): void
    {
        $c = new WrityClient('https://writy.test', 'k', $this->cache);
        $this->assertTrue($c->isWrityUrl('https://writy.test/?page=story&id=1'));
        $this->assertFalse($c->isWrityUrl('https://writy.test.evil.example/'));
        $this->assertFalse($c->isWrityUrl('javascript:alert(1)'));
    }
}
