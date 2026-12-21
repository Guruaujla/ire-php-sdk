<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime;

use Ezee\IntegrationRuntime\Exception\RuntimeProblemException;
use Ezee\IntegrationRuntime\Internal\ResponseReader;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The Telephony API (`/v1/telephony/*`): PBX servers (FusionPBX and PBXware)
 * connected with the customer's own server address and API key.
 *
 * Reads, single writes and onboarding jobs (workflows) are live in production.
 *
 * 1. Connect: {@see connect()} (your backend sends the key) or
 *    {@see connectSession()} (the customer types it into a hosted form; read
 *    the outcome with {@see connectResult()}). Store `connection_id`.
 * 2. {@see capabilities()} says which operations this server and key can do.
 * 3. Reads are live from the PBX and never stored. Lists page with `limit`
 *    and `cursor` (`meta.next_cursor`, null on the last page).
 * 4. Audio downloads ({@see recordingAudio()}, {@see voicemailAudio()})
 *    return the PSR-7 response. Most PSR-18 clients read the whole body
 *    (up to 100 MiB) before returning. Send one `range` to resume.
 * 5. {@see settings()} and {@see updateSettings()} hold the write switch (off
 *    by default) and the declared server version.
 * 6. Writes ({@see create()}, {@see update()}, {@see delete()},
 *    {@see createPbxTenant()}, {@see deleteVoicemailMessage()}) need the
 *    write switch on and an idempotency key. Each answers the write's
 *    outcome: `200` when it finished within about 10 seconds, else `202`;
 *    then {@see waitFor()} its `job_id`. A write is sent to the PBX at most
 *    once. The same key and request answer the same write. A `failed`
 *    outcome says what to do next: {@see mayHaveBeenSent()} true means send
 *    it again with the SAME key, never a new one (the runtime reads the
 *    object back and never sends it twice); false means fix the cause
 *    ({@see errorFields()}) and send the change with a new key.
 *    `telephony.partially_applied` ({@see partiallyAppliedId()}) means the
 *    object exists: update that id to finish it, do not create it again.
 *
 * A non-2xx answer throws {@see RuntimeProblemException}; branch on its
 * problem code.
 */
final class Telephony
{
    /** PBX provider keys. */
    public const PROVIDER_KEYS = ['fusionpbx', 'pbxware'];

    /** PBX tenant resources with a list read, as they appear in the path. */
    public const LIST_RESOURCES = [
        'extensions', 'dids', 'ring-groups', 'ivrs', 'conferences', 'queues',
        'queue-agents', 'voicemail-boxes', 'cdrs', 'recordings', 'trunks', 'greetings',
    ];

    /** PBX tenant resources with a read by id. */
    public const GET_RESOURCES = [
        'extensions', 'dids', 'ring-groups', 'ivrs', 'conferences', 'queues',
        'queue-agents', 'voicemail-boxes',
    ];

    /** PBX tenant resources with create, update and delete. */
    public const WRITE_RESOURCES = self::GET_RESOURCES;

    /** The `status` values of a finished write. */
    public const TERMINAL_STATUSES = ['completed', 'failed'];

    private const VERSION = '/\A\d{1,5}(\.\d{1,5}){0,3}\z/';

    private const IDEMPOTENCY_KEY = '/\A[\x21-\x7e]{8,128}\z/';

    private readonly \Closure $sleep;

