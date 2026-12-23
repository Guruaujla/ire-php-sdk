# Changelog: ezee/integration-runtime-sdk

Releases are published to `Guruaujla/ire-php-sdk` as `v` tags.

## Unreleased

- `WebhookEvent::CONTEXT_RECORD_CHANGED` (`context.record.changed`, opt-in): a
  watched customer changed in the accounting system. Not in production yet.
- `Context::watch()`, `unwatch()` and `watches()`: start, end and list the
  watches on a connection's customers. Not in production yet.
- `Context::changes()` (what changed on watched customers since a point) and
  `Context::capabilities()` (what works on a connection now).
  `WebhookEvent::CONTEXT_RECORD_CREATED` (`context.record.created`, opt-in): a
  customer was added in the accounting system. Not in production yet.

## 1.20.0 (2026-12-22)

In production, everything here is live except the `Context` class and
`CONTEXT_INDEX_READY`: customer lookup and summary are refused there with
`operation_not_enabled` until they are switched on.

- New `Context` class: `lookup()` (`POST /v1/context/lookups`) finds which
  customer a phone number or email address belongs to, one result per
  connection. `WebhookEvent::CONTEXT_INDEX_READY` (`context.index.ready`,
  opt-in) says a connection's index is built. `summary()` reads a matched
  customer's balance and open invoices.
- `Telephony::packages()` lists a PBXware server's service packages (the
  values of a PBX tenant's `package`). `Telephony::LIST_RESOURCES` gains
  `trunks` (the trunk ids a PBXware DID takes as `trunk_id`) and `greetings`
  (FusionPBX sound files for an IVR or ring group `greeting`).
- `WebhookEvent::CONNECTION_HEALTH_CHANGED` (`connection.health_changed`,
  opt-in): `data.connection` (`id`, `provider_key`, `health`,
  `last_error_code`) is on `$connection`; `isConnectionHealthEvent()` and
  `connectionHealth()` (`failing` or `recovered`) read it.
- `Connections::start()` takes an `access` argument: `'read'` connects a
  QuickBooks or Xero connection read-only (every write is refused with
  `connection.read_only`); `null` on a reconnect keeps the current mode.
  `Connections::ACCESS_MODES` and `Connections::READ_ACCESS_PROVIDER_KEYS`
  list the values.
- Decision table: `connection.read_only` (fix setup; resend after a reconnect
  with full access), `connect.access_change_blocked` (retry the same request
  once in-flight writes finish) and `connect.access_not_supported`.

## 1.19.0 (2026-12-10)

In production, only the Telephony reads are live: `connect()`, `connectSession()`,
`connectResult()`, `settings()`, `updateSettings()`, `capabilities()`, the reads
and the audio downloads. `sipCredentials()`, the writes and the onboarding jobs
are refused there until they are switched on (see the API changelog).

- Telephony operation reads accept `202` (the write is still running) as well
  as `200`; a failed write's `error` carries `may_have_been_sent`, `fields`
  and, for `telephony.partially_applied`, `id`.
- `Telephony::mayHaveBeenSent()`, `Telephony::partiallyAppliedId()` and `Telephony::errorFields()` read a failed write's outcome: same key again (a missing
  `may_have_been_sent` counts as true), the object to finish with an update,
  and the fields to fix.
- New `Telephony` (`/v1/telephony/*`, PBX servers: FusionPBX and PBXware): `connect()` (server host and API key,
  optional `version`, `minVersions`, `requiredCapabilities`),
  `connectSession()` and `connectResult()` (hosted form), `settings()` and
  `updateSettings()` (write switch, declared version), `capabilities()`,
  `pbxTenants()`, `pbxTenant()`, `list()`, `get()`, `sipCredentials()`,
  `voicemailMessages()`, `stats()`, and the audio downloads
  `recordingAudio()` and `voicemailAudio()` (PSR-7 response, optional
  `Range`). Writes (the write switch must be on; every write takes an
  idempotency key, sent as `Idempotency-Key`): `create()`, `update()` and
  `delete()` for extensions, numbers, ring groups, IVRs, conferences, queues,
  queue agents and voicemail boxes; `createPbxTenant()`;
  `deleteVoicemailMessage()`; `updatePbxTenant()` and `deletePbxTenant()`
  (need the server owner's switch, set by an app owner in the developer portal). Each answers the outcome (`200` finished,
  `202` running); `operation()` and `waitFor()` poll it by `job_id`, and
  `isFinished()` and `isOutcomeUnknown()` read it. The constructor takes an
  optional sleep seam for `waitFor()`.
