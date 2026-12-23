<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime;

/**
 * A verified delivery (schema_version 1): a `sync_job.*` event with
 * {@see $job}, `accounting.document.status_changed` with {@see $document},
 * `quickbooks.transaction.status_changed` with {@see $transaction}, a
 * `connection.*` event (status or `connection.health_changed`) with
 * {@see $connection}, or `meeting.artifacts_ready`
 * with {@see $meeting}. An
 * event type this SDK version does not know yet is still accepted (forward
 * compatible): read it from {@see $payload}. Dedupe on {@see $deliveryId};
 * route on {@see $tenantId}.
 * `job` is a snapshot at `occurred_at`; GET the job when ordering or current
 * state matters.
 */
final readonly class WebhookEvent
{
    public const ACCOUNTING_DOCUMENT_STATUS_CHANGED = 'accounting.document.status_changed';

    public const QUICKBOOKS_TRANSACTION_STATUS_CHANGED = 'quickbooks.transaction.status_changed';

    public const CONNECTION_CONNECTED = 'connection.connected';

    public const CONNECTION_RECONNECT_REQUIRED = 'connection.reconnect_required';

    public const CONNECTION_DISCONNECTED = 'connection.disconnected';

    /** The `connection.*` event types this SDK version knows. */
    public const CONNECTION_EVENTS = [self::CONNECTION_CONNECTED, self::CONNECTION_RECONNECT_REQUIRED, self::CONNECTION_DISCONNECTED];

    /**
     * Calls to a connection's provider keep failing and the runtime paused
     * them (`data.connection.health` = `failing`), or a real call succeeded
     * again (`recovered`). One event per change; any provider, PBX included.
     * Explicit-only. Keep the newest `occurred_at` per connection.
     */
    public const CONNECTION_HEALTH_CHANGED = 'connection.health_changed';

    /**
     * A connection's customer index finished building, so
     * {@see Context::lookup()} answers for it. `data` carries `connection_id`,
     * `provider_key`, `provider_account_id`, `category`, `record_count` and
     * `built_at`. One per build, and one when more
     * than 100 customers were added at once. Explicit-only.
     */
    public const CONTEXT_INDEX_READY = 'context.index.ready';

    /**
     * A customer your app watches changed in the accounting system: read its
     * summary again with {@see Context::summary()}. `data` carries
     * `connection_id`, `provider_key`, `provider_account_id`, `category`,
     * `record_type`, `provider_ref`, `sequence`, `change` (`updated`,
     * `merged`, `deactivated` or `deleted`) and `merged_into`. Skip an event
     * whose `sequence` is not higher than the last one handled for that
     * customer. Explicit-only.
     */
    public const CONTEXT_RECORD_CHANGED = 'context.record.changed';

    /**
     * A customer was added in the accounting system: a phone or email that
     * matched nobody may match now, so look it up again with
     * {@see Context::lookup()}. `data` carries `connection_id`,
     * `provider_key`, `provider_account_id`, `category`, `record_type` and
     * `provider_ref`. More than 100 at once arrive as one
     * {@see self::CONTEXT_INDEX_READY} instead, so list both. Explicit-only.
     */
    public const CONTEXT_RECORD_CREATED = 'context.record.created';

    /** A meeting's recording and transcript links: stage `available`, then `final`. Explicit-only. */
    public const MEETING_ARTIFACTS_READY = 'meeting.artifacts_ready';

    /**
     * Mappings an earlier write was refused for (`accounting.mapping_missing`)
     * were written: resend those writes once. `data` carries `connection_id`,
     * `provider_key`, `ready_at`, `mappings` (`kind`, `erp_code`,
     * `waiting_writes`) and `more`. Explicit-only. Read the writes with
     * {@see Accounting::waitingWrites()} (`status: ready`).
     */
    public const ACCOUNTING_MAPPING_READY = 'accounting.mapping.ready';

    /** Sent only when an app owner asks for a test event; acknowledge it and do nothing else. */
    public const WEBHOOK_TEST = 'webhook.test';

    /**
     * @param array<string, mixed> $job      `data.sync_job`; empty for an accounting document event
     * @param array<string, mixed> $payload  the full verified body
     * @param array<string, mixed> $document `data.document` of an accounting document event; empty otherwise
     * @param array<string, mixed> $transaction `data.transaction` of a QuickBooks transaction event; empty otherwise
     * @param array<string, mixed> $connection `data.connection` of a `connection.*` event
     *   (id, provider_key, status, previous_status, reason) or of `connection.health_changed`
     *   (id, provider_key, health, last_error_code); empty otherwise
     * @param array<string, mixed> $meeting `data.meeting` of `meeting.artifacts_ready` (meeting_ref,
     *   external_ref, connection_id, provider_key, stage, status, reason, final, recordings,
     *   transcripts, checked_at); empty otherwise
     */
    public function __construct(
        public string $deliveryId,
        public string $eventId,
        public string $eventType,
        public string $occurredAt,
        public string $appId,
        public string $tenantId,
        public array $job,
        public array $payload,
        public array $document = [],
        public array $transaction = [],
        public array $connection = [],
        public array $meeting = [],
    ) {}

    /** @param array<string, mixed> $body */
    public static function fromArray(array $body): self
    {
        $strings = [];
        foreach (['delivery_id', 'event_id', 'event_type', 'occurred_at', 'app_id', 'tenant_id'] as $key) {
            $value = $body[$key] ?? null;
            if (! is_string($value) || $value === '') {
                throw new \UnexpectedValueException('Webhook payload is missing ' . $key);
            }
            $strings[$key] = $value;
        }
        $data = $body['data'] ?? null;
        $type = $strings['event_type'];
        $sectionName = match (true) {
            $type === self::ACCOUNTING_DOCUMENT_STATUS_CHANGED => 'document',
            $type === self::QUICKBOOKS_TRANSACTION_STATUS_CHANGED => 'transaction',
            in_array($type, self::CONNECTION_EVENTS, true) => 'connection',
            $type === self::CONNECTION_HEALTH_CHANGED => 'connection',
            $type === self::MEETING_ARTIFACTS_READY => 'meeting',
            str_starts_with($type, 'sync_job.') => 'sync_job',
            default => null,
        };
        $normalized = [];
        if ($sectionName !== null) {
            $section = is_array($data) ? ($data[$sectionName] ?? null) : null;
            if (! is_array($section)) {
                throw new \UnexpectedValueException('Webhook payload is missing data.' . $sectionName);
            }
            foreach ($section as $key => $value) {
                $normalized[(string) $key] = $value;
            }
        }

        return new self(
            $strings['delivery_id'],
            $strings['event_id'],
            $type,
            $strings['occurred_at'],
            $strings['app_id'],
            $strings['tenant_id'],
            $sectionName === 'sync_job' ? $normalized : [],
            $body,
            $sectionName === 'document' ? $normalized : [],
            $sectionName === 'transaction' ? $normalized : [],
            $sectionName === 'connection' ? $normalized : [],
            $sectionName === 'meeting' ? $normalized : [],
        );
    }

    /** The connection of an accounting document event, a `connection.*` event or a meeting event. */
    public function connectionId(): ?string
    {
        if (isset($this->connection['id']) && is_string($this->connection['id'])) {
            return $this->connection['id'];
        }
        if (isset($this->meeting['connection_id']) && is_string($this->meeting['connection_id'])) {
            return $this->meeting['connection_id'];
        }
        $data = $this->payload['data'] ?? null;

        return is_array($data) && isset($data['connection_id']) && is_string($data['connection_id']) ? $data['connection_id'] : null;
    }

    /** Increases with every change of the document; ignore an event lower than one already applied. */
    public function sequence(): ?int
    {
        $data = $this->payload['data'] ?? null;

        return is_array($data) && isset($data['sequence']) && is_int($data['sequence']) ? $data['sequence'] : null;
    }

    /** True for `connection.connected`, `connection.reconnect_required` and `connection.disconnected`. */
    public function isConnectionEvent(): bool
    {
        return in_array($this->eventType, self::CONNECTION_EVENTS, true);
    }

    /** `data.connection.status` of a `connection.*` event: connected, reconnect_required or disconnected. */
    public function connectionStatus(): ?string
    {
        return isset($this->connection['status']) && is_string($this->connection['status']) ? $this->connection['status'] : null;
    }

    /** True for `connection.health_changed`. */
    public function isConnectionHealthEvent(): bool
    {
        return $this->eventType === self::CONNECTION_HEALTH_CHANGED;
    }

    /** `data.connection.health` of `connection.health_changed`: failing or recovered. */
    public function connectionHealth(): ?string
    {
        return isset($this->connection['health']) && is_string($this->connection['health']) ? $this->connection['health'] : null;
    }

    /** `data.connection.provider_key` of a `connection.*` event, e.g. quickbooks or xero. */
    public function connectionProviderKey(): ?string
    {
        return isset($this->connection['provider_key']) && is_string($this->connection['provider_key']) ? $this->connection['provider_key'] : null;
    }

    /** `data.meeting.meeting_ref` of `meeting.artifacts_ready`. */
    public function meetingRef(): ?string
    {
        return isset($this->meeting['meeting_ref']) && is_string($this->meeting['meeting_ref']) ? $this->meeting['meeting_ref'] : null;
    }

    /** `data.meeting.stage` of `meeting.artifacts_ready`: available (more may follow) or final. */
    public function meetingArtifactsStage(): ?string
    {
        return isset($this->meeting['stage']) && is_string($this->meeting['stage']) ? $this->meeting['stage'] : null;
    }

    public function jobId(): ?string
    {
        return isset($this->job['id']) && is_string($this->job['id']) ? $this->job['id'] : null;
    }

    public function operationKey(): ?string
    {
        return isset($this->job['operation_key']) && is_string($this->job['operation_key']) ? $this->job['operation_key'] : null;
    }

    public function externalObjectId(): ?string
    {
        return isset($this->job['external_object_id']) && is_string($this->job['external_object_id']) ? $this->job['external_object_id'] : null;
    }
}