    /** @param (\Closure(float): void)|null $sleep testing seam for {@see waitFor()} */
    public function __construct(private readonly Client $client, ?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds >= 1.0 && floor($seconds) === $seconds) {
                sleep((int) $seconds);
            } else {
                usleep((int) ($seconds * 1_000_000));
            }
        };
    }

    /**
     * Connect a PBX server with its host and API key
     * (`POST /v1/connections/credentials`). Answers the connection (`201`
     * created, `200` key replaced). The key is checked with the server first,
     * stored encrypted and never returned. Retrying with the same
     * `$idempotencyKey` and body returns the first outcome.
     *
     * @param array<string, string>|null $minVersions          lowest version you accept, per provider key
     * @param list<string>|null          $requiredCapabilities operation ids the key must be able to do
     * @return array<string, mixed>
     */
    public function connect(
        string $tenantId,
        string $providerKey,
        string $host,
        string $apiKey,
        string $idempotencyKey,
        ?string $connectionId = null,
        ?string $version = null,
        ?array $minVersions = null,
        ?array $requiredCapabilities = null,
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        self::requireOneOf('providerKey', $providerKey, self::PROVIDER_KEYS);
        ResponseReader::requireNonEmpty('host', $host);
        ResponseReader::requireNonEmpty('apiKey', $apiKey);
        ResponseReader::requireNonEmpty('idempotencyKey', $idempotencyKey);
        $body = [
            'tenant_id' => $tenantId,
            'provider_key' => $providerKey,
            'credentials' => ['host' => $host, 'api_key' => $apiKey],
            'idempotency_key' => $idempotencyKey,
        ];
        if ($connectionId !== null) {
            ResponseReader::requireNonEmpty('connectionId', $connectionId);
            $body['connection_id'] = $connectionId;
        }
        if ($version !== null) {
            self::requireVersion('version', $version);
            $body['version'] = $version;
        }
        // An empty PHP array would encode as `[]`, which the API refuses: an
        // empty map means no minimum, so it is left out.
        if ($minVersions !== null && $minVersions !== []) {
            foreach ($minVersions as $value) {
                self::requireVersion('minVersions', $value);
            }
            $body['min_versions'] = $minVersions;
        }
        if ($requiredCapabilities !== null) {
            $body['required_capabilities'] = $requiredCapabilities;
        }

        return ResponseReader::json($this->client->send('POST', '/v1/connections/credentials', $body), [200, 201]);
    }

    /**
     * A single-use hosted form where the customer enters the server address,
     * API key and (optionally) version
     * (`POST /v1/connections/credentials/connect-session`). Send their browser
     * to `connect_url` (a secret: do not log it). On return, confirm with
     * {@see connectResult()} before you trust `connection_id`.
     *
     * @param array<string, string>|null $minVersions lowest version you accept, per provider key
     * @return array<string, mixed>
     */
    public function connectSession(
        string $tenantId,
        string $providerKey,
        string $returnUrl,
        ?string $state = null,
        ?string $connectionId = null,
        ?array $minVersions = null,
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        self::requireOneOf('providerKey', $providerKey, self::PROVIDER_KEYS);
        ResponseReader::requireNonEmpty('returnUrl', $returnUrl);
        $body = ['tenant_id' => $tenantId, 'provider_key' => $providerKey, 'return_url' => $returnUrl];
        if ($state !== null) {
            $body['state'] = $state;
        }
        if ($connectionId !== null) {
            ResponseReader::requireNonEmpty('connectionId', $connectionId);
            $body['connection_id'] = $connectionId;
        }
        // An empty PHP array would encode as `[]`, which the API refuses: an
        // empty map means no minimum, so it is left out.
        if ($minVersions !== null && $minVersions !== []) {
            foreach ($minVersions as $value) {
                self::requireVersion('minVersions', $value);
            }
            $body['min_versions'] = $minVersions;
        }

        return ResponseReader::json($this->client->send('POST', '/v1/connections/credentials/connect-session', $body), [201]);
    }

    /**
     * The signed outcome of a {@see connectSession()} ({@see Connections::result()}).
     *
     * @return array{session_id: string, provider_key: string, status: string, reason: string|null, connection_id: string|null, principal_ref: string|null, expires_at: int|null}
     */
    public function connectResult(string $tenantId, string $sessionId): array
    {
        return (new Connections($this->client))->result($tenantId, $sessionId);
    }

    /**
     * The write switch and the server version of a PBX connection.
     *
     * @return array<string, mixed>
     */
    public function settings(string $tenantId, string $connectionId): array
    {
        return $this->read($tenantId, self::base($connectionId) . '/settings');
    }

    /**
     * Turn writes on or off, or set the declared version. Arguments left null
     * keep their value. Answers the settings after the change.
     *
     * @return array<string, mixed>
     */
    public function updateSettings(string $tenantId, string $connectionId, ?bool $writesEnabled = null, ?string $version = null): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        $body = [];
        if ($writesEnabled !== null) {
            $body['writes_enabled'] = $writesEnabled;
        }
        if ($version !== null) {
            self::requireVersion('version', $version);
            $body['version'] = $version;
        }
        if ($body === []) {
            throw new \InvalidArgumentException('send writesEnabled, version, or both');
        }

        return ResponseReader::json($this->client->send(
            'PATCH',
            ResponseReader::query(self::base($connectionId) . '/settings', ['tenant_id' => $tenantId]),
            $body,
        ));
    }

    /**
     * What this PBX connection can do: each operation id is `supported` or
     * names a `reason` (and the `missing` permissions of the API key).
     * `$refresh` probes the server again instead of reading the stored probe.
     *
     * @return array<string, mixed>
     */
    public function capabilities(string $tenantId, string $connectionId, bool $refresh = false): array
    {
        return $this->read($tenantId, self::base($connectionId) . '/capabilities', ['refresh' => $refresh ? 'true' : null]);
    }

    /**
     * The PBX tenants (customer domains) on this server, one page.
     *
     * @return array<string, mixed>
     */
    public function pbxTenants(string $tenantId, string $connectionId, ?int $limit = null, ?string $cursor = null): array
    {
        return $this->read($tenantId, self::base($connectionId) . '/pbx-tenants', ['limit' => $limit, 'cursor' => $cursor]);
    }

    /**
     * The server's service packages (PBXware), one page: the names a PBX
     * tenant's `package` takes. FusionPBX has none (`vendor_limitation`).
     *
     * @return array<string, mixed>
     */
    public function packages(string $tenantId, string $connectionId, ?int $limit = null, ?string $cursor = null): array
    {
        return $this->read($tenantId, self::base($connectionId) . '/packages', ['limit' => $limit, 'cursor' => $cursor]);
    }

    /**
     * One PBX tenant.
     *
     * @return array<string, mixed>
     */
    public function pbxTenant(string $tenantId, string $connectionId, string $pbxTenant): array
    {
        return $this->read($tenantId, self::tenantBase($connectionId, $pbxTenant));
    }

    /**
     * One page of a PBX tenant's resources: one of {@see LIST_RESOURCES}.
     * `cdrs` needs `start` and `end` (at most 31 days apart) and also takes
     * `extension` and `direction`; `recordings` takes `start` and `end` (both
     * or neither). Every list takes `limit` (1 to 200) and `cursor`.
     *
     * @param array<string, string|int> $query `limit`, `cursor`, `start`, `end`, `extension`, `direction`
     * @return array<string, mixed>
     */
    public function list(string $tenantId, string $connectionId, string $pbxTenant, string $resource, array $query = []): array
    {
        self::requireOneOf('resource', $resource, self::LIST_RESOURCES);
        $unknown = array_diff(array_keys($query), ['limit', 'cursor', 'start', 'end', 'extension', 'direction']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('unknown query field: ' . implode(', ', $unknown));
        }
        if ($resource === 'cdrs' && (! isset($query['start']) || ! isset($query['end']))) {
            throw new \InvalidArgumentException('cdrs needs start and end');
        }
        if ($resource !== 'cdrs' && (isset($query['extension']) || isset($query['direction']))) {
            throw new \InvalidArgumentException('extension and direction are cdrs filters');
        }
        if ($resource !== 'cdrs' && $resource !== 'recordings' && (isset($query['start']) || isset($query['end']))) {
            throw new \InvalidArgumentException('start and end are cdrs and recordings filters');
        }

        return $this->read($tenantId, self::tenantBase($connectionId, $pbxTenant) . '/' . $resource, [
            'start' => $query['start'] ?? null,
            'end' => $query['end'] ?? null,
            'extension' => $query['extension'] ?? null,
            'direction' => $query['direction'] ?? null,
            'limit' => $query['limit'] ?? null,
            'cursor' => $query['cursor'] ?? null,
        ]);
    }

    /**
     * One resource by id: one of {@see GET_RESOURCES}.
     *
     * @return array<string, mixed>
     */
    public function get(string $tenantId, string $connectionId, string $pbxTenant, string $resource, string $id): array
    {
        self::requireOneOf('resource', $resource, self::GET_RESOURCES);
        ResponseReader::requireNonEmpty('id', $id);

        return $this->read($tenantId, self::tenantBase($connectionId, $pbxTenant) . '/' . $resource . '/' . rawurlencode($id));
    }

    /**
     * An extension's SIP sign-in details (username, password, domain).
     * Secret: never log or store the answer longer than you need it.
     *
     * @return array<string, mixed>
     */
    public function sipCredentials(string $tenantId, string $connectionId, string $pbxTenant, string $extension): array
    {
        ResponseReader::requireNonEmpty('extension', $extension);

        return $this->read($tenantId, self::tenantBase($connectionId, $pbxTenant) . '/extensions/' . rawurlencode($extension) . '/sip-credentials');
    }

    /**
     * One page of an extension's voicemail messages.
     *
     * @return array<string, mixed>
     */
    public function voicemailMessages(string $tenantId, string $connectionId, string $pbxTenant, string $extension, ?int $limit = null, ?string $cursor = null): array
    {
        ResponseReader::requireNonEmpty('extension', $extension);

        return $this->read(
            $tenantId,
            self::tenantBase($connectionId, $pbxTenant) . '/extensions/' . rawurlencode($extension) . '/voicemail/messages',
            ['limit' => $limit, 'cursor' => $cursor],
        );
    }

    /**
     * A PBX tenant's call counts between `$start` and `$end` (RFC 3339, at
     * most 366 days apart).
     *
     * @return array<string, mixed>
     */
    public function stats(string $tenantId, string $connectionId, string $pbxTenant, string $start, string $end): array
    {
        ResponseReader::requireNonEmpty('start', $start);
        ResponseReader::requireNonEmpty('end', $end);

        return $this->read($tenantId, self::tenantBase($connectionId, $pbxTenant) . '/stats', ['start' => $start, 'end' => $end]);
    }

    /**
     * Download a call recording's audio. Returns the PSR-7 response (`200`
     * whole file, `206` with one `$range` such as `bytes=0-1023`). Most PSR-18
     * clients read the whole body before returning; your HTTP client's own
     * timeout applies to it. Throws {@see RuntimeProblemException} for any other status.
     */
    public function recordingAudio(string $tenantId, string $connectionId, string $pbxTenant, string $recording, ?string $range = null): ResponseInterface
    {
        ResponseReader::requireNonEmpty('recording', $recording);

        return $this->audio($tenantId, self::tenantBase($connectionId, $pbxTenant) . '/recordings/' . rawurlencode($recording) . '/audio', $range);
    }

    /** Download a voicemail message's audio, like {@see recordingAudio()}. */
    public function voicemailAudio(string $tenantId, string $connectionId, string $pbxTenant, string $extension, string $message, ?string $range = null): ResponseInterface
    {
        ResponseReader::requireNonEmpty('extension', $extension);
        ResponseReader::requireNonEmpty('message', $message);

        return $this->audio(
            $tenantId,
            self::tenantBase($connectionId, $pbxTenant) . '/extensions/' . rawurlencode($extension) . '/voicemail/messages/' . rawurlencode($message) . '/audio',
            $range,
        );
    }

    /**
     * Create a resource in a PBX tenant
     * (`POST .../pbx-tenants/{pbx_tenant}/<resource>`), e.g. an extension
     * `['number' => '201', 'name' => 'Front desk']`. Answers the write's
     * outcome; `result.id` is the PBX's id of the new object.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function create(string $tenantId, string $connectionId, string $pbxTenant, string $resource, string $idempotencyKey, array $body): array
    {
        self::requireOneOf('resource', $resource, self::WRITE_RESOURCES);

        return $this->write($tenantId, 'POST', self::tenantBase($connectionId, $pbxTenant) . '/' . $resource, $idempotencyKey, $body);
    }

    /**
     * Change a resource (`PATCH .../<resource>/{id}`). Fields left out keep
     * their value.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(string $tenantId, string $connectionId, string $pbxTenant, string $resource, string $id, string $idempotencyKey, array $body): array
    {
        self::requireOneOf('resource', $resource, self::WRITE_RESOURCES);
        ResponseReader::requireNonEmpty('id', $id);

        return $this->write($tenantId, 'PATCH', self::tenantBase($connectionId, $pbxTenant) . '/' . $resource . '/' . rawurlencode($id), $idempotencyKey, $body);
    }

    /**
     * Delete a resource (`DELETE .../<resource>/{id}`).
     *
     * @return array<string, mixed>
     */
    public function delete(string $tenantId, string $connectionId, string $pbxTenant, string $resource, string $id, string $idempotencyKey): array
    {
        self::requireOneOf('resource', $resource, self::WRITE_RESOURCES);
        ResponseReader::requireNonEmpty('id', $id);

        return $this->write($tenantId, 'DELETE', self::tenantBase($connectionId, $pbxTenant) . '/' . $resource . '/' . rawurlencode($id), $idempotencyKey, null);
    }

    /**
     * Create a PBX tenant on the server (`POST .../pbx-tenants`). PBXware
     * takes about 90 seconds: expect a `202` and {@see waitFor()} it.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createPbxTenant(string $tenantId, string $connectionId, string $idempotencyKey, array $body): array
    {
        return $this->write($tenantId, 'POST', self::base($connectionId) . '/pbx-tenants', $idempotencyKey, $body);
    }

    /**
     * Change a PBX tenant (rename, suspend, resume). Needs `writes_enabled`
     * and the server owner's switch (`server_admin_writes_enabled`, set by an
     * app owner in the developer portal); otherwise `403
     * telephony.server_admin_writes_disabled`.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function updatePbxTenant(string $tenantId, string $connectionId, string $pbxTenant, string $idempotencyKey, array $body): array
    {
        return $this->write($tenantId, 'PATCH', self::tenantBase($connectionId, $pbxTenant), $idempotencyKey, $body);
    }

    /**
     * Delete a PBX tenant; refused unless `$confirmCode` is its current code.
     * Needs the server owner's switch, like {@see updatePbxTenant()}.
     *
     * @return array<string, mixed>
     */
    public function deletePbxTenant(string $tenantId, string $connectionId, string $pbxTenant, string $confirmCode, string $idempotencyKey): array
    {
        ResponseReader::requireNonEmpty('confirmCode', $confirmCode);

        return $this->write($tenantId, 'DELETE', self::tenantBase($connectionId, $pbxTenant), $idempotencyKey, null, ['confirm_code' => $confirmCode]);
    }

    /**
     * Delete one voicemail message of an extension.
     *
     * @return array<string, mixed>
     */
    public function deleteVoicemailMessage(string $tenantId, string $connectionId, string $pbxTenant, string $extension, string $message, string $idempotencyKey): array
    {
        ResponseReader::requireNonEmpty('extension', $extension);
        ResponseReader::requireNonEmpty('message', $message);

        return $this->write(
            $tenantId,
            'DELETE',
            self::tenantBase($connectionId, $pbxTenant) . '/extensions/' . rawurlencode($extension) . '/voicemail/messages/' . rawurlencode($message),
            $idempotencyKey,
            null,
        );
    }

    /**
     * Read a write's outcome by its `job_id` (`GET /v1/telephony/operations/{job_id}`).
     *
     * @return array<string, mixed>
     */
    public function operation(string $tenantId, string $jobId): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('jobId', $jobId);

        // 202 while the write is running, 200 once final.
        return ResponseReader::json($this->client->send(
            'GET',
            ResponseReader::query('/v1/telephony/operations/' . rawurlencode($jobId), ['tenant_id' => $tenantId]),
        ), [200, 202]);
    }

    /**
     * Poll a write until it finished, or until `$timeoutSeconds` passed.
     * Returns the last outcome read: check {@see isFinished()}. A 429, a 5xx
     * or a network failure on a read is waited out against the deadline;
     * other refusals throw {@see RuntimeProblemException}. Polls with the
     * client's 429 retries disabled.
     *
     * @return array<string, mixed>
     */
    public function waitFor(string $tenantId, string $jobId, int $timeoutSeconds = 180, float $intervalSeconds = 1.0): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('jobId', $jobId);
        $poller = new self($this->client->withoutRetry(), $this->sleep);
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        $interval = max(0.5, $intervalSeconds);
        $last = null;
        while (true) {
            $transient = null;
            try {
                $last = $poller->operation($tenantId, $jobId);
                if (self::isFinished($last)) {
                    return $last;
                }
                $delay = $interval;
            } catch (RuntimeProblemException $problem) {
                if ($problem->httpStatus !== 429 && $problem->httpStatus < 500) {
                    throw $problem;
                }
                $transient = $problem;
                $delay = (float) max($interval, $problem->retryAfterSeconds ?? 0);
            } catch (NetworkExceptionInterface $transport) {
                $transient = $transport;
                $delay = $interval;
            }
            if (microtime(true) + $delay > $deadline) {
                if ($last === null) {
                    throw $transient ?? new \LogicException('unreachable: no read and no error');
                }

                return $last;
            }
            ($this->sleep)($delay);
            $interval = min($interval * 1.5, 15.0);
        }
    }

    /**
     * Whether a write's outcome is final (`completed` or `failed`).
     *
     * @param array<string, mixed> $outcome
     */
    public static function isFinished(array $outcome): bool
    {
        return in_array($outcome['status'] ?? null, self::TERMINAL_STATUSES, true);
    }

    /**
     * Whether a finished write's result is unknown
     * (`telephony.outcome_unknown`): it may or may not have reached the PBX.
     * Send the same request again with the SAME idempotency key.
     * {@see mayHaveBeenSent()} covers this and every other failure that needs
     * the same key.
     *
     * @param array<string, mixed> $outcome
     */
    public static function isOutcomeUnknown(array $outcome): bool
    {
        return (self::errorOf($outcome)['code'] ?? null) === 'telephony.outcome_unknown';
    }

    /**
     * Whether a failed write may have reached the PBX
     * (`error.may_have_been_sent`). True: send the same request again with
     * the SAME idempotency key, never a new one; the runtime reads the object
     * back and never sends it twice. False for a write without an `error`,
     * and for a failure after which nothing more can happen under this key:
     * fix the cause and send the change with a new key. A failed outcome
     * without the field counts as true.
     *
     * @param array<string, mixed> $outcome
     */
    public static function mayHaveBeenSent(array $outcome): bool
    {
        $error = self::errorOf($outcome);

        return $error !== null && ($error['may_have_been_sent'] ?? null) !== false;
    }

    /**
     * The PBX id of an object a write created or changed only in part
     * (`telephony.partially_applied`, `error.id`), else null. Finish it with
     * {@see update()} of this id; do not create it again.
     *
     * @param array<string, mixed> $outcome
     */
    public static function partiallyAppliedId(array $outcome): ?string
    {
        $error = self::errorOf($outcome);
        if ($error === null || ($error['code'] ?? null) !== 'telephony.partially_applied') {
            return null;
        }
        $id = $error['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The field names a failed write names in `error.fields` (empty when none).
     *
     * @param array<string, mixed> $outcome
     * @return list<string>
     */
    public static function errorFields(array $outcome): array
    {
        $fields = self::errorOf($outcome)['fields'] ?? null;
        if (! is_array($fields)) {
            return [];
        }

        return array_values(array_filter($fields, 'is_string'));
    }

    /**
     * @param array<string, mixed> $outcome
     * @return array<mixed>|null
     */
    private static function errorOf(array $outcome): ?array
    {
        $error = $outcome['error'] ?? null;

        return is_array($error) ? $error : null;
    }

    /**
     * @param array<mixed>|null     $body
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function write(string $tenantId, string $method, string $path, string $idempotencyKey, ?array $body, array $query = []): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        if (preg_match(self::IDEMPOTENCY_KEY, $idempotencyKey) !== 1) {
            throw new \InvalidArgumentException('idempotencyKey must be 8 to 128 printable ASCII characters without spaces');
        }
        if ($body !== null && array_is_list($body) && $body !== []) {
            throw new \InvalidArgumentException('body must be an array of the resource\'s fields, keyed by name');
        }
        // An empty PHP array would encode as a JSON list: send an object.
        $payload = $body === null ? null : ($body === [] ? '{}' : $body);

        return ResponseReader::json(
            $this->client->send(
                $method,
                ResponseReader::query($path, ['tenant_id' => $tenantId, ...$query]),
                $payload,
                ['Idempotency-Key' => $idempotencyKey],
            ),
            [200, 202],
        );
    }

    /**
     * @param array<string, string|int|null> $query
     * @return array<string, mixed>
     */
    private function read(string $tenantId, string $path, array $query = []): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query($path, ['tenant_id' => $tenantId, ...$query])));
    }

    private function audio(string $tenantId, string $path, ?string $range): ResponseInterface
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        if ($range !== null) {
            ResponseReader::requireNonEmpty('range', $range);
        }
        $response = $this->client->send(
            'GET',
            ResponseReader::query($path, ['tenant_id' => $tenantId]),
            null,
            $range === null ? [] : ['Range' => $range],
        );
        $status = $response->getStatusCode();
        if ($status === 200 || $status === 206) {
            return $response;
        }
        // Throws the problem the answer carries.
        ResponseReader::json($response, []);

        throw new \UnexpectedValueException('unreachable');
    }

    private static function base(string $connectionId): string
    {
        ResponseReader::requireNonEmpty('connectionId', $connectionId);

        return '/v1/telephony/connections/' . rawurlencode($connectionId);
    }

    private static function tenantBase(string $connectionId, string $pbxTenant): string
    {
        ResponseReader::requireNonEmpty('pbxTenant', $pbxTenant);

        return self::base($connectionId) . '/pbx-tenants/' . rawurlencode($pbxTenant);
    }

    /** @param list<string> $allowed */
    private static function requireOneOf(string $name, string $value, array $allowed): void
    {
        if (! in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException($name . ' must be one of: ' . implode(', ', $allowed));
        }
    }

    private static function requireVersion(string $name, string $value): void
    {
        if (preg_match(self::VERSION, $value) !== 1) {
            throw new \InvalidArgumentException($name . ' must be a dotted numeric version such as 7.2');
        }
    }
}