- `Accounting::createRefund()` and `createCreditMemo()` docblocks:
  `expected_totals.tax_rounding` `remainder` (QuickBooks, where the capability
  feature `tax.rounding_remainder` is supported), and the new feature in
  `capabilities()`.

## 1.18.0 (2026-12-06)

### Upgrading

- `OutboxDecision::for()` now returns `waiting` (new constant
  `OutboxDecision::WAITING`) for an accounting `fix_setup` refusal such as
  `accounting.mapping_missing`; it returned `pending`. Handle the new state
  wherever you switch on outbox states (a `match` with no default arm throws
  `UnhandledMatchError` on it), and widen an outbox status column that is an
  enum or has a CHECK constraint. Do not resend `waiting` rows on the pending
  schedule: resend them when the setup is fixed, or when
  `OutboxDecision::nextAttemptAt()` says (1 hour, 6 hours, then every 24
  hours). Meetings, calendar and email `fix_setup` stay `pending`.
- Nothing changes for an app until it upgrades: an older SDK keeps such a
  row `pending` and resends it on its usual schedule. The runtime's new
  `retryable: false` and `resend_when` members tell it the same thing.

- `Accounting::waitingWrites($tenantId, $connectionId, $status = 'open',
  $cursor = null, $limit = null)`: writes refused with
  `accounting.mapping_missing`, grouped by the mapping they wait on.
- `WebhookEvent::ACCOUNTING_MAPPING_READY` (`accounting.mapping.ready`; read
  `data` from `$payload`).
- `RuntimeProblemException::retryable()` and `resendWhen()`, read from the
  response body's new `retryable` and `resend_when` members (the SDK's own
  table for an older runtime). `decision()` prefers the body's `decision`, and answers `stop_and_reconcile` for a value it does not know.
- `OutboxDecision::WAITING`, `OutboxDecision::nextAttemptAt()` and
  `PENDING_INTERVAL_SECONDS`; `fromDecision()` takes the problem code as an
  optional second argument. `forJobError()` never returns `waiting`.
- `Accounting::createInvoice()`, `createCreditMemo()` and `createRefund()` docblocks: `expected_totals.tax_rounding`
  (`per_line` default, or `per_rate` on QuickBooks where the capability
  feature `tax.rounding_per_rate` is supported).
- `Email::send()` docblock: `message.from` takes `email` (the From address,
  default the connected mailbox). The provider decides whether the mailbox
  may send as it; Gmail may replace an unverified alias with the mailbox
  address.
- `Calendar::writtenEvent()` docblock: `event` is also null once the
  event's content was erased under retention; `status` and the ids stay.

## 1.17.1 (2026-12-01)

- No API change. `Connections` reconnect docblock: the same company must be
  picked, and bindings stay usable after it. Published together with
  `ezee/laravel-integration-runtime` 1.17.1.

## 1.17.0 (2026-11-29)

- `Connections::result()` reads the signed outcome of a connect session
  (`GET /v1/connections/connect-session/{session_id}`): `status`,
  `reason`, `connection_id`, `principal_ref`. `Email::connectResult()` and
  `Calendar::connectResult()` call it. The return URL's parameters are not
  signed, so read this with the `session_id` you stored before you store a
  connection; for a team inbox someone already connected it answers
  `failed`, `grant_already_exists` and the existing `connection_id`.
- `Email::connect()` docblock: the `connection_id` it returns is the
  person's own new connection; a second person on an already connected
  mailbox gets the existing one from `connectResult()` instead.
- `Email::uploadAttachment()` (bytes) and `uploadAttachmentFile()` (a path)
  upload a file for `POST /v1/email/attachments`; `send()` takes
  `attachments` (`attachment_ref`, `filename`, optional `content_type`,
  `content_id` for inline). `decision()` knows the new codes
  `email.message_too_large`, `email.attachment_not_found`,
  `email.attachments_unsupported`, `email.attachment_too_large` and
  `email.attachment_length_required`.

## 1.16.0 (2026-11-27)

