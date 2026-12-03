<?php

namespace App\Services;

use App\Exceptions\NaqiIncentivesException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Thin HTTP client for the Naqi Reporting Platform Incentives API v1.1.
 *
 * Follows the integration guide's contract exactly:
 *  - Bearer key from config only (never sent to, or accepted from, the app).
 *  - X-Request-Id on every call, so Naqi's logs and ours share one id.
 *  - Errors are RFC 9457 problem+json -> NaqiIncentivesException.
 *  - Retry ONLY on 429 and 503, after Retry-After, with exponential backoff
 *    and jitter, from this one layer only (section 12).
 *  - If-None-Match / 304 support for change detection (section 9).
 *
 * Every read endpoint the guide lists is exposed: ping, months, reports,
 * records, employeeIncentives, facets, schema, activity.
 */
class NaqiIncentivesClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.naqi_incentives.api_key'));
    }

    /** GET /ping — key prefix, expiry, scopes. */
    public function ping(): array
    {
        return $this->get('/ping');
    }

    /** GET /incentives/months — served months, newest first. */
    public function months(): array
    {
        return $this->get('/incentives/months');
    }

    /** GET /incentives/reports?month= — report titles, sections, Arabic column names, totals. */
    public function reports(string $month): array
    {
        return $this->get('/incentives/reports', ['month' => $month]);
    }

    /** GET /incentives/records — any period/filter/sort/fields, paged. */
    public function records(array $query = [], ?string $ifNoneMatch = null): array
    {
        return $this->get('/incentives/records', $query, $ifNoneMatch);
    }

    /** GET /employees/{personnelNumber}/incentives — one employee, no paging. */
    public function employeeIncentives(string $personnelNumber, array $query = []): array
    {
        return $this->get('/employees/'.rawurlencode($personnelNumber).'/incentives', $query);
    }

    /** GET /incentives/facets — values available for each filter in a period. */
    public function facets(array $query = []): array
    {
        return $this->get('/incentives/facets', $query);
    }

    /** GET /incentives/schema?month= — JSON Schema 2020-12 document. */
    public function schema(?string $month = null, ?string $ifNoneMatch = null): array
    {
        return $this->get('/incentives/schema', array_filter(['month' => $month]), $ifNoneMatch);
    }

    /** GET /incentives/activity — daily/weekly/monthly measured inputs. */
    public function activity(array $query = [], ?string $ifNoneMatch = null): array
    {
        return $this->get('/incentives/activity', $query, $ifNoneMatch);
    }

    /**
     * Follow a `meta.next` link exactly as Naqi returned it (same params +
     * cursor). Accepts an absolute URL, an absolute path, or a path
     * relative to the API base.
     */
    public function next(string $next): array
    {
        return $this->send($this->resolveUrl($next), [], null);
    }

    /**
     * @return array{status:int, data:mixed, meta:array, etag:?string, headers:array, request_id:string}
     */
    public function get(string $path, array $query = [], ?string $ifNoneMatch = null): array
    {
        return $this->send(rtrim((string) config('services.naqi_incentives.base_url'), '/').$path, $query, $ifNoneMatch);
    }

    protected function send(string $url, array $query, ?string $ifNoneMatch): array
    {
        if (! $this->isConfigured()) {
            throw new NaqiIncentivesException('NAQI_INCENTIVES_API_KEY is not configured.', 0, 'NOT_CONFIGURED');
        }

        $requestId = 'naqi-ess-'.Str::uuid()->toString();
        $maxRetries = (int) config('services.naqi_incentives.max_retries', 4);
        $maxWait = (int) config('services.naqi_incentives.max_retry_wait_seconds', 60);

        for ($attempt = 0; ; $attempt++) {
            $headers = ['X-Request-Id' => $requestId];
            if ($ifNoneMatch) {
                $headers['If-None-Match'] = $ifNoneMatch;
            }

            try {
                $response = Http::withToken((string) config('services.naqi_incentives.api_key'))
                    ->acceptJson()
                    ->withHeaders($headers)
                    ->connectTimeout((int) config('services.naqi_incentives.connect_timeout', 10))
                    ->timeout((int) config('services.naqi_incentives.timeout', 60))
                    ->get($url, $this->encodeQuery($query));
            } catch (ConnectionException $e) {
                // A network failure is not one of the two retryable statuses;
                // fail closed and let the next scheduled sync try again.
                throw new NaqiIncentivesException('Could not reach the Naqi Incentives API: '.$e->getMessage(), 0, 'CONNECTION_FAILED', $requestId);
            }

            $status = $response->status();

            if (in_array($status, [429, 503], true) && $attempt < $maxRetries) {
                $retryAfter = max(1, (int) ($response->header('Retry-After') ?: 5));
                $wait = min($maxWait, $retryAfter * (2 ** $attempt)) + random_int(0, 1000) / 1000;

                Log::warning('NaqiIncentives: retrying after '.$status, ['request_id' => $requestId, 'attempt' => $attempt + 1, 'wait_seconds' => $wait]);
                usleep((int) ($wait * 1_000_000));

                continue;
            }

            if ($status === 304) {
                return ['status' => 304, 'data' => null, 'meta' => [], 'etag' => $ifNoneMatch, 'headers' => $response->headers(), 'request_id' => $requestId];
            }

            if ($response->failed()) {
                throw $this->toException($response, $requestId);
            }

            $json = $response->json() ?? [];

            return [
                'status' => $status,
                'data' => $json['data'] ?? $json,
                'meta' => $json['meta'] ?? [],
                'etag' => $response->header('ETag') ?: null,
                'headers' => $response->headers(),
                'request_id' => $requestId,
            ];
        }
    }

    /**
     * Naqi list filters are comma-separated ("sections=field,delivery");
     * arrays passed in here are joined the same way. Nulls/empties dropped,
     * since unknown or empty parameters are rejected with 400 INVALID_QUERY.
     */
    protected function encodeQuery(array $query): array
    {
        $out = [];
        foreach ($query as $key => $value) {
            if (is_array($value)) {
                $value = implode(',', array_filter($value, fn ($v) => $v !== null && $v !== ''));
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            if ($value === null || $value === '') {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    protected function resolveUrl(string $next): string
    {
        if (preg_match('#^https?://#i', $next)) {
            return $next;
        }

        $base = rtrim((string) config('services.naqi_incentives.base_url'), '/');
        $basePath = rtrim((string) parse_url($base, PHP_URL_PATH), '/');

        // "/api/integrations/v1/incentives/records?..." -> strip the base path.
        if ($basePath !== '' && str_starts_with($next, $basePath)) {
            $next = substr($next, strlen($basePath));
        }

        return $base.'/'.ltrim($next, '/');
    }

    protected function toException(Response $response, string $requestId): NaqiIncentivesException
    {
        $body = $response->json() ?? [];

        // Cloud Armor's edge 429 is not problem+json — still treated as a 429.
        $message = $body['title'] ?? $body['detail'] ?? ('Naqi Incentives API returned HTTP '.$response->status());

        $exception = new NaqiIncentivesException(
            $message,
            $response->status(),
            $body['code'] ?? null,
            $body['requestId'] ?? $requestId,
            $body['invalidParams'] ?? [],
        );

        Log::error('NaqiIncentives: request failed', $exception->context());

        return $exception;
    }
}
