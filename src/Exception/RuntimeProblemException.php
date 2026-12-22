<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Exception;

/**
 * A non-2xx runtime response, carrying the stable problem `code`.
 *
 * Branch on {@see $problemCode} or {@see decision()}, never on the message:
 * `title` and `detail` are prose and change without a version bump.
 */
final class RuntimeProblemException extends \RuntimeException
{
    /** Fix the request body/identifiers, then resend with the SAME idempotency key. */
    public const FIX_REQUEST = 'fix_request';

    /** Wait (Retry-After) and resend the SAME request with a fresh signature. */
    public const RETRY_SAME_REQUEST = 'retry_same_request';

    /** A release gate or provisioning refused it. Do not loop; ask the operator. */
    public const ASK_OPERATOR = 'ask_operator';

    /** Identity or outcome is uncertain. Stop; poll the original job or reconcile. Never re-key. */
    public const STOP_AND_RECONCILE = 'stop_and_reconcile';

    /** Signing or credentials are wrong. Check app/key/secret and clock. */
    public const FIX_CREDENTIALS = 'fix_credentials';

    /**
     * Accounting: the connection's setup is missing something (a mapping, a
     * record-type setting, a link, the connection itself). Nothing was sent.
     * Fix the setup, then resend the SAME saved request unchanged.
     */
    public const FIX_SETUP = 'fix_setup';

    /**
     * Accounting: the document cannot be written as sent (it changed in the
     * provider, the amount or tax is wrong, the number exists, the period is
     * closed). Nothing was sent. Refresh it and have a person review it; a
     * corrected document is a new business event with a NEW idempotency key.
     */
    public const REVIEW_AND_RESUBMIT = 'review_and_resubmit';

    /**
     * Accounting: this document or action is outside what the connection
     * syncs (dated before the sync start date, or unsupported by the
     * provider). Keep it in the ERP only; do not retry.
     */
    public const DO_NOT_SYNC = 'do_not_sync';

