<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime;

use Ezee\IntegrationRuntime\Internal\ResponseReader;

/**
 * Provider-neutral accounting: one integration for QuickBooks today and other
 * accounting providers later. No method takes a provider; the runtime resolves
 * the tenant's accounting connection and the ERP-to-provider mappings.
 *
 * Payloads carry ERP ids, ERP codes and decimal-string money only. Their
 * shapes are in docs-site/content/accounting-operations.md, with a
 * validator-checked example per operation in accounting-operations.json.
 *
 * Idempotency is the caller's job: derive the key once from the business
 * event, store it with the ERP document, and send the SAME key and payload on
 * every retry. An exact retry returns the original job; a different payload
 * under the same key is refused. Writes to an existing document carry the
 * ERP's own last revision and before-state; a mismatch is refused with
 * accounting.revision_conflict and must not be retried blindly.
 */
final class Accounting
{
    /** Neutral operation keys, in the runtime's catalog order. */
    public const OPERATIONS = [
        'accounting.customer.upsert',
        'accounting.item.upsert',
        'accounting.invoice.create',
        'accounting.invoice.update',
        'accounting.invoice.void',
        'accounting.invoice.delete',
        'accounting.payment.create',
        'accounting.payment.void',
        'accounting.payment.delete',
        'accounting.payment.update',
        'accounting.refund.create',
        'accounting.credit_memo.create',
        'accounting.credit_memo.apply',
        'accounting.prepayment.create',
        'accounting.prepayment.apply',
        'accounting.prepayment.unapply',
        'accounting.prepayment.refund',
        'accounting.prepayment.void',
    ];

    /**
     * Creates that accept `erp_created_at`: the sync start date is compared
     * with when the ERP created the document instead of its document date.
     */
    public const CREATED_AT_OPERATIONS = [
        'accounting.invoice.create',
        'accounting.payment.create',
        'accounting.refund.create',
        'accounting.credit_memo.create',
        'accounting.credit_memo.apply',
        'accounting.prepayment.create',
        'accounting.prepayment.refund',
    ];

    /** Document types the refresh read covers. */
    public const REFRESH_DOCUMENT_TYPES = ['invoice', 'payment'];

    /** Documents {@see pdf()} can download. */
    public const PDF_DOCUMENT_TYPES = ['invoice', 'credit_memo'];

    /**
     * Provider record types the onboarding list, match and bind cover.
     * `prepayment` is a customer's open credit in the provider (an opening
     * balance entered there), bound to an ERP prepayment id.
     */
    public const RECORD_ENTITIES = ['customer', 'item', 'tax_code', 'prepayment'];

    /** Record types {@see startBindJob()} and {@see bindJobResults()} accept. */
    public const BIND_JOB_ENTITIES = ['customer', 'item', 'tax_code'];

    /** Record types {@see startSnapshot()} and {@see latestSnapshot()} accept. */
    public const SNAPSHOT_ENTITIES = ['customer', 'item'];

    public function __construct(private readonly Client $client) {}

    /**
     * Build the exact operation body without sending it, e.g. to persist it
     * before the first attempt so a retry can resend identical bytes.
     * `$connectionId` is optional: without it the runtime uses the tenant's
     * one active accounting connection. `$erpCreatedAt` (creates only) is when
     * the ERP created the document; pass it in the tenant's timezone. The
     * sync start date is then compared with its calendar date, so a document
     * created after the connection but dated earlier is admitted. It is not
     * part of the request identity: adding it to a resend keeps the same key.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function buildRequest(
        string $operation,
        string $tenantId,
        string $erpId,
        string $idempotencyKey,
        array $payload,
        ?string $connectionId = null,
        ?\DateTimeInterface $erpCreatedAt = null,
    ): array {
        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException('Unsupported accounting operation: ' . $operation);
        }
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        if ($erpId === '' || strlen($erpId) > 128) {
            throw new \InvalidArgumentException('erpId must be the ERP document id (1-128 characters)');
        }
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 128) {
            throw new \InvalidArgumentException('idempotencyKey must be a stable 1-128 character business-event key');
        }
        if ($payload === []) {
            throw new \InvalidArgumentException('payload must not be empty');
        }
        $request = [
            'tenant_id' => $tenantId,
            'operation' => $operation,
            'erp_id' => $erpId,
            'idempotency_key' => $idempotencyKey,
            'payload' => $payload,
        ];
        if ($connectionId !== null) {
            ResponseReader::requireNonEmpty('connectionId', $connectionId);
            $request['connection_id'] = $connectionId;
        }
        if ($erpCreatedAt !== null) {
            if (! in_array($operation, self::CREATED_AT_OPERATIONS, true)) {
                throw new \InvalidArgumentException('erpCreatedAt is accepted only on creates: ' . implode(', ', self::CREATED_AT_OPERATIONS));
            }
            // RFC 3339 in the value's own timezone, so its calendar date is the tenant's.
            $request['erp_created_at'] = $erpCreatedAt->format(\DATE_RFC3339);
        }

        return $request;
    }

    /**
     * Submit a request built by {@see buildRequest()} (or loaded from where you
     * persisted it). Use this to retry: same array, freshly signed. Poll the
     * receipt with {@see status()}.
     *
     * @param array<string, mixed> $request
     */
    public function submit(array $request): OperationReceipt
    {
        return OperationReceipt::fromArray(ResponseReader::json($this->client->send('POST', '/v1/accounting/operations', $request), [202]));
    }