- `Email` (the provider-neutral Email API, `/v1/email/*`): send email from a
  person's own connected Gmail mailbox, at most once. `connect()` and
  `disconnect()` for one person's mailbox (`google-mail`, needs
  `principalRef`); `providers()`; `send()` (`$idempotencyKey` null uses
  `external_ref`; message fields include `from.name`, `reply` and
  `retry_of`); `operation()`, `waitFor()` (polls until the send finished,
  waiting out 429 and 5xx reads) and `isFinished()`; `decisionFor()` (the
  decision for a finished send's `error.code`, null when there is none);
  `sent()` reads a message by `external_ref`. See email.md.
- `RuntimeProblemException::decision()` knows every Email code from the
  runtime's closed email error catalog, including `email.not_admitted` and
  `email.admission_refused`.
- `Connections::PROVIDER_KEYS` and `PER_USER_PROVIDER_KEYS` add
  `google-mail`.
- `Connections::disconnect()` without `$providerAccountId` now uses the
  `provider_account_id` from the connection read it already makes, so it
  works for every provider and for a tenant with several connections (no
  extra request). An older runtime that omits it falls back to the provider
  list as before.

## 1.15.0 (2026-11-26)

- `Calendar::updateEvent()`: `conference` `['create' => true]` on an event
  that already has a video link now keeps that link (guests keep the one they
  were sent); `['remove' => true]` takes the link off where the provider's
  `conference_removable` capability is true. Capabilities add
  `conference_removable` and `silent_attendee_writes` (when false, a write
  that touches guests needs `$sendUpdates` `all`, or it is refused with 422
  `calendar.capability_unsupported` before anything is sent).
- A reschedule without `timezone` keeps the event's stored zone. `date` must
  be a real date and `timezone` a known IANA zone, and when the zone is known
  (sent, or stored on update) a start or end in the repeated hour when
  daylight saving ends is refused (`request.validation_failed`). Fraction
  digits beyond milliseconds are cut.
- A deleted written event reads `status` `cancelled`. `fields_ignored` may
  list `start`, `end` or `conference` when the provider did not apply them as
  sent; compare instants, not `date_time` strings.

- `RuntimeProblemException.decision()` knows the Calendar write-job error codes: the
  per-action `calendar.create_uncertain`, `update_uncertain` and
  `delete_uncertain`, `calendar.event_gone`, `event_id_conflict`,
  `rate_limit_exhausted` (a provider throttle or usage limit; nothing was
  written: send it again later with a new key) and `result_unverifiable` decide
  `review_and_resubmit`; `calendar.calendar_read_only` decides `fix_request`.
- `Calendar::connect()` and `Connections::start()` take an optional
  `principalLabel`: your display name for the person (1-120 characters),
  shown in the developer portal and returned on connection reads.
- `Calendar::providers()` connections carry `principal_label`,
  `granted_capabilities` (`read_calendars`, `read_events`, `write_events`,
  `free_busy`) and `consent` (`full`, `partial` or null): when `partial`, ask
  the person to reconnect and leave every box ticked.
- Connection reads (`GET /v1/connections`) carry `principal_ref` and
  `principal_label` for per-user connections, and the calendar account id.
- New `Calendar` (`/v1/calendar/*`): `connect($tenantId, $principalRef, ...)`
  starts connecting one person's Google Calendar, `providers()`,
  `calendars()`, `events()` and `eachEvent()` read calendars and events, and
  `disconnect()` removes a person's connection (pass the stored
  `provider_account_id`, or the SDK reads it from `providers()`, which lists
  calendar connections in every state).
- `Calendar` writes and free/busy: `createEvent()`, `updateEvent()` and
  `deleteEvent()` (`POST /v1/calendar/operations`; events named by your
  `external_ref`, `conference` `['create' => true]` for a Google Meet link,
  `$sendUpdates` `none` or `all`), `operation()` polls a write by `job_id`,
  `writtenEvent()` reads a written event as stored, and `freeBusy()` reads
  busy intervals of up to 20 connections over one window.
- `Connections::start()` takes an optional `$principalRef` (required for
  `google-calendar`, refused for other providers); `PROVIDER_KEYS` adds
  `google-calendar`. `reconnect()` refuses a per-person connection: use
  `Calendar::connect()` with the same `principalRef`. After a disconnect,
  `Calendar::connect()` with the same `principalRef` may sign in with
  another Google account (same `connection_id`).
- `RuntimeProblemException::decision()` knows the `calendar.*` codes
  (including the write refusals: `event_busy` decides `retry_same_request`,
  `request_superseded` and `provider_error` `review_and_resubmit`,
  `account_changed` `fix_setup`) and `connect.principal_ref_invalid`; the table ships in
  `sdks/problem-decisions.json` (`calendarDecisions`).