    /**
     * Every documented neutral accounting code (accounting-operations.md
     * "Errors"). An `accounting.*` code not listed here is unknown and
     * decides stop_and_reconcile; `accounting.provider_refused` carries a
     * native refusal and follows its HTTP status.
     *
     * @var array<string, string>
     */
    private const ACCOUNTING_DECISIONS = [
        'accounting.mapping_missing' => self::FIX_SETUP,
        'accounting.record_type_disabled' => self::FIX_SETUP,
        'accounting.document_unlinked' => self::FIX_SETUP,
        'accounting.document_deleted' => self::DO_NOT_SYNC,
        'accounting.no_accounting_connection' => self::FIX_SETUP,
        'accounting.multiple_accounting_connections' => self::FIX_SETUP,
        'accounting.connection_exists' => self::FIX_SETUP,
        'accounting.reconnect_required' => self::FIX_SETUP,
        'accounting.revision_conflict' => self::REVIEW_AND_RESUBMIT,
        'accounting.amount_exceeded' => self::REVIEW_AND_RESUBMIT,
        'accounting.invoice_has_payment' => self::REVIEW_AND_RESUBMIT,
        'accounting.tax_mismatch' => self::REVIEW_AND_RESUBMIT,
        'accounting.document_exists' => self::REVIEW_AND_RESUBMIT,
        'accounting.period_closed' => self::REVIEW_AND_RESUBMIT,
        'accounting.before_sync_start' => self::DO_NOT_SYNC,
        'accounting.capability_unsupported' => self::DO_NOT_SYNC,
        'accounting.provider_unavailable' => self::RETRY_SAME_REQUEST,
        'accounting.rate_limited' => self::RETRY_SAME_REQUEST,
        'accounting.operation_in_progress' => self::RETRY_SAME_REQUEST,
        'accounting.operation_disabled' => self::ASK_OPERATOR,
        'accounting.snapshot_not_enabled' => self::ASK_OPERATOR,
        'accounting.snapshot_refused' => self::ASK_OPERATOR,
        'accounting.snapshot_refresh_too_soon' => self::RETRY_SAME_REQUEST,
        'accounting.snapshot_capacity' => self::RETRY_SAME_REQUEST,
        'accounting.snapshot_conflict' => self::RETRY_SAME_REQUEST,
        'accounting.snapshot_unsupported' => self::FIX_REQUEST,
        'accounting.snapshot_not_found' => self::FIX_REQUEST,
        'accounting.snapshot_not_ready' => self::RETRY_SAME_REQUEST,
        'accounting.bind_job_not_enabled' => self::ASK_OPERATOR,
        'accounting.bind_job_refused' => self::ASK_OPERATOR,
        'accounting.bind_job_in_progress' => self::RETRY_SAME_REQUEST,
        'accounting.bind_job_unsupported' => self::FIX_REQUEST,
        'accounting.bind_job_too_large' => self::FIX_REQUEST,
        'accounting.bind_job_not_found' => self::FIX_REQUEST,
        'accounting.match_too_many' => self::FIX_REQUEST,
        'accounting.mapping_conflict' => self::FIX_REQUEST,
        'accounting.reference_invalid' => self::FIX_REQUEST,
        'accounting.unsupported_change' => self::FIX_REQUEST,
        'accounting.settings_conflict' => self::FIX_REQUEST,
        'accounting.reference_not_found' => self::FIX_REQUEST,
        'accounting.mapping_not_found' => self::FIX_REQUEST,
        'accounting.connection_not_found' => self::FIX_REQUEST,
        'accounting.operation_not_found' => self::FIX_REQUEST,
        'accounting.invalid_input' => self::FIX_REQUEST,
        'accounting.idempotency_conflict' => self::STOP_AND_RECONCILE,
        'accounting.link_conflict' => self::STOP_AND_RECONCILE,
        'accounting.write_uncertain' => self::STOP_AND_RECONCILE,
        'accounting.refund_incomplete' => self::STOP_AND_RECONCILE,
    ];

    /**
     * Meetings API problem codes (docs-site/content/meetings.md "Errors";
     * Meetings QA D-F3). Unknown `meetings.*` codes fall through to the
     * generic status rules below.
     */
    private const MEETINGS_DECISIONS = [
        'meetings.connection_not_found' => self::FIX_REQUEST,
        'meetings.meeting_not_found' => self::FIX_REQUEST,
        'meetings.operation_not_found' => self::FIX_REQUEST,
        'meetings.capability_unsupported' => self::FIX_REQUEST,
        'meetings.external_ref_conflict' => self::FIX_REQUEST,
        'meetings.meeting_ended' => self::FIX_REQUEST,
        'meetings.idempotency_conflict' => self::FIX_REQUEST,
        'meetings.update_superseded' => self::REVIEW_AND_RESUBMIT,
        'meetings.request_superseded' => self::REVIEW_AND_RESUBMIT,
        'meetings.provider_error' => self::REVIEW_AND_RESUBMIT,
        'meetings.meeting_not_active' => self::DO_NOT_SYNC,
        'meetings.meeting_not_started' => self::RETRY_SAME_REQUEST,
        'meetings.create_in_progress' => self::RETRY_SAME_REQUEST,
        'meetings.update_in_progress' => self::RETRY_SAME_REQUEST,
        'meetings.rate_limited' => self::RETRY_SAME_REQUEST,
        'meetings.state_unavailable' => self::RETRY_SAME_REQUEST,
        'meetings.connection_not_active' => self::FIX_SETUP,
        'meetings.account_changed' => self::FIX_SETUP,
        'meetings.operation_disabled' => self::ASK_OPERATOR,
        'meetings.provider_unavailable' => self::ASK_OPERATOR,
    ];