    /** @param array<string, mixed> $payload */
    public function execute(string $operation, string $tenantId, string $erpId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->submit(self::buildRequest($operation, $tenantId, $erpId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt));
    }

    /**
     * On QuickBooks, a create whose name a customer, vendor or employee
     * already uses (letter case ignored) is refused at submit with 409
     * `accounting.document_exists` naming the record. When
     * `candidate_provider_id` is set (a customer), bind that record instead;
     * otherwise (a vendor or employee) rename the customer in the ERP.
     *
     * @param array<string, mixed> $payload `customer` {name, email?, currency, phone?, first_name?, last_name?, company_name?, billing_address?, shipping_address?}
     */
    public function upsertCustomer(string $tenantId, string $erpCustomerId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.customer.upsert', $tenantId, $erpCustomerId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * On QuickBooks, a create whose name an item already uses is refused at
     * submit with 409 `accounting.document_exists` (`candidate_provider_id`
     * names it: bind it instead), and an update whose `type` differs from the
     * provider item with 409 `accounting.unsupported_change`.
     *
     * @param array<string, mixed> $payload `item` {name, type (service or non_inventory), income_account, unit_price, description?, sku?}
     */
    public function upsertItem(string $tenantId, string $erpItemId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.item.upsert', $tenantId, $erpItemId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * `expected_totals.tax_rounding` is `per_line` (the default) or, on
     * QuickBooks where the capability feature tax.rounding_per_rate is
     * supported, `per_rate` (one half-up amount per tax component on its
     * whole base).
     *
     * @param array<string, mixed> $payload `invoice`, `expected_totals`
     */
    public function createInvoice(string $tenantId, string $erpInvoiceId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.invoice.create', $tenantId, $erpInvoiceId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * On QuickBooks, a new total below what the payments paid (features
     * invoice.lower_below_paid and invoice.lower_below_paid_multi_payment)
     * returns a result with `payments`: each payment's `applied_before`,
     * `applied_amount`, `unlinked` and, for a prepayment, `application_ids`
     * (unapply them when it is unlinked).
     *
     * @param array<string, mixed> $payload `change_id`, `invoice`, `expected_totals`, `before`
     */
    public function updateInvoice(string $tenantId, string $erpInvoiceId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.invoice.update', $tenantId, $erpInvoiceId, $idempotencyKey, $payload, $connectionId);
    }

    /** @param array<string, mixed> $payload `void_id`, `invoice` with its `expected_revision` and `before_totals` */
    public function voidInvoice(string $tenantId, string $erpInvoiceId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.invoice.void', $tenantId, $erpInvoiceId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * QuickBooks only (Xero answers 422 `accounting.capability_unsupported`;
     * void instead). A payment applied to the invoice stays, unapplied. The
     * deleted invoice's `erp_id` is never reused. Disabled until qualified and
     * enabled for the app.
     *
     * @param array<string, mixed> $payload `delete_id`, `invoice` with its `expected_revision` and `before_totals`
     */
    public function deleteInvoice(string $tenantId, string $erpInvoiceId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.invoice.delete', $tenantId, $erpInvoiceId, $idempotencyKey, $payload, $connectionId);
    }

    /** @param array<string, mixed> $payload `payment`, `invoice` {erp_id, expected_revision, expected_balance} */
    public function createPayment(string $tenantId, string $erpPaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.payment.create', $tenantId, $erpPaymentId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * QuickBooks voids the payment (it stays, with total 0.00; result `status`
     * `voided`). Xero has no void, so it deletes the payment (result `status`
     * `deleted`, `revision` `deleted`). Disabled until qualified and enabled
     * for the app (403 `accounting.operation_disabled`). The call returns a
     * 202 receipt; refusals arrive as the job's `error.code` when polled. The
     * job fails with `accounting.unsupported_change` for a payment named by a
     * refund written through the runtime, a deposited QuickBooks payment, a
     * reconciled or batch Xero payment, or a QuickBooks delete of a voided
     * payment; with `accounting.period_closed` for a closed period. Repeating
     * the same reversal of a payment already voided or deleted completes with
     * no write.
     *
     * @param array<string, mixed> $payload `void_id`, `payment` {expected_revision}
     */
    public function voidPayment(string $tenantId, string $erpPaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.payment.void', $tenantId, $erpPaymentId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * Deletes the payment on QuickBooks and Xero (result `status` `deleted`).
     * Same refusals as voidPayment(). The deleted payment's `erp_id` is never
     * reused: a create under it is 409 `accounting.document_exists`. Disabled
     * until qualified and enabled for the app.
     *
     * @param array<string, mixed> $payload `delete_id`, `payment` {expected_revision}
     */
    public function deletePayment(string $tenantId, string $erpPaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.payment.delete', $tenantId, $erpPaymentId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * QuickBooks only (Xero answers 422 `accounting.capability_unsupported`:
     * delete the payment and create a new one under a new `erp_id`). A new
     * amount is applied up to the invoice's open balance plus what the payment
     * already applies, and the rest stays unapplied; a lower amount lowers
     * the application with it. If QuickBooks still refuses the amount against
     * the payment's charges (fault 6000), the job fails with
     * `accounting.unsupported_change`. The result carries `unapplied_amount`
     * and `invoice.revision`. Same refusals as voidPayment(); disabled until
     * qualified and enabled for the app.
     *
     * @param array<string, mixed> $payload `change_id`, `payment` {expected_revision, and any of amount, date, payment_method, deposit_account, reference}
     */
    public function updatePayment(string $tenantId, string $erpPaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.payment.update', $tenantId, $erpPaymentId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * `expected_totals.tax_rounding` as on createInvoice() (default `per_line`),
     * or `remainder` on QuickBooks where the capability feature
     * tax.rounding_remainder is supported: each component's tax may be the
     * `per_rate` amount or one cent above or below it ("tax before minus tax
     * after"); send `tax_lines` with it.
     *
     * @param array<string, mixed> $payload `refund`, `expected_totals`, `original_invoice`, `original_payment`
     */
    public function createRefund(string $tenantId, string $erpRefundId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.refund.create', $tenantId, $erpRefundId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * Without `original_invoice` (and with no `original_erp_line_id` on any
     * line), a standalone credit memo: customer credit with no invoice behind
     * it, later applied with applyCreditMemo to any invoice of the customer.
     *
     * `expected_totals.tax_rounding` as on createInvoice() (default `per_line`),
     * or `remainder` as on createRefund() when `original_invoice` is sent.
     *
     * @param array<string, mixed> $payload `credit_memo`, `expected_totals`, `original_invoice`?
     */
    public function createCreditMemo(string $tenantId, string $erpCreditMemoId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.credit_memo.create', $tenantId, $erpCreditMemoId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /** @param array<string, mixed> $payload `application`, `credit_memo` {erp_id}, `invoice` with its `before_totals` */
    public function applyCreditMemo(string $tenantId, string $erpApplicationId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.credit_memo.apply', $tenantId, $erpApplicationId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * Records money received before its invoice (a retainer or wallet top-up)
     * as customer credit: a QuickBooks unapplied payment, a Xero overpayment
     * (Xero requires the mapped deposit_account). Ships disabled: refused with
     * 422 `accounting.operation_disabled` until qualified and enabled.
     *
     * @param array<string, mixed> $payload `prepayment` {date, amount, currency, customer {erp_id}, deposit_account?, payment_method?, reference?, private_note?}
     */
    public function createPrepayment(string $tenantId, string $erpPrepaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.prepayment.create', $tenantId, $erpPrepaymentId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * Applies part or all of a prepayment's remaining credit to an invoice.
     * QuickBooks with "Automatically apply credits" on may already have applied
     * it; the result reports the applications QuickBooks holds. Xero records
     * an allocation dated `date`, or the later of the invoice and prepayment
     * dates; the result's `application.date` is the date Xero stored.
     *
     * @param array<string, mixed> $payload `prepayment` {erp_id}, `invoice` {erp_id}, `application` {amount, date?}
     */
    public function applyPrepayment(string $tenantId, string $erpApplicationId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.prepayment.apply', $tenantId, $erpApplicationId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * Reverses one application: the invoice reopens and the credit returns to
     * the prepayment.
     *
     * @param array<string, mixed> $payload `unapply_id`
     */
    public function unapplyPrepayment(string $tenantId, string $erpApplicationId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.prepayment.unapply', $tenantId, $erpApplicationId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * Returns unused prepayment credit to the customer.
     *
     * @param array<string, mixed> $payload `prepayment` {erp_id}, `refund` {date, amount, refund_account, reference?}
     */
    public function refundPrepayment(string $tenantId, string $erpRefundId, string $idempotencyKey, array $payload, ?string $connectionId = null, ?\DateTimeInterface $erpCreatedAt = null): OperationReceipt
    {
        return $this->execute('accounting.prepayment.refund', $tenantId, $erpRefundId, $idempotencyKey, $payload, $connectionId, $erpCreatedAt);
    }

    /**
     * QuickBooks only (Xero cannot delete a prepayment: refund the remaining
     * credit instead). Refused while any application or refund is open.
     *
     * @param array<string, mixed> $payload `void_id`
     */
    public function voidPrepayment(string $tenantId, string $erpPrepaymentId, string $idempotencyKey, array $payload, ?string $connectionId = null): OperationReceipt
    {
        return $this->execute('accounting.prepayment.void', $tenantId, $erpPrepaymentId, $idempotencyKey, $payload, $connectionId);
    }

    /**
     * Status of an accepted operation: `queued`, `processing`, `completed` with
     * the neutral `result` (provider id, revision, totals, line ids), or
     * a terminal failure (`failed`, `dead_lettered`, ...) with a neutral
     * `error.code`.
     *
     * @return array<string, mixed>
     */
    public function status(string $tenantId, string $jobId): array
    {
        ResponseReader::requireNonEmpty('jobId', $jobId);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            '/v1/accounting/operations/' . rawurlencode($jobId),
            ['tenant_id' => $tenantId],
        )));
    }

    /**
     * Providers the app can connect, their capabilities and mapping kinds, and
     * the tenant's accounting `connection` (`connection_state` connected, none
     * or multiple).
     *
     * @return array<string, mixed>
     */
    public function providers(string $tenantId): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query('/v1/accounting/providers', ['tenant_id' => $tenantId])));
    }

    /**
     * The tenant's one active accounting connection id, for the per-connection
     * reads below. Throws when the tenant has none or several (writes are
     * refused then too; disconnect the extra connection with
     * {@see Connections::disconnect()}, passing its stored provider_account_id).
     */
    public function connectionId(string $tenantId): string
    {
        $body = $this->providers($tenantId);
        $connection = $body['connection'] ?? null;
        $id = is_array($connection) ? ($connection['connection_id'] ?? null) : null;
        if (($body['connection_state'] ?? null) !== 'connected' || ! is_string($id) || $id === '') {
            $state = $body['connection_state'] ?? null;
            throw new \UnexpectedValueException('Tenant has no single accounting connection (state: ' . (is_string($state) ? $state : 'unknown') . ').');
        }

        return $id;
    }

    /**
     * A document's current provider state from a fresh provider read: its new
     * `revision`, `status`, `total_amount` and `balance`, and for an invoice
     * `net_amount`, `total_tax` and `tax_lines` (the `before.totals` shape;
     * `tax_lines` is null when a rate is not mapped). Use it after
     * accounting.revision_conflict or to pick up a payment made elsewhere.
     *
     * @return array<string, mixed>
     */
    public function refresh(string $tenantId, string $connectionId, string $documentType, string $erpId): array
    {
        if (! in_array($documentType, self::REFRESH_DOCUMENT_TYPES, true)) {
            throw new \InvalidArgumentException('documentType must be one of ' . implode(', ', self::REFRESH_DOCUMENT_TYPES));
        }

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::connectionPath($connectionId) . '/documents/' . $documentType . '/' . rawurlencode($erpId),
            ['tenant_id' => $tenantId],
        )));
    }

    /**
     * The customer's online view-and-pay link of an invoice this connection
     * wrote, read from the provider now: QuickBooks InvoiceLink, Xero
     * OnlineInvoiceUrl. `url` is null when the provider has none (QuickBooks
     * online payments off or no customer email; a Xero invoice not yet
     * approved). Read it again
     * before you send it rather than storing it.
     *
     * @return array<string, mixed> `provider_key`, `erp_id`, `provider_id`, `url`
     */
    public function onlineLink(string $tenantId, string $connectionId, string $erpInvoiceId): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::connectionPath($connectionId) . '/documents/invoice/' . rawurlencode($erpInvoiceId) . '/online-link',
            ['tenant_id' => $tenantId],
        )));
    }

    /**
     * The PDF the provider renders now for an invoice or credit memo this
     * connection wrote (QuickBooks invoice/credit memo, Xero invoice/credit
     * note), as raw bytes. At most 4 MiB; a larger one is a 503
     * accounting.provider_unavailable.
     *
     * `$documentType` is `invoice` or `credit_memo`.
     *
     * @return string the PDF bytes
     */
    public function pdf(string $tenantId, string $connectionId, string $documentType, string $erpId): string
    {
        if (! in_array($documentType, self::PDF_DOCUMENT_TYPES, true)) {
            throw new \InvalidArgumentException('documentType must be one of ' . implode(', ', self::PDF_DOCUMENT_TYPES));
        }
        $response = $this->client->send('GET', ResponseReader::query(
            self::connectionPath($connectionId) . '/documents/' . $documentType . '/' . rawurlencode($erpId) . '/pdf',
            ['tenant_id' => $tenantId],
        ));
        if ($response->getStatusCode() !== 200) {
            ResponseReader::json($response);
        }
        $body = (string) $response->getBody();
        if (! str_starts_with($body, '%PDF-')) {
            throw new \UnexpectedValueException('Integration Runtime PDF response is not a PDF.');
        }

        return $body;
    }

    /**
     * Record the ERP line ids of an invoice created earlier through
     * quickbooks(), so update, refund and credit memo can name its lines. Send
     * every line, either as `{erp_line_id, provider_line_id}` or exactly as it
     * was created (`erp_line_id`, `item`, `tax_code`, `amount`, ...).
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed> `provider_id`, `lines`, `outcome` recorded|unchanged
     */
    public function link(string $tenantId, string $connectionId, string $erpInvoiceId, array $lines, ?string $providerId = null): array
    {
        if ($lines === []) {
            throw new \InvalidArgumentException('lines must list every line of the invoice');
        }
        $body = ['tenant_id' => $tenantId, 'lines' => $lines];
        if ($providerId !== null) {
            $body['provider_id'] = $providerId;
        }

        return ResponseReader::json($this->client->send(
            'PUT',
            self::connectionPath($connectionId) . '/documents/invoice/' . rawurlencode($erpInvoiceId) . '/link',
            $body,
        ));
    }

    /**
     * Look up one provider record of a mapping kind (tax code, payment method,
     * account) by its exact provider id or exact name, e.g. to confirm the
     * record an admin picked before {@see setMapping()}. Pass exactly one of
     * `$providerRef` or `$name`. To offer a list, use {@see referenceOptions()}.
     * The record carries `usable` and, when false, `unusable_reason`
     * (`inactive`, `not_usable_for_kind`; open enum).
     *
     * @return array<string, mixed>
     */
    public function referenceData(string $tenantId, string $connectionId, string $kind, ?string $providerRef = null, ?string $name = null): array
    {
        if (($providerRef === null || $providerRef === '') === ($name === null || $name === '')) {
            throw new \InvalidArgumentException('pass exactly one of providerRef or name');
        }

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::connectionPath($connectionId) . '/reference-data/' . rawurlencode($kind),
            ['tenant_id' => $tenantId, 'provider_ref' => $providerRef, 'name' => $name],
        )));
    }

    /**
     * One page of the provider records a code kind (payment_method,
     * deposit_account, refund_account, income_account) can point at, for an
     * ERP mapping dropdown (`items` with kind, provider_ref, name, active,
     * email, usable, unusable_reason; `next_cursor`). Only records the write
     * path accepts for the kind are listed. Inactive records are included;
     * offer only `usable` ones. Accounts also carry `account_type` and
     * `account_code`; the usual pick (a bank account, or QuickBooks
     * Undeposited Funds, for deposits and refunds) carries `recommended: true`
     * and comes first (on QuickBooks, first within each page).
     *
     * @return array<string, mixed>
     */
    public function referenceOptions(string $tenantId, string $connectionId, string $kind, ?string $cursor = null, ?int $limit = null): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::connectionPath($connectionId) . '/reference-data/' . rawurlencode($kind) . '/options',
            ['tenant_id' => $tenantId, 'cursor' => $cursor, 'limit' => $limit],
        )));
    }

    /**
     * A payment method or account mapping is checked against the provider
     * on each read (one provider read): `state` is `inactive` when the
     * provider record is archived or inactive and `drifted` when it is gone or
     * no longer usable for the kind. When the provider cannot be read, the
     * stored state is returned. `state` is an open enum.
     *
     * @return array<string, mixed>
     */
    public function getMapping(string $tenantId, string $connectionId, string $kind, string $erpCode): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(self::mappingPath($connectionId, $kind, $erpCode), ['tenant_id' => $tenantId])));
    }

    /**
     * Map an ERP code (tax code, payment method, account) to a provider
     * record. `$treatment` applies to tax codes only. A customer, item or tax
     * code already bound to another provider record is re-bound, on every
     * provider. A lasting refusal is 409 with `reason` (open enum):
     * `accounting.mapping_conflict` (for example `bound_to_other_record` with
     * `bound_erp_id`) or, for a payment method or account,
     * `accounting.reference_invalid` (`inactive`, `not_usable_for_kind`); an
     * unknown provider record is 404. A passing one
     * (`pending_change`, `connection_changed`) is 503
     * `accounting.provider_unavailable`: retry.
     *
     * @return array<string, mixed>
     */
    public function setMapping(string $tenantId, string $connectionId, string $kind, string $erpCode, string $providerRef, ?string $treatment = null): array
    {
        $body = ['tenant_id' => $tenantId, 'provider_ref' => $providerRef];
        if ($treatment !== null) {
            $body['treatment'] = $treatment;
        }

        return ResponseReader::json($this->client->send('PUT', self::mappingPath($connectionId, $kind, $erpCode), $body));
    }

    public function deleteMapping(string $tenantId, string $connectionId, string $kind, string $erpCode): void
    {
        $response = $this->client->send('DELETE', ResponseReader::query(self::mappingPath($connectionId, $kind, $erpCode), ['tenant_id' => $tenantId]));
        if ($response->getStatusCode() !== 204) {
            ResponseReader::json($response, [204]);
        }
    }

    /**
     * What this connection supports now, in provider-neutral names: every
     * neutral operation with `available`, `reason` (provider_unsupported,
     * not_offered_yet, not_enabled_for_app, disabled, disabled_for_tenant,
     * unavailable; an open set), `alternative`, `performed_as` and
     * `side_effects`, plus `features` (invoice.reference, invoice.update_lines,
     * invoice.update_amounts_when_paid, invoice.lower_below_paid,
     * invoice.lower_below_paid_multi_payment, tax.rounding_per_rate,
     * tax.rounding_remainder, ...) with
     * `supported`. Show or hide actions from this, not from the provider name.
     * Advisory: each write still runs its own checks.
     *
     * @return array<string, mixed>
     */
    public function capabilities(string $tenantId, string $connectionId): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(self::connectionPath($connectionId) . '/capabilities', ['tenant_id' => $tenantId])));
    }

    /**
     * Writes refused with `accounting.mapping_missing`, grouped by the mapping
     * they wait on (`kind`, `erp_code`, `refusal_count`, `waiting_writes`,
     * `writes` with `operation`, `erp_id`, `attempts`, `last_attempt_at`).
     * `status` `open` (default) lists what to map now; `ready` lists mappings
     * written since their last refusal: resend those writes once, with the
     * same idempotency key. One page; pass `next_cursor` back as `$cursor`.
     * The same data drives the `accounting.mapping.ready` webhook.
     *
     * @return array<string, mixed> `connection_id`, `status`, `waits`, `next_cursor`
     */
    public function waitingWrites(string $tenantId, string $connectionId, string $status = 'open', ?string $cursor = null, ?int $limit = null): array
    {
        if ($status !== 'open' && $status !== 'ready') {
            throw new \InvalidArgumentException('status must be open or ready');
        }
        if ($limit !== null && ($limit < 1 || $limit > 100)) {
            throw new \InvalidArgumentException('limit must be from 1 to 100');
        }
        $query = ['tenant_id' => $tenantId, 'status' => $status];
        if ($limit !== null) {
            $query['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(self::connectionPath($connectionId) . '/waiting-writes', $query)));
    }

    /**
     * Whether `$name` is offered on a capabilities() answer: an operation
     * (`accounting.payment.update`) that is `available`, or a feature
     * (`invoice.reference`) that is `supported`. An unknown name is false.
     *
     * @param array<string, mixed> $capabilities a capabilities() answer
     */
    public static function supports(array $capabilities, string $name): bool
    {
        foreach (['operations' => ['operation', 'available'], 'features' => ['feature', 'supported']] as $list => [$key, $flag]) {
            $entries = $capabilities[$list] ?? [];
            if (! is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (is_array($entry) && ($entry[$key] ?? null) === $name) {
                    return ($entry[$flag] ?? false) === true;
                }
            }
        }

        return false;
    }

    /**
     * Per-connection sync settings: `sync_start_date`, enabled `record_types`
     * and the `revision` to send back on update. The provider's closing date
     * is read live on each write, not stored here.
     *
     * @return array<string, mixed>
     */
    public function settings(string $tenantId, string $connectionId): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(self::connectionPath($connectionId) . '/settings', ['tenant_id' => $tenantId])));
    }

    /**
     * Change the synced record types, the sync start date, or both. Pass null
     * to keep a value as it is. Before moving the start date earlier, match or
     * link the provider's existing records of that period.
     *
     * @param list<string>|null $recordTypes the record types to sync, from invoice, payment, credit_memo, refund; null keeps them
     * @param string|null $syncStartDate new first day to sync (YYYY-MM-DD); null keeps it
     * @return array<string, mixed>
     */
    public function updateSettings(string $tenantId, string $connectionId, ?array $recordTypes, int $expectedRevision, ?string $syncStartDate = null): array
    {
        if ($recordTypes === null && $syncStartDate === null) {
            throw new \InvalidArgumentException('Pass recordTypes, syncStartDate, or both');
        }
        $body = ['tenant_id' => $tenantId];
        if ($recordTypes !== null) {
            $body['record_types'] = $recordTypes;
        }
        if ($syncStartDate !== null) {
            $body['sync_start_date'] = $syncStartDate;
        }
        $body['expected_revision'] = $expectedRevision;
        return ResponseReader::json($this->client->send('PUT', self::connectionPath($connectionId) . '/settings', $body));
    }

    /**
     * One page of provider customers, items or tax codes for onboarding
     * (`records` with provider_ref, name, active, email, sku; `next_cursor`).
     * Inactive records are included. Live records also carry `usable` and
     * `unusable_reason` (a QuickBooks tax code whose rate has ended also
     * `unusable_detail`); tax codes carry `rate_percent` (null when the rates
     * could not be read) and `suggested_treatment`; live Xero customers carry
     * `tax_number` and `account_number`. Active tax codes are sales codes
     * only (inactive ones are listed with `usable: false` and a null
     * `rate_percent`), and a QuickBooks tax code page may hold fewer than
     * `$limit` rows: follow `next_cursor`. It does not say which ERP id a
     * record is bound to; {@see matchRecords()} candidates carry
     * `bound_erp_id`.
     *
     * `$source`: `live` (the default) pages the provider; `snapshot` pages a
     * ready snapshot ({@see startSnapshot()}), in name order. Records read
     * from a snapshot carry no email or SKU (null) and no `usable`. `$q` searches a ready
     * snapshot of customers or items: an exact email on customers when it
     * contains `@`, otherwise a name prefix (at least 3 characters). A
     * cursor only works with the source that issued it.
     *
     * Prepayments (`$entity` `prepayment`): `$customer` is required, the ERP
     * customer id (bound first) whose open credits to list, read live from
     * the provider (QuickBooks Payments with unapplied amount, Xero
     * Overpayments with remaining credit). Each record also carries
     * `credit_type`, `customer_provider_ref`, `currency`, `date`,
     * `reference`, `total_amount`, `open_amount` and `bound_erp_id`. An unbound
     * customer answers 409 `accounting.mapping_missing`.
     *
     * @return array<string, mixed>
     */
    public function listRecords(string $tenantId, string $connectionId, string $entity, ?string $cursor = null, ?int $limit = null, ?string $source = null, ?string $q = null, ?string $customer = null): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::recordsPath($connectionId, $entity),
            ['tenant_id' => $tenantId, 'cursor' => $cursor, 'limit' => $limit, 'source' => $source, 'q' => $q, 'customer' => $customer],
        )));
    }

    /**
     * Find the provider record for each ERP record (by email, SKU or name;
     * tax codes also by `rate_percent`). `matched` is safe to bind (see
     * `matched_on`); `suggested` needs a person to choose. Two records of one
     * call are never both `matched` to one provider record. Each candidate
     * carries `bound_erp_id`, `usable`, `unusable_reason` and `match_reasons`
     * (open enum: email, sku, name, loose_name, tax_number, account_number,
     * rate); only email, sku and name can make a record `matched`. Each result
     * carries `not_matched_reason` (open enum, null when none) and, when a
     * value cannot be searched, `unsearchable_keys`. The response's
     * `unsupported_keys` lists keys the source could not compare: the
     * provider refused to filter by them (those records matched on the other
     * keys), or it has no such field (for example QuickBooks customers'
     * `tax_number` and `account_number`).
     *
     * `$source` (customers and items): `auto` (the server default) matches
     * against a ready snapshot under 24 hours old, up to 1,000 records per
     * call, and otherwise the provider (up to 100 per call); while a
     * snapshot is still being pulled it answers 409
     * `accounting.snapshot_not_ready`. `snapshot` and `live` force one source.
     * The response names the `source` it used and the snapshot's `as_of`.
     *
     * Prepayments: at most 25 records `{erp_id, name, customer, amount?}`,
     * matched against the customer's open credits by amount (match reasons
     * `customer`, `amount`); a prepayment is only ever `suggested`.
     *
     * @param list<array<string, mixed>> $records customers {erp_id, name, email?, tax_number?, account_number?}; items {erp_id, name, sku?}; tax codes {erp_id, name, rate_percent?}; prepayments {erp_id, name, customer, amount?}
     * @return array<string, mixed>
     */
    public function matchRecords(string $tenantId, string $connectionId, string $entity, array $records, ?string $source = null): array
    {
        $body = ['tenant_id' => $tenantId, 'records' => $records];
        if ($source !== null) {
            $body['source'] = $source;
        }

        return ResponseReader::json($this->client->send('POST', self::recordsPath($connectionId, $entity) . '/match', $body));
    }

    /**
     * Bind ERP records to provider records, so writes reuse them instead of
     * creating duplicates. An ERP id already bound to a different record is
     * re-bound to the new one, on every provider. A refused row carries
     * `reason` (open enum, the same on every provider: for example
     * `bound_to_other_record` with `bound_erp_id`, or `pending_change` with
     * `accounting.provider_unavailable`: retry). A batch that names one
     * `provider_ref` twice is refused with 400 `accounting.invalid_input`
     * (`errors` names each repeat) before anything is bound. For tax codes,
     * preselect the record's `suggested_treatment` as `treatment`.
     *
     * Prepayments: each row `{erp_id, provider_ref, customer}` links a credit
     * entered in the provider to the ERP prepayment id, after the runtime
     * reads it (same customer, CAD, open credit, not held by another ERP
     * id). A bound row carries `prepayment` (`origin`, `change`,
     * `previous_provider_ref`, `open_amount`, `total_amount`); then
     * applyPrepayment() and unapplyPrepayment() work on that id (refund and
     * void are not offered yet). Refusal reasons add `customer_mismatch`,
     * `no_open_credit`, `has_applications` (re-bind after an apply),
     * `create_failed` (bind under a new erp_id), `currency_unknown` and
     * `pending_change` (a write in flight may hold the credit, or an apply
     * of the id is in flight; retry). createPrepayment() under a bound id is refused
     * with 409 `accounting.document_exists`.
     *
     * @param list<array<string, mixed>> $bindings each {erp_id, provider_ref, treatment?, customer?}
     * @return array<string, mixed>
     */
    public function bindRecords(string $tenantId, string $connectionId, string $entity, array $bindings): array
    {
        return ResponseReader::json($this->client->send('POST', self::recordsPath($connectionId, $entity) . '/bind', ['tenant_id' => $tenantId, 'bindings' => $bindings]));
    }

    /**
     * Start a snapshot: a background job that reads every customer or item
     * from the provider once, so matching and searching read it instead of
     * the provider. Returns the running snapshot if there is one, or a ready
     * unexpired one, unless `$refresh` is true (allowed once per 15 minutes
     * per connection and record type). The job's `sync_job.completed`
     * webhook fires when it is ready, or `sync_job.dead_lettered` when the
     * pull failed ({@see latestSnapshot()} then shows `failed` with
     * `error_code`). Match against it with `$source = 'snapshot'`: `auto`
     * uses it only while `as_of` is under 24 hours old. Customers and items
     * only.
     *
     * @return array<string, mixed> {snapshot_id, entity, status, job_id, record_count, provider_calls, waiting_on, as_of, expires_at, created_at, error_code}
     */
    public function startSnapshot(string $tenantId, string $connectionId, string $entity, bool $refresh = false): array
    {
        $body = ['tenant_id' => $tenantId];
        if ($refresh) {
            $body['refresh'] = true;
        }

        return ResponseReader::json($this->client->send('POST', self::snapshotPath($connectionId, $entity), $body), [200, 202]);
    }

    /**
     * The latest snapshot for this connection and record type. Treat a
     * status other than `ready` as not ready. 404
     * `accounting.snapshot_not_found` when none was taken.
     *
     * @return array<string, mixed> same shape as {@see startSnapshot()}
     */
    public function latestSnapshot(string $tenantId, string $connectionId, string $entity): array
    {
        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::snapshotPath($connectionId, $entity) . '/latest',
            ['tenant_id' => $tenantId],
        )));
    }

    /**
     * Bind up to 5,000 customers or items in one background job. Every row
     * is verified with the provider and stored like {@see bindRecords()};
     * each row succeeds or fails on its own. One bind job runs per
     * connection at a time. Bindings that name one `provider_ref` twice are
     * refused with 400 `accounting.invalid_input` before the job starts. The
     * job's `sync_job.completed` (or
     * `sync_job.dead_lettered`) webhook fires when it ends; then read
     * {@see bindJobResults()}.
     *
     * @param list<array<string, mixed>> $bindings each {erp_id, provider_ref}
     * @return array<string, mixed> {job_id, entity, status, row_count, bound_count, refused_count, not_attempted_count, provider_calls, waiting_on, error_code, created_at, ended_at}
     */
    public function startBindJob(string $tenantId, string $connectionId, string $entity, array $bindings): array
    {
        return ResponseReader::json($this->client->send('POST', self::bindJobPath($connectionId, $entity), ['tenant_id' => $tenantId, 'bindings' => $bindings]), [202]);
    }

    /**
     * One page (up to 500 rows, request order) of a bind job's results,
     * with the job's counts and status. Each row is `bound`, `refused`
     * (with `code` and `reason`, open enum as for {@see bindRecords()}, plus
     * `bound_erp_id` with `bound_to_other_record`; rows recorded before
     * reasons existed have `reason: null`) or `not_attempted` (send it again
     * in a new job). Follow `next_cursor`
     * until it is null. Results are kept 7 days after the job ends.
     *
     * @return array<string, mixed>
     */
    public function bindJobResults(string $tenantId, string $connectionId, string $entity, string $jobId, ?string $cursor = null): array
    {
        ResponseReader::requireNonEmpty('jobId', $jobId);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            self::bindJobPath($connectionId, $entity) . '/' . rawurlencode($jobId) . '/results',
            ['tenant_id' => $tenantId, 'cursor' => $cursor],
        )));
    }

    private static function connectionPath(string $connectionId): string
    {
        ResponseReader::requireNonEmpty('connectionId', $connectionId);

        return '/v1/accounting/connections/' . rawurlencode($connectionId);
    }

    private static function mappingPath(string $connectionId, string $kind, string $erpCode): string
    {
        ResponseReader::requireNonEmpty('erpCode', $erpCode);

        return self::connectionPath($connectionId) . '/mappings/' . rawurlencode($kind) . '/' . rawurlencode($erpCode);
    }

    /** Snapshots cover customers and items only. */
    private static function snapshotPath(string $connectionId, string $entity): string
    {
        if (! in_array($entity, self::SNAPSHOT_ENTITIES, true)) {
            throw new \InvalidArgumentException('entity must be one of ' . implode(', ', self::SNAPSHOT_ENTITIES));
        }

        return self::recordsPath($connectionId, $entity) . '/snapshots';
    }

    private static function bindJobPath(string $connectionId, string $entity): string
    {
        if (! in_array($entity, self::BIND_JOB_ENTITIES, true)) {
            throw new \InvalidArgumentException('entity must be one of ' . implode(', ', self::BIND_JOB_ENTITIES));
        }

        return self::recordsPath($connectionId, $entity) . '/bind-jobs';
    }

    private static function recordsPath(string $connectionId, string $entity): string
    {
        if (! in_array($entity, self::RECORD_ENTITIES, true)) {
            throw new \InvalidArgumentException('entity must be one of ' . implode(', ', self::RECORD_ENTITIES));
        }

        return self::connectionPath($connectionId) . '/records/' . $entity;
    }
}
