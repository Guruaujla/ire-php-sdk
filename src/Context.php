<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime;

use Ezee\IntegrationRuntime\Internal\ResponseReader;

/**
 * The Context API (`/v1/context/*`): which customer a phone number or email
 * address belongs to in the tenant's connected business systems.
 *
 * {@see lookup()} answers from an index the runtime keeps per connection, so
 * it makes no provider call. The first lookup on a connection starts building
 * its index and answers `unavailable` with `index_not_ready` until it is
 * built: try again after `retry_after` seconds, or listen for the opt-in
 * `context.index.ready` webhook ({@see WebhookEvent::CONTEXT_INDEX_READY}).
 */
final class Context
{
    /** At most this many phones, and this many emails, in one lookup. */
    public const LOOKUP_MAX_INPUTS = 10;

    public function __construct(private readonly Client $client) {}

    /**
     * Find who the phones and emails belong to.
     *
     * The answer has one entry in `results` per connection: `connection_id`,
     * `provider_key`, `category`, `status` (`matched`, `ambiguous`, `none` or
     * `unavailable`; treat an unknown value as `unavailable`), `reason`,
     * `retry_after`, `matches` (`provider_ref`, `display_name`, `active`,
     * `parent_ref`, `matched_on`) and `more`. `invalid` lists the inputs that
     * are not a valid phone number or email address, by position.
     *
     * @param array<string>      $phones        up to 10 numbers: E.164, or local to $defaultRegion
     * @param array<string>      $emails        up to 10 addresses
     * @param string|null        $defaultRegion ISO region (`CA`) for phones without a country code
     * @param array<string>|null $categories    categories to look in; null = all supported (today `accounting`)
     *
     * @return array<string, mixed>
     */
    public function lookup(
        string $tenantId,
        array $phones = [],
        array $emails = [],
        ?string $defaultRegion = null,
        ?array $categories = null,
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        if ($phones === [] && $emails === []) {
            throw new \InvalidArgumentException('give at least one phone or email');
        }
        if (count($phones) > self::LOOKUP_MAX_INPUTS || count($emails) > self::LOOKUP_MAX_INPUTS) {
            throw new \InvalidArgumentException(sprintf(
                'give at most %1$d phones and %1$d emails',
                self::LOOKUP_MAX_INPUTS,
            ));
        }
        $body = ['tenant_id' => $tenantId];
        if ($phones !== []) {
            $body['phones'] = array_values($phones);
        }
        if ($emails !== []) {
            $body['emails'] = array_values($emails);
        }
        if ($defaultRegion !== null) {
            $body['default_region'] = $defaultRegion;
        }
        if ($categories !== null) {
            $body['categories'] = array_values($categories);
        }

        return ResponseReader::json($this->client->send('POST', '/v1/context/lookups', $body));
    }