    /** Calendar API refusals (`/v1/calendar/*`); a calendar write is never financial, so nothing to reconcile. */
    private const CALENDAR_DECISIONS = [
        'calendar.invalid_query' => self::FIX_REQUEST,
        'calendar.invalid_cursor' => self::FIX_REQUEST,
        'calendar.request_rejected' => self::FIX_REQUEST,
        'calendar.connection_not_found' => self::FIX_REQUEST,
        'calendar.calendar_not_found' => self::FIX_REQUEST,
        'calendar.calendar_read_only' => self::FIX_REQUEST,
        'connect.principal_ref_invalid' => self::FIX_REQUEST,
        'calendar.event_not_found' => self::FIX_REQUEST,
        'calendar.operation_not_found' => self::FIX_REQUEST,
        'calendar.capability_unsupported' => self::FIX_REQUEST,
        'calendar.event_exists' => self::FIX_REQUEST,
        'calendar.event_deleted' => self::FIX_REQUEST,
        'calendar.calendar_mismatch' => self::FIX_REQUEST,
        'calendar.idempotency_conflict' => self::FIX_REQUEST,
        'calendar.request_superseded' => self::REVIEW_AND_RESUBMIT,
        'calendar.provider_error' => self::REVIEW_AND_RESUBMIT,
        'calendar.create_uncertain' => self::REVIEW_AND_RESUBMIT,
        'calendar.update_uncertain' => self::REVIEW_AND_RESUBMIT,
        'calendar.delete_uncertain' => self::REVIEW_AND_RESUBMIT,
        'calendar.event_gone' => self::REVIEW_AND_RESUBMIT,
        'calendar.event_id_conflict' => self::REVIEW_AND_RESUBMIT,
        'calendar.rate_limit_exhausted' => self::REVIEW_AND_RESUBMIT,
        'calendar.result_unverifiable' => self::REVIEW_AND_RESUBMIT,
        'calendar.insufficient_scopes' => self::FIX_SETUP,
        'calendar.connection_not_active' => self::FIX_SETUP,
        'calendar.account_changed' => self::FIX_SETUP,
        'calendar.rate_limited' => self::RETRY_SAME_REQUEST,
        'calendar.provider_unavailable' => self::RETRY_SAME_REQUEST,
        'calendar.state_unavailable' => self::RETRY_SAME_REQUEST,
        'calendar.event_busy' => self::RETRY_SAME_REQUEST,
        'calendar.operation_disabled' => self::ASK_OPERATOR,
        'calendar.provider_not_configured' => self::ASK_OPERATOR,
    ];

    /**
     * Email API codes (email.md "Errors"), generated from the runtime's
     * closed email error catalog.
     *
     * @var array<string, string>
     */
    private const EMAIL_DECISIONS = [
        'email.send_uncertain' => self::REVIEW_AND_RESUBMIT,
        'email.provider_refused' => self::REVIEW_AND_RESUBMIT,
        'email.provider_limit' => self::REVIEW_AND_RESUBMIT,
        'email.provider_rate_limited' => self::REVIEW_AND_RESUBMIT,
        'email.reconnect_required' => self::FIX_SETUP,
        'email.insufficient_scopes' => self::FIX_SETUP,
        'email.admin_blocked' => self::FIX_SETUP,
        'email.connection_not_active' => self::FIX_SETUP,
        'email.operation_disabled' => self::ASK_OPERATOR,
        'email.not_admitted' => self::REVIEW_AND_RESUBMIT,
        'email.provider_error' => self::REVIEW_AND_RESUBMIT,
        'email.connection_not_found' => self::FIX_REQUEST,
        'email.provider_not_enabled' => self::FIX_SETUP,
        'email.provider_unavailable' => self::RETRY_SAME_REQUEST,
        'email.state_unavailable' => self::RETRY_SAME_REQUEST,
        'email.rate_limited' => self::RETRY_SAME_REQUEST,
        'email.idempotency_conflict' => self::FIX_REQUEST,
        'email.external_ref_used' => self::FIX_REQUEST,
        'email.retry_of_not_found' => self::FIX_REQUEST,
        'email.retry_of_not_retryable' => self::FIX_REQUEST,
        'email.retry_of_already_retried' => self::FIX_REQUEST,
        'email.too_many_recipients' => self::FIX_REQUEST,
        'email.message_too_large' => self::FIX_REQUEST,
        'email.attachment_not_found' => self::FIX_REQUEST,
        'email.attachments_unsupported' => self::FIX_REQUEST,
        'email.attachment_too_large' => self::FIX_REQUEST,
        'email.attachment_length_required' => self::FIX_REQUEST,
        'email.admission_refused' => self::ASK_OPERATOR,
        'email.operation_not_found' => self::FIX_REQUEST,
        'email.message_not_found' => self::FIX_REQUEST,
    ];

