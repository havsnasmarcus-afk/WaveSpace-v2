<?php
declare(strict_types=1);

/** Writy could not answer usefully (down, asleep, too slow, wrong API key, or it broke the contract). */
final class WrityUnavailable extends RuntimeException
{
}

/** Where the last good stories answer is kept. Production: the database (Render's disk does not survive sleep). */
interface StoryCache
{
    /** @return array{saved: int, limit: int, stories: array[]}|null */
    public function load(string $key): ?array;

    public function save(string $key, int $limit, array $stories): void;
}

final class DbStoryCache implements StoryCache
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function load(string $key): ?array
    {
        $st = $this->pdo->prepare('SELECT payload, EXTRACT(EPOCH FROM saved_at)::bigint AS saved FROM writy_story_cache WHERE cache_key = :k');
        $st->execute([':k' => $key]);
        $row = $st->fetch();
        $p = $row ? json_decode($row['payload'], true) : null;
        return is_array($p) ? ['saved' => (int) $row['saved'], 'limit' => (int) ($p['limit'] ?? 0), 'stories' => $p['stories'] ?? []] : null;
    }

    public function save(string $key, int $limit, array $stories): void
    {
        $this->pdo->prepare('INSERT INTO writy_story_cache (cache_key, payload) VALUES (:k, :p)
                             ON CONFLICT (cache_key) DO UPDATE SET payload = EXCLUDED.payload, saved_at = NOW()')
            ->execute([':k' => $key, ':p' => json_encode(['limit' => $limit, 'stories' => $stories])]);
    }
}

/** In-memory cache for tests. */
final class ArrayStoryCache implements StoryCache
{
    public array $items = [];

    public function load(string $key): ?array
    {
        return $this->items[$key] ?? null;
    }

    public function save(string $key, int $limit, array $stories): void
    {
        $this->items[$key] = ['saved' => time(), 'limit' => $limit, 'stories' => $stories];
    }
}

/**
 * Server-to-server client for Writy's REST API (docs/integration.md). The browser never calls Writy.
 *  - GET {base}/api/v1/stories?limit=&beach_id=   public stories, shown on Stories and on each beach
 *  - GET {base}/api/v1/imports/{transfer_id}      did Writy import a reflection? + continuation link
 * Every call has a timeout, every answer is validated, and failures become WrityUnavailable.
 */
final class WrityClient
{
    public const TIMEOUT = 10;            // seconds (Render's free plan can take ~1 min to wake up)
    public const CACHE_TTL = 60;          // seconds a stories answer counts as fresh
    public const STALE_MAX = 3600;        // never show saved stories older than 1 hour (authors may have withdrawn them)
    public const MAX_BYTES = 1000000;     // bounded answers: read at most 1 MB from Writy
    public const MAX_LIMIT = 30;

    private string $base;
    private string $apiKey;
    private StoryCache $cache;
    /** @var callable(string, string[], int): array{status:int, body:string} */
    private $transport;

    public function __construct(string $baseUrl, string $apiKey, StoryCache $cache, ?callable $transport = null)
    {
        if (!preg_match('#^https?://[^/]+#i', $baseUrl)) {
            throw new InvalidArgumentException('WRITY_API_URL must be an http(s) URL.');
        }
        // keys only travel over HTTPS (plain http only for a server on this machine, e.g. local tests)
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        if (stripos($baseUrl, 'https://') !== 0 && !in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new InvalidArgumentException('WRITY_API_URL must use https://.');
        }
        $this->base      = rtrim($baseUrl, '/');
        $this->apiKey    = $apiKey;
        $this->cache     = $cache;
        $this->transport = $transport ?? [self::class, 'httpGet'];
    }

    public function baseUrl(): string
    {
        return $this->base . '/';
    }

    /** Browser URL of Writy's import page for a transfer (the user is redirected there). */
    public function importPageUrl(int $transferId, int $reflectionId, string $token, string $returnUrl): string
    {
        return $this->base . '/?' . http_build_query([
            'page' => 'import', 'source' => 'wavespace', 'transfer_id' => $transferId,
            'reflection_id' => $reflectionId, 'token' => $token, 'return_url' => $returnUrl,
        ]);
    }

    // ---------------------------------------------------------------- stories

    /**
     * Latest public stories (optionally about one beach): fresh cache → live call → stale cache.
     * @return array{stories: array[], source: string, stale: bool, fetched_at: string}
     * @throws WrityUnavailable when Writy fails and nothing was ever cached
     */
    public function latest(int $limit = 12, ?int $beachId = null): array
    {
        $limit  = max(1, min(self::MAX_LIMIT, $limit));
        $key    = 'stories:' . ($beachId ?? 'all');
        $cached = $this->cache->load($key);
        if ($cached && time() - $cached['saved'] < self::CACHE_TTL && $cached['limit'] >= $limit) {
            return $this->result(array_slice($cached['stories'], 0, $limit), 'cache', false, $cached['saved']);
        }
        try {
            $stories = $this->fetchStories($limit, $beachId);
            $this->cache->save($key, $limit, $stories);
            return $this->result($stories, 'live', false, time());
        } catch (WrityUnavailable $e) {
            if ($cached && time() - $cached['saved'] <= self::STALE_MAX) {
                return $this->result(array_slice($cached['stories'], 0, $limit), 'cache', true, $cached['saved']) + ['warning' => $e->getMessage()];
            }
            throw $e;
        }
    }

