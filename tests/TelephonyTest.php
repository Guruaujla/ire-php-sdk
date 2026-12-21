<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Tests;

use Ezee\IntegrationRuntime\Exception\RuntimeProblemException;
use Ezee\IntegrationRuntime\Telephony;
use Ezee\IntegrationRuntime\Tests\Support\Clients;
use Ezee\IntegrationRuntime\Tests\Support\ScriptedTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Telephony::class)]
final class TelephonyTest extends TestCase
{
    private const C = '/v1/telephony/connections/conn_1';

    /** @return array<string, mixed> */
    private static function page(): array
    {
        return ['data' => [], 'meta' => ['request_id' => 'r', 'connection_id' => 'conn_1', 'next_cursor' => null]];
    }

    public function testConnectPostsHostAndApiKeyAsCredentials(): void
    {
        $transport = new ScriptedTransport([Clients::json(201, ['connection_id' => 'conn_1'])]);
        $out = (new Telephony(Clients::client($transport)))->connect(
            't1',
            'pbxware',
            'pbx.example.com',
            'k-secret',
            'idem-1',
            version: '7.2',
            minVersions: ['pbxware' => '7.0'],
            requiredCapabilities: ['extensions.list'],
        );

        self::assertSame('conn_1', $out['connection_id']);
        self::assertSame('POST', $transport->requests[0]->getMethod());
        self::assertSame('/v1/connections/credentials', $transport->target(0));
        self::assertSame([
            'tenant_id' => 't1',
            'provider_key' => 'pbxware',
            'credentials' => ['host' => 'pbx.example.com', 'api_key' => 'k-secret'],
            'idempotency_key' => 'idem-1',
            'version' => '7.2',
            'min_versions' => ['pbxware' => '7.0'],
            'required_capabilities' => ['extensions.list'],
        ], $transport->body(0));
    }