## 1.14.0 (2026-11-23)

- New `Meetings::list($tenantId, $connectionId, $filters)`: a connection's
  meetings, newest first (`GET /v1/meetings/connections/{id}/meetings`),
  filtered by `external_ref` or `status`, paged with `limit` and `cursor`
  (`next_cursor`). New `Meetings::findByExternalRef()` returns the meeting for
  one of your records, or null.
- `RuntimeProblemException::decision()` knows the `meetings.*` codes: an
  update or create in progress, `rate_limited` and `state_unavailable` decide
  `retry_same_request`; `connection_not_active` and `account_changed`
  `fix_setup`; `operation_disabled` and `provider_unavailable`
  `ask_operator`; the superseded codes `review_and_resubmit`. They used to
  fall through to `stop_and_reconcile`. The same table ships in
  `sdks/problem-decisions.json` (`meetingsDecisions`).
- Meetings responses carry new fields: a meeting's `scheduled_start` and
  `scheduled_end` (the times you sent on create, kept when the provider
  stores none); an operation's `end_result.link_restricted` and `warnings`
  (`access_not_applied`, `link_still_open`); a provider's
  `operations_enabled` in `Meetings::providers()`, and `enabled` is false
  until `meeting.create` is switched on. `Connections::get()` returns a
  meeting connection's `provider_account_id`.
- The `Meetings` docblock says what create does with details the provider
  does not store: they come back in `fields_ignored`, not a 422.

- `Accounting::createCreditMemo` accepts a standalone credit memo: leave out
  `original_invoice`, and `original_erp_line_id` on every line, for customer
  credit with no invoice behind it (goodwill or wallet credit). Apply it with
  `applyCreditMemo` to any invoice of the same customer. New
  `QuickBooks::createStandaloneCreditMemo` and the
  `quickbooks.credit_memo.create_standalone` entry in `QuickBooks::OPERATIONS`.
  Both ship disabled until enabled for your app.

- `Accounting::RECORD_ENTITIES` gains `prepayment`: `listRecords` (new
  optional `$customer`, required for prepayments), `matchRecords` and
  `bindRecords` search a customer's open credits in QuickBooks or Xero and
  bind one entered there by hand (an opening balance) to an ERP prepayment
  id, so `applyPrepayment`, `unapplyPrepayment`, the prepayment refund and
  (QuickBooks) void work on it. New `BIND_JOB_ENTITIES`: `startBindJob` and
  `bindJobResults` now refuse `prepayment` before sending.

- New `QuickBooks::refundPrepayment` and `QuickBooks::voidPrepayment` for the
  native `quickbooks.prepayment.refund` (a cheque, then its link to the
  prepayment) and `quickbooks.prepayment.void`. QuickBooks now offers
  `Accounting::refundPrepayment` and `Accounting::voidPrepayment`; both ship
  disabled until qualified and enabled.

## 1.13.0 (2026-11-20)

- `WebhookEvent` knows `meeting.artifacts_ready` (`WebhookEvent::MEETING_ARTIFACTS_READY`):
  `data.meeting` is on the new `$meeting` property, with `meetingRef()` and
  `meetingArtifactsStage()` (`available` or `final`); `connectionId()` also
  reads it. The event is opt-in: list it on the webhook. At most two per
  meeting, with the same links `Meetings::artifacts()` returns.

- `RuntimeProblemException::decision()` decides `fix_setup` for the new
  `accounting.reconnect_required` (409): the connection's grant lacks a scope
  the operation needs (a Xero connection consented before prepayments needs
  `accounting.banktransactions` for `Accounting::createPrepayment`).
  Reconnect, then resend the same request. `missing_scopes` names the scopes.

- New `Meetings::artifacts($tenantId, $connectionId, $meetingRef)`: a
  meeting's recording and transcript links and call times after it
  (`GET /v1/meetings/connections/{id}/meetings/{meeting_ref}/artifacts`).
  `status` is `available`, `pending`, `none` (with `reason`) or
  `unsupported`; stop checking once `final` is true. Links only; who can
  open them follows the organizer's own sharing rules. Google Meet only for
  now (Teams answers `unsupported`). Meeting capabilities gain `artifacts`.