    /** Context API codes (context.md "Errors"). Every route only reads, so sending again is always safe. */
    private const CONTEXT_DECISIONS = [
        'context.invalid_input' => self::FIX_REQUEST,
        'context.connection_not_found' => self::FIX_REQUEST,
        'context.record_not_found' => self::FIX_REQUEST,
        'context.category_not_supported' => self::FIX_REQUEST,
        'context.index_not_ready' => self::RETRY_SAME_REQUEST,
        'context.index_too_large' => self::FIX_REQUEST,
        'context.watch_limit_reached' => self::FIX_REQUEST,
        'context.reconnect_required' => self::FIX_SETUP,
        'context.rate_limited' => self::RETRY_SAME_REQUEST,
        'context.provider_unavailable' => self::RETRY_SAME_REQUEST,
    ];

    /** @var list<string> */
    private const KNOWN_DECISIONS = [
        self::FIX_REQUEST,
        self::RETRY_SAME_REQUEST,
        self::ASK_OPERATOR,
        self::STOP_AND_RECONCILE,
        self::FIX_CREDENTIALS,
        self::FIX_SETUP,
        self::REVIEW_AND_RESUBMIT,
        self::DO_NOT_SYNC,
    ];

    /**
     * What clears an accounting `fix_setup` refusal, for a runtime that does
     * not send `resend_when` yet.
     *
     * @var array<string, string>
     */
    private const RESEND_WHEN = [
        'accounting.mapping_missing' => 'mapping_ready',
        'accounting.document_unlinked' => 'document_linked',
        'accounting.record_type_disabled' => 'setting_changed',
        'accounting.no_accounting_connection' => 'connection_changed',
        'accounting.multiple_accounting_connections' => 'connection_changed',
        'accounting.connection_exists' => 'connection_changed',
        'accounting.reconnect_required' => 'connection_changed',
        'connection.read_only' => 'connection_changed',
    ];

    /**
     * @param array<string, mixed>|null $problem the decoded problem+json body, when there was one
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $problemCode,
        public readonly ?string $requestId = null,
        public readonly ?array $problem = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct(sprintf('Integration Runtime returned HTTP %d (%s)', $httpStatus, $problemCode), $httpStatus);
    }

    /**
     * The documented ERP action for this response
     * (docs-site/content/index.md "HTTP decision table"; neutral
     * `accounting.*` codes per accounting-operations.md "Errors", and
     * `meetings.*` codes per meetings.md "Errors").
     * New values may be added; treat an unknown one as stop_and_reconcile.
     *
     * `oauth.disconnect_retryable` (503) and `oauth.lifecycle_busy` (409)
     * decide retry_same_request: retry once with the SAME idempotency key and
     * fresh signature, then escalate. `connection.recovery_pending` (409)
     * decides ask_operator.
     */
    public function decision(): string
    {
        // A runtime that sends `decision` in the body is the authority for
        // its own codes (runtime 2026-12-04 and later); this table is the
        // fallback for an older runtime or a body without one.
        $fromBody = $this->problem['decision'] ?? null;
        if (is_string($fromBody) && $fromBody !== '') {
            // A decision this SDK does not know fails closed: the runtime
            // changed its guidance, so the local table's answer is stale.
            return in_array($fromBody, self::KNOWN_DECISIONS, true)
                ? $fromBody
                : self::STOP_AND_RECONCILE;
        }

        return $this->localDecision();
    }

