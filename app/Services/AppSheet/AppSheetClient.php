<?php

namespace App\Services\AppSheet;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Calls the AppSheet API v2 (POST /apps/{appId}/tables/{table}/Action). Only outbound HTTPS: AppSheet never calls EMS.
 *
 * Add and Edit run AppSheet's bots and formulas as if a user made the change, which is why EMS uses the API instead
 * of writing the Google Sheet directly. Add is not retried at the HTTP level (a timed-out Add may have worked);
 * callers look rows up with find() first, so a retried push never adds a row twice.
 */
class AppSheetClient
{
    /** AppSheet's UNIQUEID() style: 8 lowercase hexadecimal characters. */
    public static function newId(): string
    {
        return bin2hex(random_bytes(4));
    }

    public function isConfigured(): bool
    {
        return filled(config('services.appsheet.app_id')) && filled(config('services.appsheet.access_key'));
    }

    public function isEnabled(): bool
    {
        return (bool) config('services.appsheet.enabled') && $this->isConfigured();
    }

    /**
     * Rows of a table matching an AppSheet expression, e.g. find('insps', '[insp_id] = "a1b2c3d4"').
     *
     * @return list<array<string, mixed>>
     */
    public function find(string $table, ?string $condition = null): array
    {
        $properties = $condition === null ? [] : ['Selector' => sprintf('Filter(%s, %s)', $table, $condition)];

        return $this->action($table, 'Find', [], $properties, retry: true);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function add(string $table, array $rows, ?string $runAsEmail = null): array
    {
        return $rows === [] ? [] : $this->action($table, 'Add', $rows, $this->runAs($runAsEmail), retry: false);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  each row must contain the table's key column
     * @return list<array<string, mixed>>
     */
    public function edit(string $table, array $rows, ?string $runAsEmail = null): array
    {
        return $rows === [] ? [] : $this->action($table, 'Edit', $rows, $this->runAs($runAsEmail), retry: true);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  only the key column is needed
     * @return list<array<string, mixed>>
     */
    public function delete(string $table, array $rows, ?string $runAsEmail = null): array
    {
        return $rows === [] ? [] : $this->action($table, 'Delete', $rows, $this->runAs($runAsEmail), retry: true);
    }

    /**
     * A string value for an AppSheet expression, e.g. '[insp_id] = '.AppSheetClient::quote($id).
     */
    public static function quote(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $properties
     * @return list<array<string, mixed>>
     */
    private function action(string $table, string $action, array $rows, array $properties, bool $retry): array
    {
        if (! $this->isConfigured()) {
            throw new AppSheetException('AppSheet is not configured: set APPSHEET_APP_ID and APPSHEET_ACCESS_KEY in .env.');
        }

        $url = sprintf('/apps/%s/tables/%s/Action', rawurlencode((string) config('services.appsheet.app_id')), rawurlencode($table));

        $payload = [
            'Action' => $action,
            // en-US: dates are sent and read as month/day/year, the same as the sheet.
            'Properties' => ['Locale' => 'en-US'] + $properties,
            'Rows' => $rows,
        ];

        try {
            $response = $this->request($retry)->post($url, $payload);
        } catch (ConnectionException $exception) {
            throw new AppSheetException("AppSheet could not be reached ({$action} {$table}): {$exception->getMessage()}", previous: $exception);
        }

        if ($response->failed()) {
            throw new AppSheetException(sprintf('AppSheet refused %s on %s (HTTP %d): %s', $action, $table, $response->status(), $this->errorDetail($response)));
        }

        return $this->rowsFrom($response);
    }

    private function request(bool $retry): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) config('services.appsheet.base_url'), '/'))
            ->withHeaders(['ApplicationAccessKey' => (string) config('services.appsheet.access_key')])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout((int) config('services.appsheet.timeout', 30));

        // Only safe-to-repeat calls are retried, and only on connection problems or AppSheet's own 5xx / 429.
        return $retry
            ? $request->retry(2, 1000, fn (Throwable $exception): bool => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && ($exception->response->serverError() || $exception->response->status() === 429)), throw: false)
            : $request;
    }

    /**
     * AppSheet answers {"Rows": [...]} for Add / Edit / Delete and a plain list for Find. An empty body is a success
     * with no rows.
     *
     * @return list<array<string, mixed>>
     */
    private function rowsFrom(Response $response): array
    {
        $body = trim($response->body());

        if ($body === '') {
            return [];
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new AppSheetException('AppSheet answered with something that is not JSON: '.Str::limit($body, 200));
        }

        $rows = array_is_list($data) ? $data : ($data['Rows'] ?? []);

        return array_values(array_filter($rows, 'is_array'));
    }

    private function errorDetail(Response $response): string
    {
        $data = $response->json();

        $detail = is_array($data) ? ($data['detail'] ?? $data['title'] ?? null) : null;

        return Str::limit(is_string($detail) ? $detail : $response->body(), 300);
    }

    /**
     * @return array<string, string>
     */
    private function runAs(?string $email): array
    {
        return filled($email) ? ['RunAsUserEmail' => (string) $email] : [];
    }
}