- Xero now offers `Accounting::createPrepayment`, `Accounting::applyPrepayment`
  and `Accounting::unapplyPrepayment` (an overpayment, its allocation and the
  allocation's delete); they ship disabled until qualified and enabled.

## 1.12.0 (2026-11-20)

- New `Meetings::update($tenantId, $connectionId, $idempotencyKey, $meetingRef, $changes)`
  for `meeting.update`: change an active meeting's `title`, `start` + `end`
  or `access` (Microsoft Teams: all four; Google Meet: `access` only, see
  `updatable_fields` in `providers()`). The finished operation carries
  `update_result` (`fields_applied`, `fields_ignored`), and a meeting now
  shows its `title`, `start`, `end`, `access` and `update_in_progress`.
  Ships disabled until the staging run.

- New `QuickBooks::applyPrepayment` and `QuickBooks::unapplyPrepayment` for
  the native `quickbooks.prepayment.apply` and `.unapply` (a full-line update
  of the prepayment's Payment). QuickBooks now offers
  `Accounting::applyPrepayment` and `Accounting::unapplyPrepayment`; both ship
  disabled until qualified and enabled.

- New `QuickBooks::createPrepayment` for the native
  `quickbooks.prepayment.create` (a Payment with no Line, held as unapplied
  customer credit). QuickBooks now offers `Accounting::createPrepayment`; it
  ships disabled until it is qualified and enabled.

- New `Accounting` methods for customer prepayments (retainers and wallet
  top-ups): `createPrepayment`, `applyPrepayment`, `unapplyPrepayment`,
  `refundPrepayment`, `voidPrepayment` (`createPrepayment` and
  `refundPrepayment` take the optional `$erpCreatedAt`). No provider offers them yet: the
  runtime answers `422 accounting.capability_unsupported`.

- `Connections` accepts `google-meet` and `microsoft-teams` for connect,
  reconnect and disconnect (Meetings API). For a meeting connection, pass `provider_account_id` to
  disconnect (from `GET /v1/meetings/providers`); the accounting lookup does
  not find it.

- New `Meetings` (`/v1/meetings/*`), the provider-neutral Meetings API:
  `providers($tenantId)` (capabilities and the tenant's active meeting
  connections), `create($tenantId, $connectionId, $idempotencyKey, $meeting)`
  (`external_ref` plus optional `title`, `start`, `end`, `timezone`,
  `access`), `end(..., $meetingRef)`, `operation($tenantId, $jobId)` and
  `get($tenantId, $connectionId, $meetingRef)`. Create and end return the
  operation status (`200` finished or `202` running). Google Meet and
  Microsoft Teams are the providers (no SDK change; capabilities come from
  `providers()`).

## 1.11.0 (2026-11-19)

- `Accounting::buildRequest()`, `execute()`, `createInvoice()`,
  `createPayment()`, `createRefund()`, `createCreditMemo()` and
  `applyCreditMemo()` take an optional `?DateTimeInterface $erpCreatedAt`
  (last argument): when the ERP created the document. Sent as
  `erp_created_at` in the value's own timezone, it makes the runtime compare
  the sync start date with the creation date instead of the document date.
  Refused on non-create operations. New `Accounting::CREATED_AT_OPERATIONS`.

- New `OutboxDecision`: `for($e)`, `forJobError($code)` and
  `fromDecision($decision)` map a send failure or a failed job onto an ERP
  outbox row's next state (`pending`, `failed`, `skipped`, `needs_person`).
  See accounting-operations.md "Reliable delivery: the outbox pattern".

- New `Providers` (`GET /v1/providers`): `list($tenantId)` returns every
  provider your app can connect (`provider_key`, `display_name`, `category`,
  `enabled`); `inCategory($tenantId, $category)` filters by unified API
  (`accounting`, later `meetings`). New providers appear without an SDK change.

## 1.10.0 (2026-11-18)

- New `Activity` (`GET /v1/activity`): `list($tenantId, $filters)` returns
  one page of the tenant's integration activity, newest first (operations
  with their outcome and a customer-safe error message, document changes the
  provider reported, connection changes); `each()` follows `next_cursor`.
  Filters: `connection_id`, `erp_id`, `types` (string or list), `since`,
  `until`, `limit`, `cursor`.

## 1.9.0

- Docblocks of `Accounting::voidPayment()`, `deletePayment()`,
  `updatePayment()` and `deleteInvoice()` say what each provider does
  (Xero deletes on a void, and refuses a payment update and an invoice
  delete with 422 `accounting.capability_unsupported`), the refusals
  as the job's error (`accounting.unsupported_change` for a payment named by
  a runtime refund, a deposited QuickBooks payment, a reconciled or batch Xero
  payment, or a QuickBooks delete of a voided payment;
  `accounting.period_closed`), that repeating the same reversal completes with
  no write, that a lower payment amount lowers its application with it, that a
  deleted `erp_id` is never reused, and that each operation is disabled until
  qualified and enabled for the app. Tests cover all four helpers.