    public function testConnectRotationAccepts200(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, ['connection_id' => 'conn_1'])]);
        (new Telephony(Clients::client($transport)))->connect('t1', 'fusionpbx', 'h', 'k', 'i', connectionId: 'conn_1');

        $body = $transport->body(0);
        self::assertSame('conn_1', $body['connection_id']);
        self::assertArrayNotHasKey('version', $body);
    }

    public function testEmptyMinVersionsIsLeftOut(): void
    {
        $transport = new ScriptedTransport([
            Clients::json(201, ['connection_id' => 'conn_1']),
            Clients::json(201, ['session_id' => 's1']),
        ]);
        $telephony = new Telephony(Clients::client($transport));
        $telephony->connect('t1', 'pbxware', 'h', 'k', 'i', minVersions: []);
        $telephony->connectSession('t1', 'pbxware', 'https://app/cb', minVersions: []);

        self::assertArrayNotHasKey('min_versions', $transport->body(0));
        self::assertArrayNotHasKey('min_versions', $transport->body(1));
    }

    public function testConnectRefusesOtherProvidersAndBadVersions(): void
    {
        $telephony = new Telephony(Clients::client(new ScriptedTransport([])));
        try {
            $telephony->connect('t1', 'canpar', 'h', 'k', 'i');
            self::fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('providerKey', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $telephony->connect('t1', 'pbxware', 'h', 'k', 'i', version: 'v7');
    }

    public function testConnectThrowsTheProblem(): void
    {
        $transport = new ScriptedTransport([Clients::json(422, ['code' => 'telephony.capability_required', 'missing' => 'ivrs.create'])]);
        try {
            (new Telephony(Clients::client($transport)))->connect('t1', 'pbxware', 'h', 'k', 'i');
            self::fail('expected a problem');
        } catch (RuntimeProblemException $e) {
            self::assertSame('telephony.capability_required', $e->problemCode);
        }
    }

    public function testConnectSessionSendsNoEnvironment(): void
    {
        $transport = new ScriptedTransport([Clients::json(201, ['session_id' => 's1', 'connect_url' => 'u'])]);
        (new Telephony(Clients::client($transport)))->connectSession('t1', 'fusionpbx', 'https://app/cb', 'st', minVersions: ['fusionpbx' => '5.3']);

        self::assertSame('/v1/connections/credentials/connect-session', $transport->target(0));
        self::assertSame([
            'tenant_id' => 't1',
            'provider_key' => 'fusionpbx',
            'return_url' => 'https://app/cb',
            'state' => 'st',
            'min_versions' => ['fusionpbx' => '5.3'],
        ], $transport->body(0));
    }

    public function testConnectResultReadsTheSession(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, ['session_id' => 's1', 'provider_key' => 'pbxware', 'status' => 'completed', 'connection_id' => 'conn_1'])]);
        $out = (new Telephony(Clients::client($transport)))->connectResult('t1', 's1');

        self::assertSame('conn_1', $out['connection_id']);
        self::assertSame('/v1/connections/connect-session/s1?tenant_id=t1', $transport->target(0));
    }

    public function testSettingsReadAndPatch(): void
    {
        $transport = new ScriptedTransport([
            Clients::json(200, ['data' => ['writes_enabled' => false]]),
            Clients::json(200, ['data' => ['writes_enabled' => true]]),
        ]);
        $telephony = new Telephony(Clients::client($transport));
        $telephony->settings('t1', 'conn_1');
        $telephony->updateSettings('t1', 'conn_1', writesEnabled: true);

        self::assertSame(self::C . '/settings?tenant_id=t1', $transport->target(0));
        self::assertSame('PATCH', $transport->requests[1]->getMethod());
        self::assertSame(self::C . '/settings?tenant_id=t1', $transport->target(1));
        self::assertSame(['writes_enabled' => true], $transport->body(1));
    }

    public function testEmptySettingsChangeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Telephony(Clients::client(new ScriptedTransport([]))))->updateSettings('t1', 'conn_1');
    }

    public function testCapabilitiesSendsRefreshOnlyWhenAsked(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, ['data' => []]), Clients::json(200, ['data' => []])]);
        $telephony = new Telephony(Clients::client($transport));
        $telephony->capabilities('t1', 'conn_1');
        $telephony->capabilities('t1', 'conn_1', true);

        self::assertSame(self::C . '/capabilities?tenant_id=t1', $transport->target(0));
        self::assertSame(self::C . '/capabilities?tenant_id=t1&refresh=true', $transport->target(1));
    }

    public function testReadsEncodeIdsAndPaging(): void
    {
        $transport = new ScriptedTransport([
            Clients::json(200, self::page()),
            Clients::json(200, []),
            Clients::json(200, []),
            Clients::json(200, []),
            Clients::json(200, self::page()),
            Clients::json(200, ['data' => []]),
        ]);
        $telephony = new Telephony(Clients::client($transport));
        $telephony->pbxTenants('t1', 'conn_1', 10, 'c 1');
        $telephony->pbxTenant('t1', 'conn_1', 'a/b');
        $telephony->get('t1', 'conn_1', '5', 'ring-groups', 'rg 1');
        $telephony->sipCredentials('t1', 'conn_1', '5', '101');
        $telephony->voicemailMessages('t1', 'conn_1', '5', '101', 5);
        $telephony->stats('t1', 'conn_1', '5', '2026-12-01T00:00:00Z', '2026-12-02T00:00:00Z');

        self::assertSame(self::C . '/pbx-tenants?tenant_id=t1&limit=10&cursor=c%201', $transport->target(0));
        self::assertSame(self::C . '/pbx-tenants/a%2Fb?tenant_id=t1', $transport->target(1));
        self::assertSame(self::C . '/pbx-tenants/5/ring-groups/rg%201?tenant_id=t1', $transport->target(2));
        self::assertSame(self::C . '/pbx-tenants/5/extensions/101/sip-credentials?tenant_id=t1', $transport->target(3));
        self::assertSame(self::C . '/pbx-tenants/5/extensions/101/voicemail/messages?tenant_id=t1&limit=5', $transport->target(4));
        self::assertSame(self::C . '/pbx-tenants/5/stats?tenant_id=t1&start=2026-12-01T00%3A00%3A00Z&end=2026-12-02T00%3A00%3A00Z', $transport->target(5));
    }

    public function testListsPackagesTrunksAndGreetings(): void
    {
        $transport = new ScriptedTransport([
            Clients::json(200, self::page()),
            Clients::json(200, self::page()),
            Clients::json(200, self::page()),
        ]);
        $telephony = new Telephony(Clients::client($transport));
        $telephony->packages('t1', 'conn_1', 10);
        $telephony->list('t1', 'conn_1', '5', 'trunks');
        $telephony->list('t1', 'conn_1', '5', 'greetings', ['cursor' => 'c1']);

        self::assertSame(self::C . '/packages?tenant_id=t1&limit=10', $transport->target(0));
        self::assertSame(self::C . '/pbx-tenants/5/trunks?tenant_id=t1', $transport->target(1));
        self::assertSame(self::C . '/pbx-tenants/5/greetings?tenant_id=t1&cursor=c1', $transport->target(2));
    }

    public function testListCallRecordsWithFilters(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::page())]);
        (new Telephony(Clients::client($transport)))->list('t1', 'conn_1', '5', 'cdrs', [
            'start' => '2026-12-01T00:00:00Z',
            'end' => '2026-12-08T00:00:00Z',
            'direction' => 'inbound',
            'limit' => 100,
        ]);

        self::assertSame(
            self::C . '/pbx-tenants/5/cdrs?tenant_id=t1&start=2026-12-01T00%3A00%3A00Z&end=2026-12-08T00%3A00%3A00Z&direction=inbound&limit=100',
            $transport->target(0),
        );
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function badLists(): iterable
    {
        yield 'unknown resource' => ['users', []];
        yield 'cdrs without window' => ['cdrs', []];
        yield 'direction on extensions' => ['extensions', ['direction' => 'inbound']];
        yield 'start on dids' => ['dids', ['start' => '2026-12-01T00:00:00Z']];
        yield 'unknown field' => ['extensions', ['search' => 'x']];
    }

    /** @param array<string, string> $query */
    #[\PHPUnit\Framework\Attributes\DataProvider('badLists')]
    public function testListRefusesBeforeSending(string $resource, array $query): void
    {
        $transport = new ScriptedTransport([]);
        $this->expectException(\InvalidArgumentException::class);
        try {
            (new Telephony(Clients::client($transport)))->list('t1', 'conn_1', '5', $resource, $query);
        } finally {
            self::assertCount(0, $transport->requests);
        }
    }

    public function testAudioReturnsThe206AndSendsOneRange(): void
    {
        $transport = new ScriptedTransport([new Response(206, ['content-type' => 'audio/wav', 'content-range' => 'bytes 0-2/10'], "\x01\x02\x03")]);
        $out = (new Telephony(Clients::client($transport)))->recordingAudio('t1', 'conn_1', '5', 'rec 1', 'bytes=0-2');

        self::assertSame(206, $out->getStatusCode());
        self::assertSame("\x01\x02\x03", (string) $out->getBody());
        self::assertSame(self::C . '/pbx-tenants/5/recordings/rec%201/audio?tenant_id=t1', $transport->target(0));
        self::assertSame('bytes=0-2', $transport->requests[0]->getHeaderLine('Range'));
    }

    public function testVoicemailAudioWithoutRange(): void
    {
        $transport = new ScriptedTransport([new Response(200, [], "\x09")]);
        $out = (new Telephony(Clients::client($transport)))->voicemailAudio('t1', 'conn_1', '5', '101', 'm1');

        self::assertSame(200, $out->getStatusCode());
        self::assertSame(self::C . '/pbx-tenants/5/extensions/101/voicemail/messages/m1/audio?tenant_id=t1', $transport->target(0));
        self::assertFalse($transport->requests[0]->hasHeader('Range'));
    }

    public function testAudioThrowsTheStreamLimitProblem(): void
    {
        $transport = new ScriptedTransport([Clients::json(429, ['code' => 'telephony.rate_limited', 'reason' => 'stream_limit'], ['Retry-After' => '5'])]);
        try {
            (new Telephony(Clients::client($transport)))->recordingAudio('t1', 'conn_1', '5', 'r');
            self::fail('expected a problem');
        } catch (RuntimeProblemException $e) {
            self::assertSame('telephony.rate_limited', $e->problemCode);
            self::assertSame(5, $e->retryAfterSeconds);
        }
    }

    /** @return array<string, mixed> */
    private static function outcome(string $status = 'completed'): array
    {
        return [
            'job_id' => 'job_1',
            'operation' => 'extensions.create',
            'connection_id' => 'conn_1',
            'provider_key' => 'fusionpbx',
            'status' => $status,
            'idempotent_replay' => false,
            'polling_url' => '/v1/telephony/operations/job_1?tenant_id=t1',
            'result' => null,
            'error' => null,
        ];
    }

    public function testCreateSendsTheIdempotencyKeyHeaderAndBody(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::outcome())]);
        $out = (new Telephony(Clients::client($transport)))->create('t1', 'conn_1', 'acme', 'extensions', 'idem-0001', ['number' => '201', 'name' => 'Desk']);

        self::assertSame('completed', $out['status']);
        self::assertSame('POST', $transport->requests[0]->getMethod());
        self::assertSame(self::C . '/pbx-tenants/acme/extensions?tenant_id=t1', $transport->target(0));
        self::assertSame('idem-0001', $transport->requests[0]->getHeaderLine('Idempotency-Key'));
        self::assertStringContainsString('application/json', $transport->requests[0]->getHeaderLine('Content-Type'));
        self::assertSame(['number' => '201', 'name' => 'Desk'], $transport->body(0));
    }

    public function testCreatePbxTenantAnswersA202(): void
    {
        $transport = new ScriptedTransport([Clients::json(202, self::outcome('processing'))]);
        $out = (new Telephony(Clients::client($transport)))->createPbxTenant('t1', 'conn_1', 'idem-0002', ['name' => 'Acme']);

        self::assertFalse(Telephony::isFinished($out));
        self::assertSame(self::C . '/pbx-tenants?tenant_id=t1', $transport->target(0));
    }

    public function testUpdateWithAnEmptyBodySendsAnObject(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::outcome())]);
        (new Telephony(Clients::client($transport)))->update('t1', 'conn_1', 'acme', 'ring-groups', 'a/b', 'idem-0003', []);

        self::assertSame('PATCH', $transport->requests[0]->getMethod());
        self::assertSame(self::C . '/pbx-tenants/acme/ring-groups/a%2Fb?tenant_id=t1', $transport->target(0));
        self::assertSame('{}', (string) $transport->requests[0]->getBody());
    }

    public function testDeletesAndTheirPaths(): void
    {
        $transport = new ScriptedTransport(array_fill(0, 4, Clients::json(200, self::outcome())));
        $telephony = new Telephony(Clients::client($transport));
        $telephony->delete('t1', 'conn_1', 'acme', 'queue-agents', 'q1:201', 'idem-0004');
        $telephony->deletePbxTenant('t1', 'conn_1', 'acme', '1007', 'idem-0005');
        $telephony->updatePbxTenant('t1', 'conn_1', 'acme', 'idem-0006', ['name' => 'A']);
        $telephony->deleteVoicemailMessage('t1', 'conn_1', 'acme', '201', 'msg 1', 'idem-0007');

        self::assertSame('DELETE', $transport->requests[0]->getMethod());
        self::assertSame(self::C . '/pbx-tenants/acme/queue-agents/q1%3A201?tenant_id=t1', $transport->target(0));
        self::assertSame('', (string) $transport->requests[0]->getBody());
        self::assertSame(self::C . '/pbx-tenants/acme?tenant_id=t1&confirm_code=1007', $transport->target(1));
        self::assertSame('PATCH', $transport->requests[2]->getMethod());
        self::assertSame(self::C . '/pbx-tenants/acme/extensions/201/voicemail/messages/msg%201?tenant_id=t1', $transport->target(3));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function badWrites(): iterable
    {
        yield 'short key' => ['extensions', 'short', ['number' => '1']];
        yield 'key with space' => ['extensions', 'has space 1', ['number' => '1']];
        yield 'key too long' => ['extensions', str_repeat('k', 129), ['number' => '1']];
        yield 'non-ASCII key' => ['extensions', "idem-\u{e9}-0001", ['number' => '1']];
        yield 'read-only resource' => ['cdrs', 'idem-0008', ['number' => '1']];
    }

    /** @param array<string, mixed> $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('badWrites')]
    public function testBadWritesAreRefusedBeforeSending(string $resource, string $key, array $body): void
    {
        $transport = new ScriptedTransport([]);
        try {
            (new Telephony(Clients::client($transport)))->create('t1', 'conn_1', 'acme', $resource, $key, $body);
            self::fail('expected a refusal');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $transport->requests);
        }
    }

    public function testAListBodyIsRefusedBeforeSending(): void
    {
        $transport = new ScriptedTransport([]);
        $this->expectException(\InvalidArgumentException::class);
        try {
            /** @phpstan-ignore argument.type (a caller without static analysis) */
            (new Telephony(Clients::client($transport)))->create('t1', 'conn_1', 'acme', 'extensions', 'idem-0009', ['number']);
        } finally {
            self::assertSame([], $transport->requests);
        }
    }

    public function testA128CharacterKeyIsSent(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::outcome())]);
        (new Telephony(Clients::client($transport)))->delete('t1', 'conn_1', 'acme', 'dids', 'd1', str_repeat('k', 128));

        self::assertSame(str_repeat('k', 128), $transport->requests[0]->getHeaderLine('Idempotency-Key'));
    }

    public function testARefusedWriteThrowsItsProblem(): void
    {
        $transport = new ScriptedTransport([Clients::json(422, ['code' => 'telephony.validation_failed', 'fields' => 'password'])]);
        try {
            (new Telephony(Clients::client($transport)))->create('t1', 'conn_1', 'acme', 'extensions', 'idem-0010', ['number' => '201']);
            self::fail('expected a problem');
        } catch (RuntimeProblemException $e) {
            self::assertSame('telephony.validation_failed', $e->problemCode);
        }
    }

    public function testOperationReadsByJobId(): void
    {
        $transport = new ScriptedTransport([Clients::json(200, self::outcome())]);
        (new Telephony(Clients::client($transport)))->operation('t1', 'job 1');

        self::assertSame('/v1/telephony/operations/job%201?tenant_id=t1', $transport->target(0));
    }

    public function testWaitForWaitsOutA503(): void
    {
        $transport = new ScriptedTransport([
            Clients::json(202, self::outcome('queued')),
            Clients::json(503, ['code' => 'telephony.state_unavailable'], ['Retry-After' => '2']),
            Clients::json(200, self::outcome()),
        ]);
        $sleeps = [];
        $telephony = new Telephony(Clients::client($transport), static function (float $s) use (&$sleeps): void {
            $sleeps[] = $s;
        });

        self::assertSame('completed', $telephony->waitFor('t1', 'job_1')['status']);
        self::assertCount(3, $transport->requests);
        self::assertSame([1.0, 2.0], $sleeps);
    }

    public function testWaitForReturnsTheLastReadAtTheDeadline(): void
    {
        $transport = new ScriptedTransport([Clients::json(202, self::outcome('processing'))]);
        $telephony = new Telephony(Clients::client($transport), static function (float $s): void {});

        self::assertSame('processing', $telephony->waitFor('t1', 'job_1', 0)['status']);
    }

    public function testOutcomeUnknown(): void
    {
        $unknown = ['status' => 'failed', 'error' => ['code' => 'telephony.outcome_unknown']];

        self::assertTrue(Telephony::isFinished($unknown));
        self::assertTrue(Telephony::isOutcomeUnknown($unknown));
        self::assertFalse(Telephony::isOutcomeUnknown(self::outcome()));
    }

    public function testMayHaveBeenSentFailsSafe(): void
    {
        self::assertFalse(Telephony::mayHaveBeenSent(self::outcome()));
        self::assertFalse(Telephony::mayHaveBeenSent(['status' => 'failed', 'error' => ['code' => 'telephony.conflict', 'may_have_been_sent' => false]]));
        self::assertTrue(Telephony::mayHaveBeenSent(['status' => 'failed', 'error' => ['code' => 'telephony.operation_disabled', 'may_have_been_sent' => true]]));
        self::assertTrue(Telephony::mayHaveBeenSent(['status' => 'failed', 'error' => ['code' => 'telephony.provider_error']]));
    }

    public function testPartiallyAppliedIdAndErrorFields(): void
    {
        $partial = ['status' => 'failed', 'error' => ['code' => 'telephony.partially_applied', 'id' => 'q-7', 'fields' => ['agents', 3], 'may_have_been_sent' => false]];

        self::assertSame('q-7', Telephony::partiallyAppliedId($partial));
        self::assertSame(['agents'], Telephony::errorFields($partial));
        self::assertNull(Telephony::partiallyAppliedId(['status' => 'failed', 'error' => ['code' => 'telephony.conflict', 'id' => 'x']]));
        self::assertSame([], Telephony::errorFields(self::outcome()));
        $blank = ['status' => 'failed', 'error' => ['code' => 'telephony.partially_applied', 'id' => '', 'fields' => 'agents']];
        self::assertNull(Telephony::partiallyAppliedId($blank));
        self::assertSame([], Telephony::errorFields($blank));
    }
}
