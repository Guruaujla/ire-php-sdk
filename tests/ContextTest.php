<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Tests;

use Ezee\IntegrationRuntime\Context;
use Ezee\IntegrationRuntime\Exception\RuntimeProblemException;
use Ezee\IntegrationRuntime\Tests\Support\Clients;
use Ezee\IntegrationRuntime\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Context::class)]
final class ContextTest extends TestCase
{
    private const EMPTY = ['results' => [], 'invalid' => []];

    /** @return list<string> */
    private static function phones(int $count): array
    {
        return array_map(static fn(int $i): string => sprintf('+160455501%02d', $i), range(1, $count));
    }

    /** @return list<string> */
    private static function emails(int $count): array
    {
        return array_map(static fn(int $i): string => sprintf('person%d@example.com', $i), range(1, $count));
    }

    public function testPostsEveryDocumentedFieldInTheCallersOrder(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::EMPTY)]);
        (new Context(Clients::client($transport)))->lookup(
            't1',
            ['604-555-0109', '+16045550101', '604-555-0109'],
            ['z@example.com', 'a@example.com'],
            'CA',
            ['accounting'],
        );

        self::assertCount(1, $transport->requests);
        self::assertSame('POST', $transport->requests[0]->getMethod());
        self::assertSame('/v1/context/lookups', $transport->target(0));
        self::assertNotSame('', $transport->requests[0]->getHeaderLine('X-IR-Signature'));
        self::assertEquals([
            'tenant_id' => 't1',
            'phones' => ['604-555-0109', '+16045550101', '604-555-0109'],
            'emails' => ['z@example.com', 'a@example.com'],
            'default_region' => 'CA',
            'categories' => ['accounting'],
        ], $transport->body(0));
    }

    public function testSendsOnlyWhatWasGiven(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::EMPTY), Clients::json(200, self::EMPTY)]);
        $context = new Context(Clients::client($transport));
        $context->lookup('t1', phones: self::phones(1));
        $context->lookup('t1', emails: self::emails(1));

        self::assertSame(['tenant_id' => 't1', 'phones' => self::phones(1)], $transport->body(0));
        self::assertSame(['tenant_id' => 't1', 'emails' => self::emails(1)], $transport->body(1));
    }

    /** array_filter and array_unique leave gaps in the keys; the runtime needs JSON arrays. */
    public function testListsWithGapsInTheirKeysAreSentAsJsonArrays(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::EMPTY)]);
        $phones = [3 => '+16045550109', 1 => '+16045550101'];
        (new Context(Clients::client($transport)))->lookup('t1', $phones);

        self::assertSame(['+16045550109', '+16045550101'], $transport->body(0)['phones']);
    }

    public function testReturnsTheDecodedBodyWithUnknownFieldsAndStatuses(): void
    {
        $answer = [
            'results' => [
                [
                    'connection_id' => 'conn_1', 'provider_key' => 'quickbooks', 'category' => 'accounting',
                    'status' => 'matched', 'reason' => null, 'retry_after' => null,
                    'matches' => [[
                        'record_type' => 'customer', 'provider_ref' => '58', 'display_name' => 'Example Co',
                        'active' => true, 'parent_ref' => null,
                        'matched_on' => [['kind' => 'phone', 'index' => 0, 'source' => 'record']],
                        'future_record' => ['a' => [1]],
                    ]],
                    'more' => false,
                ],
                [
                    'connection_id' => 'conn_2', 'provider_key' => 'xero', 'category' => 'accounting',
                    'status' => 'a_future_status', 'reason' => 'a_future_reason', 'retry_after' => 60,
                    'matches' => [], 'more' => false,
                ],
            ],
            'invalid' => [['kind' => 'email', 'index' => 0]],
            'future_top' => ['nested' => true],
        ];
        $transport = new ScriptedTransport([Clients::json(200, $answer)]);

        self::assertSame($answer, (new Context(Clients::client($transport)))->lookup('t1', self::phones(1)));
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function refused(): iterable
    {
        yield 'empty tenant id' => ['', self::phones(1), []];
        yield 'no phone and no email' => ['t1', [], []];
        yield '11 phones' => ['t1', self::phones(11), []];
        yield '11 emails' => ['t1', [], self::emails(11)];
        yield '11 emails next to one phone' => ['t1', self::phones(1), self::emails(11)];
    }

    /**
     * @param list<string> $phones
     * @param list<string> $emails
     */
    #[DataProvider('refused')]
    public function testRefusesBeforeSending(string $tenantId, array $phones, array $emails): void
    {
        $transport = new ScriptedTransport([]);
        try {
            (new Context(Clients::client($transport)))->lookup($tenantId, $phones, $emails);
            self::fail('sent a lookup the contract refuses');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $transport->requests);
        }
    }

    public function testAcceptsExactlyTenOfEach(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::EMPTY)]);
        (new Context(Clients::client($transport)))->lookup('t1', self::phones(10), self::emails(10));

        self::assertSame(
            ['tenant_id' => 't1', 'phones' => self::phones(10), 'emails' => self::emails(10)],
            $transport->body(0),
        );
        self::assertSame(10, Context::LOOKUP_MAX_INPUTS);
    }

    /** @return iterable<string, array{int, string}> */
    public static function problems(): iterable
    {
        yield '400' => [400, 'context.invalid_input'];
        yield '403' => [403, 'authz.tenant_mismatch'];
    }

    #[DataProvider('problems')]
    public function testAProblemAnswerThrowsWithItsCode(int $status, string $code): void
    {
        $transport = new ScriptedTransport([Clients::json($status, ['status' => $status, 'code' => $code, 'title' => 'Refused'])]);
        try {
            (new Context(Clients::client($transport)))->lookup('t1', self::phones(1));
            self::fail('a problem answer was returned as a result');
        } catch (RuntimeProblemException $e) {
            self::assertSame($code, $e->problemCode);
            self::assertSame($status, $e->httpStatus);
            self::assertCount(1, $transport->requests);
        }
    }

    private const SUMMARY = [
        'connection_id' => 'conn_1', 'provider_key' => 'quickbooks', 'category' => 'accounting',
        'record_type' => 'customer', 'provider_ref' => '58', 'display_name' => 'Example Co',
        'company_name' => null, 'emails' => ['billing@example.com'], 'phones' => [], 'active' => true,
        'parent_ref' => null, 'included_sub_records' => ['59'], 'url' => null, 'sequence' => 7,
        'provider_updated_at' => null, 'observed_at' => '2026-12-22T00:00:00.000Z', 'stale' => true,
        'incomplete_fields' => ['accounting.unapplied_credit', 'accounting.last_payment'],
        'accounting' => [
            'currency' => 'CAD', 'balance' => '-10.50', 'overdue_balance' => null, 'unapplied_credit' => null,
            'open_invoice_count' => 1,
            'open_invoices' => [['provider_ref' => '901', 'number' => null, 'balance' => '40.00', 'status' => 'a_future_status']],
            'last_payment' => null, 'last_invoice' => null, 'future_amount' => '1.00',
        ],
        'future_top' => ['nested' => [null]],
    ];

    /** @return iterable<string, array{list<string>, string}> */
    public static function summaryTargets(): iterable
    {
        yield 'record type defaults to customer' => [
            ['t1', 'conn_1', '58'],
            '/v1/context/connections/conn_1/records/customer/58/summary?tenant_id=t1',
        ];
        yield 'a given record type' => [
            ['t1', 'conn_1', '58', 'vendor'],
            '/v1/context/connections/conn_1/records/vendor/58/summary?tenant_id=t1',
        ];
        yield 'every part percent-encoded' => [
            ['t 1&x=é', 'conn/1 a', 'a/b c?d#e%é+', 'sub customer/x'],
            '/v1/context/connections/conn%2F1%20a/records/sub%20customer%2Fx/a%2Fb%20c%3Fd%23e%25%C3%A9%2B/summary?tenant_id=t%201%26x%3D%C3%A9',
        ];
    }

    /** @param list<string> $args */
    #[DataProvider('summaryTargets')]
    public function testSummarySendsOneSignedGet(array $args, string $target): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::SUMMARY)]);
        self::summary($transport, $args);

        self::assertCount(1, $transport->requests);
        $request = $transport->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame($target, $transport->target(0));
        self::assertSame('', (string) $request->getBody());
        // The signature the runtime computes, without the SDK's signer. The secret is the bytes 0..31.
        $payload = implode("\n", [
            'v1', 'GET', $target, $request->getHeaderLine('X-IR-Timestamp'),
            $request->getHeaderLine('X-IR-Nonce'), hash('sha256', ''),
        ]);
        $mac = hash_hmac('sha256', $payload, implode('', array_map(chr(...), range(0, 31))), true);
        self::assertSame(
            rtrim(strtr(base64_encode($mac), '+/', '-_'), '='),
            $request->getHeaderLine('X-IR-Signature'),
        );
    }

    public function testSummaryReturnsTheDecodedBodyUnchanged(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::SUMMARY)]);

        self::assertSame(self::SUMMARY, self::summary($transport, ['t1', 'conn_1', '58']));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function emptySummaryArguments(): iterable
    {
        yield 'tenant id' => [['', 'conn_1', '58']];
        yield 'connection id' => [['t1', '', '58']];
        yield 'provider ref' => [['t1', 'conn_1', '']];
        yield 'record type' => [['t1', 'conn_1', '58', '']];
    }

    /** @param list<string> $args */
    #[DataProvider('emptySummaryArguments')]
    public function testSummaryRefusesAnEmptyArgumentBeforeSending(array $args): void
    {
        $transport = new ScriptedTransport([]);
        try {
            self::summary($transport, $args);
            self::fail('sent a summary request with an empty argument');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $transport->requests);
        }
    }

    /** @return iterable<string, array{int, array<string, string>, int|null}> */
    public static function summaryProblems(): iterable
    {
        yield '409' => [409, [], null];
        yield '422' => [422, [], null];
        yield '429 with Retry-After' => [429, ['Retry-After' => '17'], 17];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('summaryProblems')]
    public function testSummaryThrowsAProblemExactlyAsLookupDoes(int $status, array $headers, ?int $retryAfter): void
    {
        $problem = ['status' => $status, 'code' => 'context.refused_' . $status, 'title' => 'Refused'];
        $transport = new ScriptedTransport([
            Clients::json($status, $problem, $headers),
            Clients::json($status, $problem, $headers),
        ]);
        $context = new Context(Clients::client($transport));
        $fromSummary = self::problemOf(static fn(): array => $context->summary('t1', 'conn_1', '58'));

        self::assertCount(1, $transport->requests);
        self::assertSame($status, $fromSummary->httpStatus);
        self::assertSame($problem['code'], $fromSummary->problemCode);
        self::assertSame($problem, $fromSummary->problem);
        self::assertSame($retryAfter, $fromSummary->retryAfterSeconds);

        $fromLookup = self::problemOf(static fn(): array => $context->lookup('t1', self::phones(1)));
        self::assertSame(get_object_vars($fromLookup), get_object_vars($fromSummary));
        self::assertSame($fromLookup->getMessage(), $fromSummary->getMessage());
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private static function summary(ScriptedTransport $transport, array $args): array
    {
        return (new Context(Clients::client($transport)))->summary(...$args);
    }

    /** @param \Closure(): array<string, mixed> $call */
    private static function problemOf(\Closure $call): RuntimeProblemException
    {
        try {
            $call();
        } catch (RuntimeProblemException $e) {
            return $e;
        }
        self::fail('a problem answer was returned as a result');
    }
}