- `Accounting::deleteInvoice()` sends `accounting.invoice.delete`
  (QuickBooks only; Xero answers 422 `accounting.capability_unsupported`).
  `Accounting::OPERATIONS` and `QuickBooks::OPERATIONS` list the new
  operation (`quickbooks.invoice.delete`, recipe
  `erp.quickbooks.invoice.deleted` v1).
- No code changes for the matching and binding fields: reads and results
  are pass-through arrays, and `matchRecords()` sends records as given.
  Docblocks now describe them: match records take `tax_number` and
  `account_number` (customers) and `rate_percent` (tax codes); candidates
  carry `match_reasons`, `usable` and `unusable_reason`; results carry
  `not_matched_reason` and `unsearchable_keys`; options carry `account_type`,
  `account_code` and `recommended`; tax codes carry `rate_percent` and
  `suggested_treatment`. A bind re-binds an ERP id already bound to another
  record on every provider (`record_already_bound` is no longer returned),
  a refused row carries `reason`, `pending_change` is a retryable 503, and a
  batch or bind job naming one `provider_ref` twice is a 400.
  `getMapping()` checks payment method and account mappings live (`state`
  `inactive` or `drifted`). `upsertCustomer()` and `upsertItem()` note the
  QuickBooks name pre-check (409 `accounting.document_exists`) and the item
  type change refusal (409 `accounting.unsupported_change`), both now at
  submit; their decisions are unchanged.
- `decision()` maps the new `accounting.document_deleted` (410, the provider
  no longer has the document) to `do_not_sync`.
- `Accounting::pdf()` downloads the provider's PDF of an invoice or credit
  memo the runtime wrote, as raw bytes.
- `Accounting::onlineLink()` reads the customer's online view-and-pay link
  of an invoice the runtime wrote (QuickBooks `InvoiceLink`, Xero
  `OnlineInvoiceUrl`); `url` is null when the provider has none.
- `Accounting::updateSettings()` takes `?array $recordTypes` (null keeps
  them) and a new optional `?string $syncStartDate` to move the connection's
  sync start date. It throws `InvalidArgumentException` when both are null.
- `Accounting::voidPayment()` and `Accounting::deletePayment()` now also
  reach Xero, where both delete the payment (`xero.payment.delete`, disabled
  until qualified); a deleted Xero payment's `revision` is `deleted`. There is
  no Xero operations map, so no constant changed.
- `decision()` maps the new `accounting.invoice_has_payment` (a void of an
  invoice with a payment or credit applied) to `review_and_resubmit`.
- `Accounting::voidPayment()` and `Accounting::deletePayment()` for the new
  `accounting.payment.void` and `accounting.payment.delete` operations, and
  `quickbooks.payment.void` / `quickbooks.payment.delete` in
  `QuickBooks::OPERATIONS`. Both ship disabled until qualified.
- `Accounting::updatePayment()` for the new `accounting.payment.update`
  operation, and `quickbooks.payment.update` in `QuickBooks::OPERATIONS`.
  Ships disabled until qualified. A payment update result carries
  `unapplied_amount` and `invoice.revision`.

## 1.8.0

- No code changes; results and reads are pass-through arrays, so the new
  fields arrive with no upgrade. Invoice create and update results
  (`Accounting::status()` `result`) now carry `tax_lines`: the tax the
  provider stored, in the `expected_totals.tax_lines` shape. Store them with
  `net_amount`, `total_tax`, `total_amount` and `revision`, and send them
  back unchanged as the next update's `before.totals`.
- `Accounting::refresh()` for an invoice also returns `net_amount`,
  `total_tax` and `tax_lines` from the live read, to backfill `before.totals`
  for invoices created before results carried `tax_lines`.
- Runtime behaviour documented in `accounting-operations.md`: a QuickBooks
  invoice with payments can now be updated when every link is a Payment and
  the new total is at least the amount paid; a paid, part-paid or credited
  Xero invoice takes only due date and line description changes. Other
  changes are `accounting.unsupported_change` (decision `fix_request`). A
  payment made through the runtime no longer blocks a later update once it
  has completed or failed. A QuickBooks update that leaves the invoice fully paid
  returns `balance` `0.00` and no `status`.

