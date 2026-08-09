<?php

namespace Byrcsc\Idempotency\Tests\Contracts;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Byrcsc\Idempotency\Scope;
use Byrcsc\Idempotency\StoredResponse;
use Byrcsc\Idempotency\Tests\TestCase;
use Carbon\CarbonImmutable;

abstract class IdempotencyStoreContractTestCase extends TestCase
{
    abstract protected function store(): IdempotencyStore;

    public function test_it_atomically_claims_a_new_key(): void
    {
        $result = $this->store()->claim(
            new Scope('user:1'),
            'order-123',
            hash('sha256', 'request'),
        );

        $this->assertTrue($result->wasClaimed());
        $this->assertSame('order-123', $result->record->key);
        $this->assertSame('user:1', $result->record->scope->value);
        $this->assertTrue($result->record->isPending());
    }

    public function test_it_returns_the_existing_pending_record_after_a_collision(): void
    {
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');

        $first = $store->claim($scope, 'order-123', $fingerprint);
        $duplicate = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($first->wasClaimed());
        $this->assertTrue($duplicate->isPending());
        $this->assertSame($first->record->id, $duplicate->record->id);
    }

    public function test_keys_and_scopes_use_case_sensitive_opaque_values(): void
    {
        $store = $this->store();
        $fingerprint = hash('sha256', 'request');

        $upperKey = $store->claim(new Scope('user:1'), 'ORDER-123', $fingerprint);
        $lowerKey = $store->claim(new Scope('user:1'), 'order-123', $fingerprint);
        $upperScope = $store->claim(new Scope('USER:2'), 'same-key', $fingerprint);
        $lowerScope = $store->claim(new Scope('user:2'), 'same-key', $fingerprint);

        $this->assertTrue($upperKey->wasClaimed());
        $this->assertTrue($lowerKey->wasClaimed());
        $this->assertTrue($upperScope->wasClaimed());
        $this->assertTrue($lowerScope->wasClaimed());
    }

    public function test_it_reports_a_fingerprint_mismatch_before_record_state(): void
    {
        $store = $this->store();
        $scope = new Scope('user:1');
        $claimed = $store->claim($scope, 'order-123', hash('sha256', 'first'));

        $pendingMismatch = $store->claim($scope, 'order-123', hash('sha256', 'second'));
        $store->complete($claimed->record, new StoredResponse(201, [], 'created'));
        $completedMismatch = $store->claim($scope, 'order-123', hash('sha256', 'second'));

        $this->assertTrue($pendingMismatch->isMismatch());
        $this->assertTrue($completedMismatch->isMismatch());
    }

    public function test_it_completes_and_returns_a_stored_response(): void
    {
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');
        $claimed = $store->claim($scope, 'order-123', $fingerprint);

        $store->complete($claimed->record, new StoredResponse(
            status: 201,
            headers: ['Content-Type' => ['application/json']],
            body: '{"id":123}',
        ));
        $result = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($result->isCompleted());
        $this->assertSame(201, $result->record->response?->status);
        $this->assertSame(['Content-Type' => ['application/json']], $result->record->response?->headers);
        $this->assertSame('{"id":123}', $result->record->response?->body);
    }

    public function test_it_releases_a_claim_so_the_key_can_be_claimed_again(): void
    {
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');
        $first = $store->claim($scope, 'order-123', $fingerprint);

        $store->release($first->record);
        $second = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($second->wasClaimed());
        $this->assertNotSame($first->record->id, $second->record->id);
    }

    public function test_it_takes_over_pending_records_at_the_pending_ttl_boundary(): void
    {
        config()->set('idempotency.pending_ttl', 30);
        $now = CarbonImmutable::parse('2026-08-09 00:00:00');
        CarbonImmutable::setTestNow($now);
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');
        $first = $store->claim($scope, 'order-123', $fingerprint);

        CarbonImmutable::setTestNow($now->addSeconds(30));
        $takeover = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($takeover->wasTakenOver());
        $this->assertSame($first->record->id, $takeover->record->id);
        $this->assertSame($now->addSeconds(30)->getTimestamp(), $takeover->record->updatedAt->getTimestamp());
    }

    public function test_it_does_not_take_over_a_pending_record_before_the_boundary(): void
    {
        config()->set('idempotency.pending_ttl', 30);
        $now = CarbonImmutable::parse('2026-08-09 00:00:00');
        CarbonImmutable::setTestNow($now);
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');
        $store->claim($scope, 'order-123', $fingerprint);

        CarbonImmutable::setTestNow($now->addSeconds(29));
        $duplicate = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($duplicate->isPending());
    }

    public function test_a_stale_owner_cannot_complete_or_release_a_taken_over_claim(): void
    {
        config()->set('idempotency.pending_ttl', 30);
        $now = CarbonImmutable::parse('2026-08-09 00:00:00');
        CarbonImmutable::setTestNow($now);
        $store = $this->store();
        $scope = new Scope('user:1');
        $fingerprint = hash('sha256', 'request');
        $stale = $store->claim($scope, 'order-123', $fingerprint);

        CarbonImmutable::setTestNow($now->addSeconds(30));
        $takeover = $store->claim($scope, 'order-123', $fingerprint);
        $store->complete($stale->record, new StoredResponse(200, [], 'stale'));
        $store->release($stale->record);
        $current = $store->claim($scope, 'order-123', $fingerprint);

        $this->assertTrue($takeover->wasTakenOver());
        $this->assertTrue($current->isPending());
    }

    public function test_it_prunes_expired_records(): void
    {
        $now = CarbonImmutable::parse('2026-08-09 00:00:00');
        CarbonImmutable::setTestNow($now);
        config()->set('idempotency.pending_ttl', 30);
        $store = $this->store();
        $store->claim(new Scope('user:1'), 'expired', hash('sha256', 'expired'));
        $store->claim(new Scope('user:1'), 'current', hash('sha256', 'current'));

        CarbonImmutable::setTestNow($now->addSeconds(30));
        $pruned = $store->prune();

        $this->assertSame(2, $pruned);
        $this->assertTrue(
            $store->claim(new Scope('user:1'), 'expired', hash('sha256', 'expired'))->wasClaimed(),
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }
}
