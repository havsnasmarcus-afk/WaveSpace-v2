# Writy → WaveSpace: Stories API contract (v1)

WaveSpace's **Stories** page shows stories from Writy. WaveSpace's server calls this endpoint
(server-to-server – the browser never talks to Writy, so the API key stays secret).

## Request
```
GET {WRITY_STORIES_URL}?limit=12
Authorization: Bearer <shared API key>
Accept: application/json
```
- `limit`: 1–30, how many stories to return (newest first).
- Only **public** stories may be returned. Private/draft stories must never appear here.

## Response `200 OK` – `Content-Type: application/json`
```json
{
  "data": [
    {
      "id": 101,
      "title": "Dawn patrol at Carcavelos",
      "excerpt": "Glassy waist-high waves and the city still asleep…",
      "author": { "display_name": "Rita S." },
      "created_at": "2026-12-12T07:40:00Z",
      "updated_at": "2026-12-12T07:40:00Z",
      "url": "https://writingdemo.onrender.com/?page=story&id=101",
      "beach_id": 3
    }
  ],
  "meta": { "api_version": "1", "count": 1 }
}
```
| Field | Required | Notes |
|---|---|---|
| `id` | yes | stable, never reused (int or string, max 64 chars) |
| `title` | yes | plain text, max 200 chars shown |
| `excerpt` *or* `body` | recommended | plain text preferred; HTML is stripped, cut to 280 chars |
| `author.display_name` | recommended | public name only – no e-mail |
| `created_at`, `updated_at` | recommended | ISO 8601 (UTC) |
| `url` | recommended | public link to the story on Writy (`https://` only) |
| `beach_id` | optional | a WaveSpace beach id from `GET https://wavespace-v2.onrender.com/api/get_locations.php`, or `null` |

Stories without `id` or `title` are skipped by WaveSpace. Unknown extra fields are ignored, so Writy can add fields
without breaking WaveSpace.

## Errors
| Status | When | Body |
|---|---|---|
| `401` | missing/wrong API key | `{"error":{"code":"unauthorized","message":"Invalid API key"}}` |
| `429` | too many requests (optional) | same shape |
| `5xx` | Writy problem | anything |

## Versioning
The path carries the major version (`/api/v1/...`). Adding fields is not a breaking change; removing or renaming a
field needs `/api/v2/` while v1 keeps working until WaveSpace has moved.

## How WaveSpace behaves (for testing)
- Timeout **8 s**. Good answers are cached for **60 s**.
- If Writy is down, slow, refuses the key or sends non-JSON, WaveSpace shows the **last saved stories** with a notice,
  or a friendly "Writy is not answering" message if it has none. Lockers are never affected.
- WaveSpace settings on Render: `WRITY_STORIES_URL` (full URL of the endpoint) and `WRITY_API_KEY`.
- A reference implementation of this contract, used in WaveSpace's tests: `tests/mock_writy.php`.