## 1.7.0

- `Connections::disconnect($tenantId, $connectionId, $idempotencyKey,
  $providerAccountId = null)` calls `POST /v1/connections/{id}/disconnect`. It
  reads the connection for its `provider_key`, sends the documented body, and
  returns `['provider_cleanup' => ?string]` (`customer_action_required` for a
  Xero disconnect that was local only). A refusal throws
  `RuntimeProblemException` (for example `409 oauth.lifecycle_busy` or
  `503 oauth.disconnect_retryable`: retry with the same key). Pass the
  `provider_account_id` you stored from `Accounting::providers()`; connection
  reads do not return it. When it is left out the SDK reads `providers()` and
  uses its `connection` if it is this one, and otherwise throws
  `\UnexpectedValueException` before sending a disconnect. Invalid arguments
  throw `\InvalidArgumentException` before any request.
- README and `Accounting::connectionId()` point at `disconnect()` instead of a
  hand-built signed call.
- `RuntimeProblemException::decision()` maps `oauth.disconnect_retryable` (503)
  and `oauth.lifecycle_busy` (409) to `retry_same_request` (retry once with the
  same key, then escalate; they were `stop_and_reconcile`) and
  `connection.recovery_pending` (409) to `ask_operator` (was
  `stop_and_reconcile`). The table is shared with the TypeScript and Python
  SDKs through `sdks/problem-decisions.json`
  (`tools/generate-problem-decisions.php`).

## 1.6.1

- `Jobs::get()` and `Jobs::wait()` accept the `polling_url` that
  `Accounting::submit()` (and every `Accounting` write) returns,
  `/v1/accounting/operations/{job_id}?tenant_id=…`, and read the sync job with
  the same ID in the same tenant. In 1.6.0 and earlier they threw
  `\InvalidArgumentException` for it. Any other URL (including a `.` or `..`
  job id) is still refused before a request is sent. When the job is
  terminal, call `Accounting::status()` once: that read returns the neutral
  result and links the created document for later updates.
- `Jobs::wait()` polls with the client's 429 retries off
  (`Client::withoutRetry()`), so a long `Retry-After` is waited out against
  the deadline instead of sleeping inside one request past it. A PSR-18
  network failure (`NetworkExceptionInterface`) on a read is now waited out
  like a 429 or 5xx until the deadline; when there is no successful read to
  return by then, it is rethrown. Other PSR-18 errors (a malformed request)
  are thrown at once.
- `OperationReceipt` has a new nullable `$idempotentReplay` (from
  `idempotent_replay`; `null` when the response does not carry a boolean). The
  constructor argument is optional, so existing calls are unchanged.
- README: the `Accounting` example waits with `Jobs::wait()`, and the Guzzle
  example sets `timeout` 15, `connect_timeout` 5 and `allow_redirects` false.

## 1.6.0

- Bulk onboarding for large customer and item lists (customers and items;
  QuickBooks and Xero), all on `Accounting`:
  - `startSnapshot($tenantId, $connectionId, $entity, $refresh = false)` and
    `latestSnapshot(...)`: read every provider customer or item once in a
    background job (`customer` or `item`, `Accounting::SNAPSHOT_ENTITIES`;
    other values throw `\InvalidArgumentException` before sending).
  - `matchRecords(..., $source = null)`: `auto` (server default), `snapshot`
    or `live`. Against a ready snapshot a call takes up to 1,000 records.
  - `listRecords(..., $source = null, $q = null)`: page a snapshot, or search
    it by exact email or name prefix.
  - `startBindJob($tenantId, $connectionId, $entity, $bindings)` binds up to
    5,000 pairs in a background job; `bindJobResults(..., $jobId, $cursor)`
    pages its per-row results.
- The `listRecords()` docblock notes that records read from a snapshot carry
  no email or SKU.
- Snapshots and bind jobs are off until the runtime operator enables them
  for the app.

## 1.5.1

- No code changes. The `Accounting::bindRecords()` docblock notes that a row
  refused with `accounting.mapping_conflict` because the ERP id is already
  bound to another record carries that record as `bound_provider_ref`, and
  that after a reconnect an ERP id can be bound again to a different record.
  Both are runtime behaviours; any SDK version returns the field.

## 1.5.0