    /** One live call to Writy's stories endpoint. @return array[] normalised stories */
    public function fetchStories(int $limit, ?int $beachId = null): array
    {
        $query = ['limit' => $limit] + ($beachId ? ['beach_id' => $beachId] : []);
        $data = $this->getJson('/api/v1/stories?' . http_build_query($query), [200]);
        if (!isset($data['data']) || !is_array($data['data'])) {
            throw new WrityUnavailable('Writy sent data in an unexpected format.');
        }
        $out = [];
        foreach ($data['data'] as $item) {
            $story = is_array($item) ? self::normalize($item) : null;
            // Writy filters by beach; we check again, so a story about another beach never shows on the wrong page
            if ($story !== null && ($beachId === null || $story['beach_id'] === $beachId)) {
                $out[] = $story;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- imports

    /**
     * Asks Writy whether it imported a transfer.
     * @return array{status: string, continue_url: ?string}  status: pending | imported | failed
     * @throws WrityUnavailable
     */
    public function importStatus(int $transferId): array
    {
        $data = $this->getJson('/api/v1/imports/' . $transferId, [200, 404]);
        if ($data === null) {                                       // 404: Writy has not imported it (yet)
            return ['status' => 'pending', 'continue_url' => null];
        }
        $status = $data['status'] ?? null;
        if (!in_array($status, ['pending', 'imported', 'failed'], true)) {
            throw new WrityUnavailable('Writy sent data in an unexpected format.');
        }
        $url = $data['continue_url'] ?? null;
        return ['status' => $status, 'continue_url' => $status === 'imported' && is_string($url) && $this->isWrityUrl($url) ? $url : null];
    }

    /** Only links back to Writy itself are followed (no open redirect to anywhere else). */
    public function isWrityUrl(string $url): bool
    {
        $a = parse_url($url);
        $b = parse_url($this->base);
        return isset($a['scheme'], $a['host']) && in_array(strtolower($a['scheme']), ['http', 'https'], true)
            && strtolower($a['host']) === strtolower($b['host']) && ($a['port'] ?? null) === ($b['port'] ?? null);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array|null decoded JSON (null for an allowed 404) */
    private function getJson(string $path, array $okStatuses): ?array
    {
        $headers = ['Accept: application/json', 'User-Agent: WaveSpace/1.0'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        try {
            $res = ($this->transport)($this->base . $path, $headers, self::TIMEOUT);
        } catch (WrityUnavailable $e) {
            throw $e;
        } catch (Throwable $t) {
            throw new WrityUnavailable('Writy did not answer in time.', 0, $t);
        }
        $status = (int) ($res['status'] ?? 0);
        if ($status === 401 || $status === 403) {
            throw new WrityUnavailable('Writy refused our API key.');
        }
        if (!in_array($status, $okStatuses, true)) {
            throw new WrityUnavailable("Writy answered with HTTP $status.");
        }
        if ($status === 404) {
            return null;
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data)) {
            throw new WrityUnavailable('Writy sent data in an unexpected format.');
        }
        return $data;
    }

    /** Validates one story from Writy. Returns null when the required fields (id, title) are missing. */
    public static function normalize(array $s): ?array
    {
        $id    = is_scalar($s['id'] ?? null) ? trim((string) $s['id']) : '';
        $title = is_string($s['title'] ?? null) ? self::clean($s['title'], 200) : '';
        if ($id === '' || strlen($id) > 64 || $title === '') {
            return null;
        }
        $text = is_string($s['excerpt'] ?? null) ? $s['excerpt'] : (is_string($s['body'] ?? null) ? $s['body'] : '');
        $author = $s['author'] ?? null;
        $authorName = is_array($author) ? ($author['name'] ?? $author['display_name'] ?? '') : $author;
        $url = is_string($s['url'] ?? null) && preg_match('#^https?://#i', $s['url']) ? $s['url'] : null; // never javascript: links
        $beach = $s['beach_id'] ?? null;
        return [
            'id'         => $id,
            'title'      => $title,
            'excerpt'    => self::clean($text, 280),
            'author'     => is_string($authorName) && trim($authorName) !== '' ? self::clean($authorName, 80) : 'A Writy writer',
            'created_at' => self::isoDate($s['created_at'] ?? null),
            'updated_at' => self::isoDate($s['updated_at'] ?? null),
            'url'        => $url,
            'beach_id'   => is_numeric($beach) && (int) $beach > 0 ? (int) $beach : null,
        ];
    }

    private static function clean(string $text, int $max): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
        if (mb_strlen($t) > $max) {
            $t = rtrim(mb_substr($t, 0, $max - 1)) . '…';
        }
        return $t;
    }

    private static function isoDate($v): ?string
    {
        if (!is_string($v) || $v === '' || ($ts = strtotime($v)) === false) {
            return null;
        }
        return gmdate('c', $ts);
    }

    private function result(array $stories, string $source, bool $stale, int $saved): array
    {
        return ['stories' => $stories, 'source' => $source, 'stale' => $stale, 'fetched_at' => gmdate('c', $saved)];
    }

    /** Default transport: plain PHP streams (no curl extension needed). */
    public static function httpGet(string $url, array $headers, int $timeout): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout,
            'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES);
        if ($body === false) {
            throw new WrityUnavailable('Writy did not answer in time.');
        }
        $status = 0;
        // PHP 8.4+: http_get_last_response_headers(); older PHP: the magic $http_response_header variable
        $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($responseHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return ['status' => $status, 'body' => $body];
    }
}
