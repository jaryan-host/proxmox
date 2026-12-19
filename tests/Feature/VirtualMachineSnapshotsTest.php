<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proxmox\Exceptions\UnexpectedResponseException;
use Proxmox\Facades\Cluster;
use Proxmox\Models\Cluster as ClusterModel;

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

    $this->cluster = ClusterModel::query()->create([
        'name' => 'default',
        'url' => 'https://proxmox.example.test:8006/api2/json',
        'api_token_id' => 'laravel@pam!package',
        'api_token_secret' => 'token-secret',
    ]);

    Http::preventStrayRequests();
});

it('lists saved snapshots with metadata and optional measured usage', function () {
    $row = ['name' => 'before', 'snaptime' => 1700000000, 'vmstate' => 1, 'parent' => 'base', 'description' => 'Upgrade'];
    Http::fake(['*/nodes/pve1/qemu/101/snapshot' => Http::response(['data' => [['name' => 'current'], $row, ['name' => 'base']]])]);
    $vm = Cluster::node('pve1')->virtualMachine(101);
    $rows = $vm->snapshots(['before' => 1024]);
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray($row + ['size_bytes' => 1024, 'created_at' => '2023-11-14T22:13:20Z'])
        ->and($rows[1]['size_bytes'])->toBeNull()
        ->and($rows[1]['created_at'])->toBeNull();
    Http::assertSentCount(1);
});

it('creates, inspects, rolls back and deletes a VM snapshot', function () {
    $url = 'https://proxmox.example.test:8006/api2/json/nodes/pve1/qemu/101/snapshot';
    Http::fake([$url.'/before/config' => Http::response(['data' => ['cores' => 2]]), '*' => Http::response(['data' => 'UPID:pve1:job'])]);
    $vm = Cluster::node('pve1')->virtualMachine(101);
    $snapshot = $vm->snapshot('before');
    expect($vm->createSnapshot('before', 'Upgrade', true)->upid)->toBe('UPID:pve1:job')
        ->and($snapshot->config())->toBe(['cores' => 2])
        ->and($snapshot->rollback()->node)->toBe('pve1')
        ->and($snapshot->delete()->upid)->toBe('UPID:pve1:job');
    Http::assertSentInOrder([
        fn (Request $r) => $r->method() === 'POST' && $r->url() === $url && $r['snapname'] === 'before' && $r['description'] === 'Upgrade' && (int) $r['vmstate'] === 1,
        fn (Request $r) => $r->method() === 'GET' && $r->url() === $url.'/before/config',
        fn (Request $r) => $r->method() === 'POST' && $r->url() === $url.'/before/rollback',
        fn (Request $r) => $r->method() === 'DELETE' && $r->url() === $url.'/before',
    ]);
});

it('rejects invalid snapshot names locally', function (string $name) {
    $vm = Cluster::node('pve1')->virtualMachine(101);
    expect(fn () => $vm->snapshot($name))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $vm->createSnapshot($name))->toThrow(InvalidArgumentException::class);
})->with(['current', 'Pending', '../bad', 'a', str_repeat('a', 41)]);

it('omits RAM by default and rejects a missing task ID', function () {
    Http::fake(['*' => Http::response(['data' => null])]);
    $vm = Cluster::node('pve1')->virtualMachine(101);
    expect(fn () => $vm->createSnapshot('daily'))->toThrow(UnexpectedResponseException::class);
    Http::assertSent(fn (Request $request) => (string) $request['vmstate'] === '0' && ! isset($request['description']));
});

it('rejects unnamed snapshot entries', function () {
    Http::fake(['*' => Http::response(['data' => [['snaptime' => 123]]])]);
    expect(fn () => Cluster::node('pve1')->virtualMachine(101)->snapshots())
        ->toThrow(UnexpectedResponseException::class);
});