    /**
     * The customer's balance, open invoices and latest documents, read from
     * the provider and kept for 15 minutes (`stale` is true while a newer one
     * is being read). Pass the `connection_id` and `provider_ref` of a
     * {@see lookup()} match.
     *
     * Contact details are at the top level (`display_name`, `emails`,
     * `phones`, `url`); `accounting` holds `currency`, `balance`,
     * `overdue_balance`, `unapplied_credit`, `open_invoice_count`,
     * `open_invoices` (up to 5), `last_payment` and `last_invoice`. Amounts
     * are decimal strings. `incomplete_fields` lists the paths the read could
     * not fill. `sequence` only grows per connection: ignore a summary with a
     * lower one than you already have.
     *
     * @return array<string, mixed>
     */
    public function summary(
        string $tenantId,
        string $connectionId,
        string $providerRef,
        string $recordType = 'customer',
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('connectionId', $connectionId);
        ResponseReader::requireNonEmpty('providerRef', $providerRef);
        ResponseReader::requireNonEmpty('recordType', $recordType);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            '/v1/context/connections/' . rawurlencode($connectionId)
                . '/records/' . rawurlencode($recordType) . '/' . rawurlencode($providerRef) . '/summary',
            ['tenant_id' => $tenantId],
        )));
    }

    /**
     * Watch a customer: when it changes, the runtime sends the opt-in
     * `context.record.changed` webhook ({@see WebhookEvent::CONTEXT_RECORD_CHANGED}).
     * Watch first and read the {@see summary()} second, so no change in
     * between is missed. Safe to repeat: a watched customer stays watched.
     *
     * The answer has `watching` (true), `sequence` (the connection's change
     * counter now: any later change carries a higher one) and `created_at`.
     *
     * @return array<string, mixed>
     */
    public function watch(
        string $tenantId,
        string $connectionId,
        string $providerRef,
        string $recordType = 'customer',
    ): array {
        $path = self::watchPath($tenantId, $connectionId, $providerRef, $recordType);

        return ResponseReader::json($this->client->send('PUT', $path, ['tenant_id' => $tenantId]));
    }

    /**
     * End a watch. Safe to repeat.
     *
     * @return array<string, mixed>
     */
    public function unwatch(
        string $tenantId,
        string $connectionId,
        string $providerRef,
        string $recordType = 'customer',
    ): array {
        $path = self::watchPath($tenantId, $connectionId, $providerRef, $recordType);

        return ResponseReader::json($this->client->send(
            'DELETE',
            ResponseReader::query($path, ['tenant_id' => $tenantId]),
        ));
    }

    /**
     * One page of the connection's watches: `watches` (`record_type`,
     * `provider_ref`, `sequence`, `created_at`) and `next_cursor`. Pass
     * `next_cursor` back as $cursor until it is null. A watch's `sequence` is
     * the connection's change counter when that customer last changed.
     *
     * @param int|null $limit watches per page; null = the runtime's default
     *
     * @return array<string, mixed>
     */
    public function watches(
        string $tenantId,
        string $connectionId,
        ?string $cursor = null,
        ?int $limit = null,
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('connectionId', $connectionId);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            '/v1/context/connections/' . rawurlencode($connectionId) . '/watches',
            ['tenant_id' => $tenantId, 'limit' => $limit, 'cursor' => $cursor],
        )));
    }

    /**
     * The watched customers that changed since a point, for an app that was
     * away or missed a webhook: `changes` (`record_type`, `provider_ref`,
     * `sequence`, `change`, `merged_into`, `changed_at`), `next_since` and
     * `has_more`. Read again with `next_since` while `has_more` is true, and
     * store it for the next time.
     *
     * @param string|int|\DateTimeInterface $since the last `next_since` you stored; the first time, a time before you went away
     * @param int|null $limit changes per page; null = the runtime's default
     *
     * @return array<string, mixed>
     */
    public function changes(
        string $tenantId,
        string $connectionId,
        string|int|\DateTimeInterface $since,
        ?int $limit = null,
    ): array {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('connectionId', $connectionId);
        $from = $since instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($since)
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u\Z')
            : (string) $since;
        ResponseReader::requireNonEmpty('since', $from);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            '/v1/context/connections/' . rawurlencode($connectionId) . '/changes',
            ['tenant_id' => $tenantId, 'since' => $from, 'limit' => $limit],
        )));
    }

    /**
     * What works on a connection now, and why the rest does not: `lookup`
     * (`by_phone`, `by_email`), `summary` (with `fields`) and
     * `change_events`, each with `available` and `reason`, and `index` (its
     * `status` and counts).
     *
     * @return array<string, mixed>
     */
    public function capabilities(string $tenantId, string $connectionId): array
    {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('connectionId', $connectionId);

        return ResponseReader::json($this->client->send('GET', ResponseReader::query(
            '/v1/context/connections/' . rawurlencode($connectionId) . '/capabilities',
            ['tenant_id' => $tenantId],
        )));
    }

    private static function watchPath(
        string $tenantId,
        string $connectionId,
        string $providerRef,
        string $recordType,
    ): string {
        ResponseReader::requireNonEmpty('tenantId', $tenantId);
        ResponseReader::requireNonEmpty('connectionId', $connectionId);
        ResponseReader::requireNonEmpty('providerRef', $providerRef);
        ResponseReader::requireNonEmpty('recordType', $recordType);

        return '/v1/context/connections/' . rawurlencode($connectionId)
            . '/watches/' . rawurlencode($recordType) . '/' . rawurlencode($providerRef);
    }
}
