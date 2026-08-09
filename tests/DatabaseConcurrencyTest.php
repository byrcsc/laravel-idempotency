<?php

namespace Byrcsc\Idempotency\Tests;

use Byrcsc\Idempotency\DatabaseStore;
use Byrcsc\Idempotency\Scope;
use Illuminate\Support\Facades\DB;

class DatabaseConcurrencyTest extends TestCase
{
    public function test_two_simultaneous_claims_have_exactly_one_winner(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('The pcntl extension is required for the concurrency proof.');
        }

        [$connectionName, $sqlitePath] = $this->sharedConnection();
        $scope = new Scope('concurrency:'.bin2hex(random_bytes(8)));
        $key = 'claim-'.bin2hex(random_bytes(8));
        $fingerprint = hash('sha256', 'request');
        $children = [];

        DB::disconnect($connectionName);

        for ($index = 0; $index < 2; $index++) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $this->assertNotFalse($sockets);
            $resultPath = tempnam(sys_get_temp_dir(), 'idempotency-result-');
            $this->assertNotFalse($resultPath);
            $processId = pcntl_fork();
            $this->assertNotSame(-1, $processId);

            if ($processId === 0) {
                fclose($sockets[0]);
                fread($sockets[1], 1);
                DB::purge($connectionName);
                $store = new DatabaseStore(DB::connection($connectionName));
                $result = $store->claim($scope, $key, $fingerprint);
                file_put_contents($resultPath, $result->wasClaimed() ? 'claimed' : 'existing');
                fclose($sockets[1]);
                exit(0);
            }

            fclose($sockets[1]);
            $children[] = [$processId, $sockets[0], $resultPath];
        }

        foreach ($children as [, $socket]) {
            fwrite($socket, '1');
            fclose($socket);
        }

        $outcomes = [];

        foreach ($children as [$processId, , $resultPath]) {
            pcntl_waitpid($processId, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
            $outcomes[] = file_get_contents($resultPath);
            unlink($resultPath);
        }

        $this->assertSame(['claimed', 'existing'], collect($outcomes)->sort()->values()->all());

        if ($sqlitePath !== null) {
            unlink($sqlitePath);
        }
    }

    /**
     * @return array{string, string|null}
     */
    private function sharedConnection(): array
    {
        $default = (string) config('database.default');

        if (config("database.connections.{$default}.driver") !== 'sqlite') {
            return [$default, null];
        }

        $path = tempnam(sys_get_temp_dir(), 'idempotency-sqlite-');
        $this->assertNotFalse($path);
        config()->set('database.connections.idempotency_concurrency', [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $original = config('database.default');
        config()->set('database.default', 'idempotency_concurrency');
        $migration = include __DIR__.'/../database/migrations/create_idempotency_records_table.php.stub';
        $migration->up();
        config()->set('database.default', $original);

        return ['idempotency_concurrency', $path];
    }
}