    /**
     * Whether resending the SAME request later can succeed. False means it
     * fails identically until something changes: do not resend it on a
     * timer. Read from the body's `retryable` when present; otherwise true
     * only for a `retry_same_request` decision. (The outbox still keeps a
     * 5xx pending; see OutboxDecision::for().)
     */
    public function retryable(): bool
    {
        $fromBody = $this->problem['retryable'] ?? null;
        if (is_bool($fromBody)) {
            return $fromBody;
        }

        return $this->decision() === self::RETRY_SAME_REQUEST;
    }

    /**
     * For an accounting `fix_setup` refusal, what has to happen before the
     * same request is resent unchanged: `mapping_ready` (the named
     * mapping is written), `document_linked`
     * (`accounting.document.status_changed`), `setting_changed` (the ERP
     * turns the record type on), or `connection_changed` (`connection.*`).
     * Null for anything else. New values may be added.
     */
    public function resendWhen(): ?string
    {
        $fromBody = $this->problem['resend_when'] ?? null;
        if (is_string($fromBody) && $fromBody !== '') {
            return $fromBody;
        }
        if ($this->decision() !== self::FIX_SETUP) {
            return null;
        }

        return self::RESEND_WHEN[$this->problemCode] ?? null;
    }

    /** The decision from this SDK's own tables, ignoring the body. */
    private function localDecision(): string
    {
        $code = $this->problemCode;
        if (isset(self::ACCOUNTING_DECISIONS[$code])) {
            return self::ACCOUNTING_DECISIONS[$code];
        }
        if (isset(self::MEETINGS_DECISIONS[$code])) {
            return self::MEETINGS_DECISIONS[$code];
        }
        if (isset(self::CALENDAR_DECISIONS[$code])) {
            return self::CALENDAR_DECISIONS[$code];
        }
        if (isset(self::EMAIL_DECISIONS[$code])) {
            return self::EMAIL_DECISIONS[$code];
        }
        if (isset(self::CONTEXT_DECISIONS[$code])) {
            return self::CONTEXT_DECISIONS[$code];
        }
        if (str_starts_with($code, 'accounting.') && $code !== 'accounting.provider_refused') {
            // A financial-write refusal this SDK does not know: never mutate and resend.
            return self::STOP_AND_RECONCILE;
        }
        if ($this->httpStatus === 429 || $code === 'tenant_enablement_unavailable') {
            return self::RETRY_SAME_REQUEST;
        }
        if ($this->httpStatus === 401) {
            return $code === 'hmac.nonce_reused' ? self::RETRY_SAME_REQUEST : self::FIX_CREDENTIALS;
        }
        if ($this->httpStatus === 403) {
            return self::ASK_OPERATOR;
        }
        if ($code === 'oauth.disconnect_retryable' || $code === 'oauth.lifecycle_busy') {
            // Disconnect/lifecycle contention: retry once with the SAME key, then escalate.
            return self::RETRY_SAME_REQUEST;
        }
        if ($code === 'connection.recovery_pending') {
            // In-doubt writes must be settled by the operator before a disconnect.
            return self::ASK_OPERATOR;
        }
        if ($code === 'connection.read_only') {
            // A read-only connection: reconnect it with full access, then resend.
            return self::FIX_SETUP;
        }
        if ($code === 'connect.access_change_blocked') {
            // Writes are still in flight; connect read-only again once they finish.
            return self::RETRY_SAME_REQUEST;
        }
        if ($this->httpStatus === 409 && $code === 'recipe_version_retired') {
            return self::FIX_REQUEST;
        }
        if ($this->httpStatus === 409 || $this->httpStatus >= 500) {
            return self::STOP_AND_RECONCILE;
        }

        return self::FIX_REQUEST;
    }
}