- `WebhookEvent` parses the `connection.connected`,
  `connection.reconnect_required` and `connection.disconnected` events: their
  `data.connection` (`id`, `provider_key`, `status`, `previous_status`,
  `reason`) is on the new `$connection` property, a delivery without it is
  rejected as `payload_shape_invalid`, and `connectionId()` returns the
  connection id for these events too. New helpers `isConnectionEvent()`,
  `connectionStatus()` and `connectionProviderKey()`, and constants
  `CONNECTION_CONNECTED`, `CONNECTION_RECONNECT_REQUIRED`,
  `CONNECTION_DISCONNECTED`, `CONNECTION_EVENTS` and `WEBHOOK_TEST`. In 1.4.0
  and earlier (from 1.3.3) these events are accepted as unknown types, with the
  body on `$payload` only.
- `Connections::reconnect($tenantId, $connectionId, $returnUrl, $state)` reads
  the connection (one signed GET) and starts a connect session for the same
  tenant and its `provider_key`: the answer to `connection.reconnect_required`.
  A connection whose provider this SDK cannot connect throws
  `\UnexpectedValueException` before a session is started.

## 1.4.0

- `Connections::start()` takes an optional fourth argument, `$providerKey`:
  `'quickbooks'` (the default) or `'xero'`. Existing calls send the same
  request body as before. `Connections::PROVIDER_KEYS` lists the accepted
  values; any other value throws `\InvalidArgumentException` before a request
  is sent. A Xero connect needs the operator to add the app's Xero provider
  configuration first (otherwise `403 authz.provider_not_enabled`).

## 1.3.4

- `examples/signed-read/run.php` also runs from an application that installed
  the SDK: `php vendor/ezee/integration-runtime-sdk/examples/signed-read/run.php`
  uses the application's `vendor/autoload.php`. It needs Guzzle, which every
  Laravel app has, and reports `starter.dependencies_missing` without it.
  In 1.3.3 and earlier it looks only in the SDK's own `vendor/`.
- No changes to `src/`.

## 1.3.3

- `WebhookEvent` accepts `quickbooks.transaction.status_changed` (its
  `data.transaction` is on the new `$transaction` property) and any event type
  this version does not know yet, instead of rejecting the delivery as
  `payload_shape_invalid`. Before this, an endpoint subscribed to all events
  answered 401 to every QuickBooks transaction delivery.
- `RuntimeProblemException::decision()` returns `stop_and_reconcile` for
  `accounting.refund_incomplete` (a Xero refund whose credit note is written
  and whose cash refund is not): resume it with the same `erp_id`, a new key
  and the identical body, or ask the operator; never resubmit it under a new
  `erp_id`.

## 1.3.2

- `RuntimeProblemException::decision()` maps `accounting.write_uncertain`
  explicitly to `stop_and_reconcile` (the write may have reached the provider
  unconfirmed; never resend it). 1.3.1 already returned the same action
  through the unknown-`accounting.*` default, so behavior is unchanged.

## 1.3.1

- `RuntimeProblemException::decision()` now returns the documented action
  for neutral `accounting.*` codes instead of a status-only default. New
  values: `fix_setup` (for example `accounting.mapping_missing`: map it, then
  resend the same request), `review_and_resubmit` (revision, amount, tax,
  number or closed-period conflicts: refresh, review, new business event) and
  `do_not_sync` (before the sync start date, or unsupported by the provider).
  `accounting.provider_unavailable` is now `retry_same_request`. An unknown
  `accounting.*` code is `stop_and_reconcile` whatever its HTTP status
  (`accounting.provider_refused` still follows its status). Codes outside
  `accounting.*` are unchanged.
- `Accounting::referenceOptions()`: one page of the provider records a mapping
  kind can point at, for a mapping dropdown
  (`GET …/reference-data/{kind}/options`, runtime 2026-10-29 and later).
- Docblock and README fixes: `Accounting::listRecords()` does not return
  bindings; the README lists `Accounting` and its decisions.

## 1.3.0

- `Accounting`: the provider-neutral accounting API (writes, status, refresh,
  link, reference data, mappings, settings, record onboarding).
- `WebhookVerifier` accepts `accounting.document.status_changed`.
- `QuickBooks` is deprecated; see `accounting-migration.md`.

## 1.2.0 and earlier

Typed QuickBooks operations, jobs, connections, webhook verification,
`Client::withoutRetry()` and customer mapping. See the git history.
