<?php
declare(strict_types=1);

/** Writy could not deliver stories (down, asleep, too slow, wrong API key, or it broke the contract). */
final class WrityUnavailable extends RuntimeException
{
}

/**
 * Reads stories from Writy's REST API (contract: docs/WRITY_API.md).
 *  - Server-to-server only: the API key never reaches the browser.
 *  - Every story is validated and normalised; items that break the contract are skipped, not shown half-broken.
 *  - The last good answer is cached, so WaveSpace keeps showing stories when Writy is slow or asleep.
 */
final class WrityClient
{
    public const CACHE_TTL = 60;          // seconds a cached answer counts as fresh
    public const MAX_LIMIT = 30;

    private string $storiesUrl;
    private string $apiKey;
    private string $cacheFile;
    private int $timeout;
    /** @var callable(string, string[], int): array{status:int, body:string} */
    private $transport;

    public function __construct(string $storiesUrl, string $apiKey = '', ?callable $transport = null, ?string $cacheFile = null, int $timeout = 8)
    {
        if (!preg_match('#^https?://#i', $storiesUrl)) {
            throw new InvalidArgumentException('WRITY_STORIES_URL must be an http(s) URL.');
        }
        $this->storiesUrl = $storiesUrl;
        $this->apiKey     = $apiKey;
        $this->transport  = $transport ?? [self::class, 'httpGet'];
        $this->cacheFile  = $cacheFile ?? sys_get_temp_dir() . '/wavespace_writy_stories.json';
        $this->timeout    = $timeout;
    }

    /** Configured from WRITY_STORIES_URL / WRITY_API_KEY; null when the integration is not set up. */
    public static function fromEnv(): ?self
    {
        $url = (string) getenv('WRITY_STORIES_URL');
        return $url === '' ? null : new self($url, (string) getenv('WRITY_API_KEY'));
    }

    /**
     * Latest stories: fresh cache → live call → stale cache, in that order.
     * @return array{stories: array[], source: string, stale: bool, fetched_at: string}
     * @throws WrityUnavailable when Writy fails and nothing was ever cached
     */
    public function latest(int $limit = 12): array
    {
        $limit  = max(1, min(self::MAX_LIMIT, $limit));
        $cached = $this->readCache();
        if ($cached && time() - $cached['saved'] < self::CACHE_TTL && (int) ($cached['limit'] ?? 0) >= $limit) {
            return $this->result(array_slice($cached['stories'], 0, $limit), 'cache', false, $cached['saved']);
        }
        try {
            $stories = $this->fetch($limit);
            $this->writeCache($stories, $limit);
            return $this->result($stories, 'live', false, time());
        } catch (WrityUnavailable $e) {
            if ($cached) {
                return $this->result(array_slice($cached['stories'], 0, $limit), 'cache', true, $cached['saved']) + ['warning' => $e->getMessage()];
            }
            throw $e;
        }
    }

    /** One live call to Writy. @return array[] normalised stories */
    public function fetch(int $limit): array
    {
        $url = $this->storiesUrl . (strpos($this->storiesUrl, '?') === false ? '?' : '&') . 'limit=' . $limit;
        $headers = ['Accept: application/json', 'User-Agent: WaveSpace/1.0'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        try {
            $res = ($this->transport)($url, $headers, $this->timeout);
        } catch (WrityUnavailable $e) {
            throw $e;
        } catch (Throwable $t) {
            throw new WrityUnavailable('Writy did not answer in time.', 0, $t);
        }
        $status = (int) ($res['status'] ?? 0);
        if ($status === 401 || $status === 403) {
            throw new WrityUnavailable('Writy refused our API key.');
        }
        if ($status !== 200) {
            throw new WrityUnavailable("Writy answered with HTTP $status.");
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            throw new WrityUnavailable('Writy sent data in an unexpected format.');
        }
        $out = [];
        foreach ($data['data'] as $item) {
            $story = is_array($item) ? self::normalize($item) : null;
            if ($story !== null) {
                $out[] = $story;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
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
        $authorName = is_array($author) ? ($author['display_name'] ?? '') : $author;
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
        if (function_exists('mb_strlen') ? mb_strlen($t) > $max : strlen($t) > $max) {
            $t = rtrim(function_exists('mb_substr') ? mb_substr($t, 0, $max - 1) : substr($t, 0, $max - 1)) . '…';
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

    private function readCache(): ?array
    {
        $raw = is_file($this->cacheFile) ? @file_get_contents($this->cacheFile) : false;
        $c = $raw ? json_decode($raw, true) : null;
        return is_array($c) && isset($c['saved'], $c['stories']) && is_array($c['stories']) ? $c : null;
    }

    private function writeCache(array $stories, int $limit): void
    {
        $tmp = $this->cacheFile . '.' . getmypid();
        if (@file_put_contents($tmp, json_encode(['saved' => time(), 'limit' => $limit, 'stories' => $stories])) !== false) {
            @rename($tmp, $this->cacheFile); // atomic: readers never see a half-written file
        }
    }

    /** Default transport: plain PHP streams (no curl extension needed). */
    public static function httpGet(string $url, array $headers, int $timeout): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout,
            'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 3,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new WrityUnavailable('Writy did not answer in time.');
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {      // last status line wins (after redirects)
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return ['status' => $status, 'body' => $body];
    }
}
