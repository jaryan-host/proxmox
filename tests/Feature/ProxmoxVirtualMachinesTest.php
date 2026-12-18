<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Proxmox\Exceptions\UnexpectedResponseException;
use Proxmox\Facades\Cluster;
use Proxmox\Models\Cluster as ClusterModel;
use Proxmox\Resources\Tasks\Task;
use Proxmox\Resources\VirtualMachines\VirtualMachine;

const API_URL = 'https://proxmox.example.test:8006/api2/json';

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

    $this->cluster = ClusterModel::query()->create([
        'name' => 'default',
        'url' => API_URL,
        'api_token_id' => 'laravel@pam!package',
        'api_token_secret' => 'token-secret',
    ]);

    Http::preventStrayRequests();
    Carbon::setTestNow('2026-01-01 00:00:00');
    Sleep::fake(syncWithCarbon: true);
});

afterEach(function () {
    Sleep::fake(false);
    Carbon::setTestNow();
});

it('asks Proxmox for the next free VM ID', function (int|string $data, int $expected) {
    Http::fake([API_URL.'/cluster/nextid' => Http::response(['data' => $data])]);

    expect(Cluster::nextVirtualMachineId())->toBe($expected);
})->with([
    [105, 105],
    ['105', 105],
    [100, 100],
    ['999999999', 999999999],
]);

it('rejects malformed next VM ID responses', function (mixed $data) {
    Http::fake(['*' => Http::response(['data' => $data])]);

    expect(fn () => Cluster::nextVirtualMachineId())->toThrow(UnexpectedResponseException::class, 'VM ID');
})->with([null, '', '0', 'abc', [[101]], 1.5, 99, '99', 1000000000, '1000000000', '999999999999999999999999999999']);

it('reads the configuration of a VM', function () {
    Http::fake([
        API_URL.'/nodes/pve1/qemu/101/status/current' => Http::response(['data' => ['status' => 'running', 'vmid' => 101]]),
        API_URL.'/nodes/pve1/qemu/101/config' => Http::response(['data' => ['cores' => 2, 'memory' => '2048']]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101)->refresh();

    expect($vm->config())->toBe(['cores' => 2, 'memory' => '2048'])
        ->and($vm->toArray())->toBe(['status' => 'running', 'vmid' => 101]);

    Http::assertSentCount(2);
});

it('resets the password of a VM guest account', function (string $username) {
    $endpoint = API_URL.'/nodes/pve1/qemu/101/agent/set-user-password';
    $password = ' New:+&%=password! ';

    Http::fake([$endpoint => Http::response(['data' => ['result' => (object) []]])]);

    Cluster::node('pve1')->virtualMachine(101)->resetPassword($username, $password);

    Http::assertSent(function (Request $request) use ($endpoint, $username, $password): bool {
        parse_str($request->body(), $body);

        return $request->method() === 'POST'
            && $request->url() === $endpoint
            && $request->isForm()
            && $body === ['username' => $username, 'password' => $password, 'crypted' => '0'];
    });
    Http::assertSentCount(1);
})->with(['ubuntu', 'Administrator']);

it('rejects invalid guest password reset inputs before sending a request', function (string $username, string $password, string $message) {
    Http::fake();

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->resetPassword($username, $password))->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'blank username' => [' ', 'new-password', 'username'],
    'username with a colon' => ['user:name', 'new-password', 'username'],
    'username with a newline' => ["user\nname", 'new-password', 'username'],
    'empty password' => ['ubuntu', '', 'password'],
    'password with a newline' => ['ubuntu', "new\npassword", 'password'],
    'password with a NUL byte' => ['ubuntu', "new\0password", 'password'],
]);

it('surfaces guest password reset errors without exposing the request password in the exception message', function (int $status) {
    $password = 'private-new-password';

    Http::fake([
        '*/agent/set-user-password' => Http::response(
            ['message' => "Failed to set {$password}"],
            $status,
            $status === 307 ? ['Location' => 'https://redirect.example.test'] : [],
        ),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->resetPassword('ubuntu', $password))->toThrow(function (RequestException $exception) use ($password, $status) {
        expect($exception->response->status())->toBe($status)
            ->and($exception->getMessage())->not->toContain($password);
    });

    Http::assertSentCount(1);
})->with([307, 400, 403, 500]);

it('configures a stopped VM for a new Cloud-Init guest without changing its drives or network', function (string $previousOsType, string $osType, string $cloudInitType, string $username) {
    $config = [
        'digest' => str_repeat('a', 40),
        'ostype' => $previousOsType,
        'citype' => $previousOsType === 'l26' ? 'nocloud' : 'configdrive2',
        'ciuser' => $previousOsType === 'l26' ? 'ubuntu' : 'Administrator',
        'sata1' => 'local-lvm:vm-101-cloudinit,media=cdrom,size=4M',
        'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0',
        'ipconfig0' => 'ip=192.0.2.10/24,gw=192.0.2.1',
    ];
    $settings = ['ostype' => $osType, 'citype' => $cloudInitType, 'ciuser' => $username];
    $applied = $settings + ['digest' => str_repeat('b', 40)] + $config;
    $password = 'Initial:+&%=password!';

    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config*' => Http::sequence()
            ->push(['data' => $config])
            ->push(['data' => $config])
            ->push(['data' => null])
            ->push(['data' => $applied])
            ->push(['data' => $applied])
            ->push(['data' => null]),
    ]);

    Cluster::node('pve1')->virtualMachine(101)->configureCloudInit(
        osType: $osType,
        cloudInitType: $cloudInitType,
        username: $username,
        password: $password,
    );

    $configUrl = API_URL.'/nodes/pve1/qemu/101/config';
    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->all();

    expect(array_map(fn (Request $request): array => [$request->method(), $request->url()], $requests))->toBe([
        ['GET', API_URL.'/nodes/pve1/qemu/101/status/current'],
        ['GET', $configUrl.'?current=1'],
        ['GET', $configUrl],
        ['PUT', $configUrl],
        ['GET', $configUrl.'?current=1'],
        ['GET', $configUrl],
        ['PUT', $configUrl],
    ])->and($requests[3]->isForm())->toBeTrue()
        ->and($requests[3]->data())->toBe($settings + ['digest' => $config['digest']])
        ->and($requests[6]->isForm())->toBeTrue()
        ->and($requests[6]->data())->toBe(['cipassword' => $password, 'digest' => $applied['digest']]);
})->with([
    'Linux to Windows' => ['l26', 'win11', 'configdrive2', 'Administrator'],
    'Windows to Linux' => ['win11', 'l26', 'nocloud', 'debian'],
]);

it('withholds the Cloud-Init password when the OS settings fail or are not applied', function (int $status, string $exception) {
    $config = ['digest' => str_repeat('a', 40), 'ostype' => 'l26', 'citype' => 'nocloud', 'ciuser' => 'ubuntu'];

    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config*' => Http::sequence()
            ->push(['data' => $config])
            ->push(['data' => $config])
            ->push(['data' => null], $status)
            ->push(['data' => $config])
            ->push(['data' => $config]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->configureCloudInit('win11', 'configdrive2', 'Administrator', 'initial-password'))
        ->toThrow($exception);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['ostype'] === 'win11');
    Http::assertNotSent(fn (Request $request): bool => array_key_exists('cipassword', $request->data()));
})->with([
    'settings update rejected' => [403, RequestException::class],
    'settings still not applied' => [200, RuntimeException::class],
]);

it('omits an echoed Cloud-Init password from the password update exception', function () {
    $config = ['digest' => str_repeat('a', 40), 'ostype' => 'l26', 'citype' => 'nocloud', 'ciuser' => 'ubuntu'];
    $applied = ['digest' => str_repeat('b', 40), 'ostype' => 'win11', 'citype' => 'configdrive2', 'ciuser' => 'Administrator'];
    $password = 'private-initial-password';

    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config*' => Http::sequence()
            ->push(['data' => $config])
            ->push(['data' => $config])
            ->push(['data' => null])
            ->push(['data' => $applied])
            ->push(['data' => $applied])
            ->push(['message' => "Failed to set {$password}"], 400),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->configureCloudInit('win11', 'configdrive2', 'Administrator', $password))
        ->toThrow(function (RequestException $exception) use ($password): void {
            expect($exception->response->status())->toBe(400)
                ->and($exception->getMessage())->not->toContain($password);
        });
});

it('requires a stopped VM before changing Cloud-Init settings', function () {
    Http::fake(['*/status/current' => Http::response(['data' => ['status' => 'running']])]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->configureCloudInit('win11', 'configdrive2', 'Administrator', 'initial-password'))
        ->toThrow(RuntimeException::class, 'must be stopped');

    Http::assertSentCount(1);
});

it('rejects invalid Cloud-Init arguments before sending a request', function (string $osType, string $cloudInitType, string $username, string $password) {
    Http::fake();

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->configureCloudInit($osType, $cloudInitType, $username, $password))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with([
    'blank OS type' => [' ', 'configdrive2', 'Administrator', 'initial-password'],
    'blank Cloud-Init type' => ['win11', '', 'Administrator', 'initial-password'],
    'blank username' => ['win11', 'configdrive2', ' ', 'initial-password'],
    'empty password' => ['win11', 'configdrive2', 'Administrator', ''],
    'password with a newline' => ['win11', 'configdrive2', 'Administrator', "initial\npassword"],
]);

it('grows a VM disk by a number of GiB and returns the resize task', function () {
    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'running', 'vmid' => 101]]),
        '*/resize' => Http::response(['data' => 'UPID:pve1:resize']),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101)->refresh();
    $task = $vm->growDisk(disk: 'scsi0', gibibytes: 10);

    expect($task)->toBeInstanceOf(Task::class)
        ->and($task->node)->toBe('pve1')
        ->and($task->upid)->toBe('UPID:pve1:resize')
        ->and($vm->toArray())->toBe(['status' => 'running', 'vmid' => 101]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/resize'
        && $request->isForm()
        && $request->body() === 'disk=scsi0&size=%2B10G');
    Http::assertSentCount(2);
});

it('validates disk growth arguments before sending a resize request', function (string $disk, int $gibibytes, string $message) {
    Http::fake(['*/status/current' => Http::response(['data' => ['status' => 'running']])]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->growDisk($disk, $gibibytes))
        ->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'missing disk number' => ['scsi', 10, 'disk must be a disk key'],
    'path traversal' => ['scsi0/../x', 10, 'disk must be a disk key'],
    'zero size' => ['scsi0', 0, 'gibibytes must be a positive integer'],
    'negative size' => ['scsi0', -10, 'gibibytes must be a positive integer'],
]);

it('reinstalls a stopped VM from an image by updating only its OS disk and boot order', function (?string $disk, array $boot, string $target, string $order) {
    $digest = str_repeat('a', 40);
    $config = $boot + [
        'digest' => $digest,
        'scsi0' => 'local-lvm:vm-101-disk-0,discard=on,size=32G',
        'ide2' => 'local-lvm:vm-101-cloudinit,media=cdrom,size=4M',
        'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0',
        'ipconfig0' => 'ip=192.0.2.10/24,gw=192.0.2.1',
        'ciuser' => 'ubuntu',
        'cores' => 4,
    ];

    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config*' => fn (Request $request) => Http::response([
            'data' => $request->method() === 'GET' ? $config : 'UPID:pve1:qmconfig',
        ]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);
    $task = $vm->reinstallFromImage(image: 'local:import/debian.img.raw', storage: 'new-storage', disk: $disk);

    expect($task->node)->toBe('pve1')
        ->and($task->upid)->toBe('UPID:pve1:qmconfig')
        ->and($vm->toArray())->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/config'
        && $request->isForm()
        && $request->data() === [
            $target => 'new-storage:0,import-from=local:import/debian.img.raw,discard=on',
            'boot' => 'order='.$order,
            'digest' => $digest,
        ]);
    Http::assertSentCount(4);
    Sleep::assertNeverSlept();
})->with([
    'cloud image defaults' => [null, ['boot' => 'order=scsi0'], 'scsi0', 'scsi0'],
    'configured boot disk with PXE fallback' => [null, [
        'boot' => 'order=net0;virtio1;scsi0',
        'virtio1' => 'discard=on,file=local:101/vm-101-disk-1.qcow2,size=20G,shared=1',
    ], 'virtio1', 'virtio1;net0;scsi0'],
    'legacy boot disk' => [null, [
        'boot' => 'cdn',
        'bootdisk' => 'sata0',
        'sata0' => 'local-lvm:vm-101-disk-1,discard=on,size=32G',
    ], 'sata0', 'sata0'],
    'sole disk' => [null, [], 'scsi0', 'scsi0'],
    'explicit disk' => ['scsi1', ['scsi1' => 'local-lvm:vm-101-disk-1,discard=on,size=16G'], 'scsi1', 'scsi1'],
]);

it('rejects invalid reinstall arguments before any API request', function (string $image, string $storage, ?string $disk, string $message) {
    Http::fake();

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->reinstallFromImage($image, $storage, $disk))->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'installer ISO' => ['local:iso/debian.iso', 'local-lvm', null, 'image must be an importable'],
    'invalid storage' => ['local:import/debian.qcow2', 'local:malformed', null, 'storage must be'],
    'special disk key' => ['local:import/debian.qcow2', 'local-lvm', 'efidisk0', 'disk must be'],
]);

it('requires a stopped VM before reinstalling', function () {
    Http::fake(['*/status/current' => Http::response(['data' => ['status' => 'running']])]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->reinstallFromImage('local:import/debian.qcow2', 'local-lvm'))
        ->toThrow(RuntimeException::class, 'must be stopped');

    Http::assertSentCount(1);
});

it('does not change a VM whose configuration cannot be used to reinstall', function (array $overrides, array $pending, ?string $disk, string $exception, string $message) {
    $config = $overrides + ['scsi0' => 'local-lvm:vm-101-disk-0,size=32G', 'digest' => str_repeat('a', 40)];

    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config?current=1' => Http::response(['data' => $config]),
        '*/config' => Http::response(['data' => $pending + $config]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->reinstallFromImage('local:import/debian.qcow2', 'local-lvm', $disk))->toThrow($exception, $message);

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'pending disk changes' => [[], ['scsi1' => 'local-lvm:vm-101-disk-1,size=16G'], null, RuntimeException::class, 'pending changes'],
    'hibernated VM' => [['lock' => 'suspended'], [], null, RuntimeException::class, 'must be unlocked'],
    'template' => [['template' => 1], [], null, RuntimeException::class, 'template'],
    'invalid digest' => [['digest' => ''], [], null, UnexpectedResponseException::class, 'digest'],
    'ambiguous OS disk' => [['scsi1' => 'local-lvm:vm-101-disk-1,size=16G'], [], null, InvalidArgumentException::class, 'Pass the OS disk'],
    'missing disk' => [[], [], 'sata1', InvalidArgumentException::class, 'storage-backed hard disk'],
    'host passthrough' => [['sata0' => '/dev/disk/by-id/os,size=32G'], [], 'sata0', InvalidArgumentException::class, 'storage-backed hard disk'],
    'Cloud-Init drive' => [['ide2' => 'local-lvm:vm-101-cloudinit,media=cdrom'], [], 'ide2', InvalidArgumentException::class, 'storage-backed hard disk'],
]);

it('sets VM CPU cores and sockets and returns the configuration task', function () {
    Http::fake([
        '*/status/current' => Http::response(['data' => ['cpus' => 2, 'status' => 'running', 'vmid' => 101]]),
        '*/config' => Http::response(['data' => 'UPID:pve1:qmconfig']),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101)->refresh();
    $task = $vm->setCpu(cores: 4, sockets: 2);

    expect($task)->toBeInstanceOf(Task::class)
        ->and($task->node)->toBe('pve1')
        ->and($task->upid)->toBe('UPID:pve1:qmconfig')
        ->and($vm->toArray())->toBe(['cpus' => 2, 'status' => 'running', 'vmid' => 101]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/config'
        && $request->isForm()
        && $request->body() === 'cores=4&sockets=2');
    Http::assertSentCount(2);
});

it('keeps the current socket count when only setting VM CPU cores', function () {
    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/config' => Http::response(['data' => 'UPID:pve1:qmconfig']),
    ]);

    Cluster::node('pve1')->virtualMachine(101)->setCpu(4);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->body() === 'cores=4');
});

it('sets VM memory in MiB and returns the configuration task', function () {
    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*/config' => Http::response(['data' => 'UPID:pve1:qmconfig']),
    ]);

    $task = Cluster::node('pve1')->virtualMachine(101)->setMemory(mebibytes: 8192);

    expect($task->upid)->toBe('UPID:pve1:qmconfig');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/config'
        && $request->isForm()
        && $request->body() === 'memory=8192');
});

it('runs VM power operations and returns their task', function (Closure $operation, string $path, string $body) {
    Http::fake([
        API_URL.'/nodes/pve1/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        API_URL.'/nodes/pve1/qemu/101/status/'.$path => Http::response(['data' => 'UPID:pve1:power']),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);
    $task = $operation($vm);

    expect($task)->toBeInstanceOf(Task::class)
        ->and($task->node)->toBe('pve1')
        ->and($task->upid)->toBe('UPID:pve1:power');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/status/'.$path
        && $request->body() === $body);
    Http::assertSentCount(1);
})->with([
    'start' => [fn (VirtualMachine $vm): Task => $vm->start(), 'start', ''],
    'graceful shutdown' => [fn (VirtualMachine $vm): Task => $vm->shutdown(), 'shutdown', ''],
    'restart' => [fn (VirtualMachine $vm): Task => $vm->restart(), 'reboot', ''],
    'pause' => [fn (VirtualMachine $vm): Task => $vm->pause(), 'suspend', 'todisk=0'],
    'hibernate' => [fn (VirtualMachine $vm): Task => $vm->hibernate(), 'suspend', 'todisk=1'],
    'stop' => [fn (VirtualMachine $vm): Task => $vm->stop(), 'stop', ''],
    'reset' => [fn (VirtualMachine $vm): Task => $vm->reset(), 'reset', ''],
    'resume' => [fn (VirtualMachine $vm): Task => $vm->resume(), 'resume', ''],
]);

it('passes an optional timeout to graceful shutdown and restart', function (Closure $operation, string $path) {
    Http::fake([
        API_URL.'/nodes/pve1/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        API_URL.'/nodes/pve1/qemu/101/status/'.$path => Http::response(['data' => 'UPID:pve1:power']),
    ]);

    $operation(Cluster::node('pve1')->virtualMachine(101));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu/101/status/'.$path
        && $request->body() === 'timeout=30');
})->with([
    'shutdown' => [fn (VirtualMachine $vm): Task => $vm->shutdown(timeout: 30), 'shutdown'],
    'restart' => [fn (VirtualMachine $vm): Task => $vm->restart(timeout: 30), 'reboot'],
]);

it('rejects negative VM operation timeouts before sending the operation', function (Closure $operation) {
    Http::fake(['*/status/current' => Http::response(['data' => ['status' => 'running']])]);

    expect(fn () => $operation(Cluster::node('pve1')->virtualMachine(101)))
        ->toThrow(InvalidArgumentException::class, 'timeout');

    Http::assertNothingSent();
})->with([
    'shutdown' => [fn (VirtualMachine $vm): Task => $vm->shutdown(timeout: -1)],
    'restart' => [fn (VirtualMachine $vm): Task => $vm->restart(timeout: -1)],
]);

it('validates CPU and memory values before sending a configuration request', function (Closure $change, string $message) {
    Http::fake(['*/status/current' => Http::response(['data' => ['status' => 'running']])]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $change($vm))
        ->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'zero cores' => [fn (VirtualMachine $vm): Task => $vm->setCpu(0), 'cores must be a positive integer'],
    'negative cores' => [fn (VirtualMachine $vm): Task => $vm->setCpu(-2), 'cores must be a positive integer'],
    'zero sockets' => [fn (VirtualMachine $vm): Task => $vm->setCpu(2, 0), 'sockets must be a positive integer'],
    'zero memory' => [fn (VirtualMachine $vm): Task => $vm->setMemory(0), 'mebibytes must be a positive integer'],
    'negative memory' => [fn (VirtualMachine $vm): Task => $vm->setMemory(-1024), 'mebibytes must be a positive integer'],
]);

it('requires a task ID from the VM configuration endpoint', function (mixed $data) {
    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*/config' => Http::response(['data' => $data]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    expect(fn () => $vm->setMemory(4096))
        ->toThrow(UnexpectedResponseException::class, 'task ID');
})->with([null, '', [['UPID:pve1:qmconfig']]]);

it('creates a VM from an array through its node-scoped operations', function () {
    Http::fake(['*' => Http::response(['data' => 'UPID:pve1:create'])]);

    $node = Cluster::node('pve1');

    Http::assertNothingSent();

    $task = $node->createVirtualMachine([
        'vmid' => 101,
        'name' => 'web-1',
        'cores' => 2,
        'sockets' => 1,
        'memory' => 2048,
        'storage' => 'local-lvm',
        'disk' => 20,
        'bridge' => 'vmbr0',
        'ip' => '192.0.2.10',
        'prefix' => 24,
        'gateway' => '192.0.2.1',
        'user' => 'ubuntu',
        'password' => 'secret',
        'ssh_key' => "ssh-ed25519 AAAA first\nssh-ed25519 BBBB second",
        'ostype' => 'l26',
        'onboot' => 1,
        'start' => true,
    ]);

    expect($task->upid)->toBe('UPID:pve1:create');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === API_URL.'/nodes/pve1/qemu'
        && str_contains($request->body(), 'start=1')
        && $request->data() === [
            'vmid' => 101,
            'name' => 'web-1',
            'cores' => 2,
            'sockets' => 1,
            'memory' => 2048,
            'storage' => 'local-lvm',
            'ostype' => 'l26',
            'onboot' => 1,
            'start' => true,
            'scsi0' => 'local-lvm:20',
            'scsihw' => 'virtio-scsi-pci',
            'net0' => 'virtio,bridge=vmbr0',
            'ipconfig0' => 'ip=192.0.2.10/24,gw=192.0.2.1',
            'ciuser' => 'ubuntu',
            'cipassword' => 'secret',
            'sshkeys' => rawurlencode("ssh-ed25519 AAAA first\nssh-ed25519 BBBB second"),
            'ide2' => 'local-lvm:cloudinit',
        ]);
});

it('accepts integer or string VM IDs when creating a VM', function (int|string $vmid) {
    Http::fake(['*' => Http::response(['data' => 'UPID:pve1:create'])]);

    $task = Cluster::node('pve1')->createVirtualMachine(['vmid' => $vmid]);

    expect($task->node)->toBe('pve1')
        ->and($task->upid)->toBe('UPID:pve1:create');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['vmid'] === $vmid);
    Http::assertSentCount(1);
})->with([100, '101', 999999999, '999999999']);

it('creates a VM using the exact static IP settings in its array', function () {
    Http::fake(['*' => Http::response(['data' => 'UPID:pve1:create'])]);

    Cluster::node('pve1')->createVirtualMachine([
        'vmid' => 101,
        'storage' => 'local-lvm',
        'bridge' => 'vmbr0',
        'ip' => '192.0.2.20',
        'prefix' => 25,
    ]);

    Http::assertSent(fn (Request $request): bool => $request['ipconfig0'] === 'ip=192.0.2.20/25');
    Http::assertSentCount(1);
});

it('rejects invalid VM IDs before submitting creation', function (mixed $vmid) {
    expect(fn () => Cluster::node('pve1')->createVirtualMachine(['vmid' => $vmid]))
        ->toThrow(InvalidArgumentException::class, 'VM ID');

    Http::assertNothingSent();
})->with([0, 99, 1_000_000_000, '0101', 'abc', null, '', 1.5]);

it('requires a VM ID before submitting creation', function () {
    expect(fn () => Cluster::node('pve1')->createVirtualMachine([]))
        ->toThrow(InvalidArgumentException::class, 'VM ID');

    Http::assertNothingSent();
});

it('imports, waits and resizes a VM created from array configuration', function () {
    Http::fake([
        API_URL.'/nodes/pve1/qemu' => Http::response(['data' => 'UPID:pve1:import']),
        API_URL.'/nodes/pve1/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        API_URL.'/nodes/pve1/qemu/101/resize' => Http::response(['data' => 'UPID:pve1:resize']),
    ]);

    $task = Cluster::node('pve1')->createVirtualMachine([
        'vmid' => 101,
        'storage' => 'local-lvm',
        'image' => 'local:import/ubuntu.qcow2',
        'disk' => 32,
        'bridge' => 'vmbr0',
        'ip' => 'dhcp',
    ], importTimeout: 60);

    expect($task->upid)->toBe('UPID:pve1:resize');

    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'POST',
        fn (Request $request): bool => $request->method() === 'GET',
        fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['disk' => 'scsi0', 'size' => '32G'],
    ]);
});

it('lists and creates VMs through the same node without mutating earlier data', function () {
    Http::fake(['*/qemu' => Http::sequence()
        ->push(['data' => [['vmid' => 101]]])
        ->push(['data' => 'UPID:pve1:create'])
        ->push(['data' => [['vmid' => 101], ['vmid' => 102]]]),
    ]);

    $node = Cluster::node('pve1');
    Http::assertNothingSent();

    $original = $node->virtualMachines();
    $task = $node->createVirtualMachine(['vmid' => 102]);

    expect($task->upid)->toBe('UPID:pve1:create')
        ->and($node->virtualMachines())->toBe([['vmid' => 101], ['vmid' => 102]])
        ->and($original)->toBe([['vmid' => 101]]);

    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'GET',
        fn (Request $request): bool => $request->method() === 'POST',
        fn (Request $request): bool => $request->method() === 'GET',
    ]);
});

it('supports consumer collection operations on a single fetched list', function () {
    Http::fake(['*' => Http::response(['data' => [
        ['node' => 'pve1', 'status' => 'online', 'maxmem' => 8],
        ['node' => 'pve2', 'status' => 'offline', 'maxmem' => 16],
        ['node' => 'pve3', 'status' => 'online', 'maxmem' => 32],
    ]])]);

    $nodes = collect(Cluster::nodes());

    expect($nodes->count())->toBe(3)
        ->and($nodes->pluck('node')->all())->toBe(['pve1', 'pve2', 'pve3'])
        ->and($nodes->sum('maxmem'))->toBe(56)
        ->and($nodes->where('status', 'online')->count())->toBe(2)
        ->and($nodes->isNotEmpty())->toBeTrue()
        ->and($nodes->sortByDesc('maxmem')->first()['node'])->toBe('pve3')
        ->and($nodes->keyBy('node')->keys()->all())->toBe(['pve1', 'pve2', 'pve3']);

    Http::assertSentCount(1);
});

it('leaves membership filtering to consumer collections', function () {
    Http::fake(['*' => Http::response(['data' => [
        ['node' => 'pve1', 'status' => 'online'],
        ['node' => 'pve2', 'status' => 'offline'],
        ['node' => 'pve3', 'status' => 'unknown'],
    ]])]);

    $nodes = collect(Cluster::nodes());

    expect($nodes->whereIn('status', ['online', 'unknown'])->pluck('node')->all())->toBe(['pve1', 'pve3'])
        ->and($nodes->whereNotIn('status', ['online'])->pluck('node')->all())->toBe(['pve2', 'pve3']);

    Http::assertSentCount(1);
});

it('leaves conditional filtering to consumer collections', function (bool $onlineOnly, array $expected) {
    Http::fake(['*' => Http::response(['data' => [
        ['node' => 'pve1', 'status' => 'online'],
        ['node' => 'pve2', 'status' => 'offline'],
    ]])]);

    $nodes = collect(Cluster::nodes())
        ->when($onlineOnly, fn (Collection $items) => $items->where('status', 'online'));

    expect($nodes->pluck('node')->all())->toBe($expected);
    Http::assertSentCount(1);
})->with([
    [true, ['pve1']],
    [false, ['pve1', 'pve2']],
]);

it('returns arrays that consumers can filter with native PHP', function () {
    Http::fake(['*' => Http::response(['data' => [
        ['node' => 'pve1', 'status' => 'online'],
        ['node' => 'pve2', 'status' => 'offline'],
    ]])]);

    $nodes = Cluster::nodes();
    $online = array_values(array_filter($nodes, fn (array $node): bool => $node['status'] === 'online'));

    expect($online)->toBe([['node' => 'pve1', 'status' => 'online']])
        ->and($nodes)->toHaveCount(2);

    Http::assertSentCount(1);
});

it('keeps consumer collection changes local', function () {
    Http::fake(['*' => Http::response(['data' => [['node' => 'pve1']]])]);

    $data = Cluster::nodes();
    $nodes = collect($data);
    $nodes->push(['node' => 'pve9']);

    expect($data)->toBe([['node' => 'pve1']])
        ->and($nodes->all())->toBe([['node' => 'pve1'], ['node' => 'pve9']]);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('changes VM network links in one guarded update and verifies applied settings', function (bool $connect, ?string $interface) {
    $first = 'virtio=BC:24:11:00:00:01,bridge=vmbr0,firewall=1,rate=100';
    $second = 'e1000=BC:24:11:00:00:02,tag=10,bridge=vmbr1';
    $config = [
        'digest' => str_repeat('a', 40),
        'net0' => $first.($connect ? ',link_down=1' : ''),
        'net2' => str_replace(',tag=', ',link_down='.(int) $connect.',tag=', $second),
        'net3' => 'virtio,link_down='.(int) ! $connect,
        'ipconfig0' => 'ip=dhcp',
    ];
    $changes = ['net2' => $second.($connect ? '' : ',link_down=1')];

    if ($interface === null) {
        $changes['net0'] = $first.($connect ? '' : ',link_down=1');
    }

    $url = API_URL.'/nodes/pve1/qemu/101/config';
    Http::fake([$url.'*' => Http::sequence()
        ->push(['data' => $config])
        ->push(['data' => $config])
        ->push(['data' => null])
        ->push(['data' => $changes + $config]),
    ]);

    $vm = Cluster::node('pve1')->virtualMachine(101);

    if ($connect) {
        $vm->connectNetwork($interface);
    } else {
        $vm->disconnectNetwork($interface);
    }

    Http::assertSentInOrder([
        fn (Request $request) => $request->method() === 'GET' && $request->url() === $url.'?current=1',
        fn (Request $request) => $request->method() === 'GET' && $request->url() === $url,
        fn (Request $request) => $request->method() === 'PUT' && $request->url() === $url && $request->isForm()
            && $request->data() == $changes + ['digest' => $config['digest']],
        fn (Request $request) => $request->method() === 'GET' && $request->url() === $url.'?current=1',
    ]);
})->with([[true, null], [false, null], [true, 'net2'], [false, 'net2']]);

it('skips unchanged VM network links', function () {
    Http::fake(['*/config*' => Http::response(['data' => [
        'digest' => str_repeat('a', 40), 'net0' => 'virtio', 'net1' => 'virtio,link_down=1',
    ]])]);

    $vm = Cluster::node('pve1')->virtualMachine(101);
    $vm->connectNetwork('net0');
    $vm->disconnectNetwork('net1');
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('rejects unsafe VM network updates before writing', function (array $cards, ?string $interface, array $pending, string $exception) {
    $config = $cards + ['digest' => str_repeat('a', 40)];
    Http::fake(['*/config*' => Http::sequence()->push(['data' => $config])->push(['data' => $pending + $config])]);

    expect(fn () => Cluster::node('pve1')->virtualMachine(101)->disconnectNetwork($interface))->toThrow($exception);
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
})->with([
    'no cards' => [[], null, [], RuntimeException::class],
    'missing card' => [['net0' => 'virtio'], 'net1', [], InvalidArgumentException::class],
    'invalid name' => [['cores' => 2], 'cores', [], InvalidArgumentException::class],
    'pending settings' => [['net0' => 'virtio'], null, ['cores' => 2], RuntimeException::class],
    'invalid card' => [['net0' => 'virtio', 'net1' => null], null, [], UnexpectedResponseException::class],
    'invalid digest' => [['net0' => 'virtio', 'digest' => 'bad'], null, [], UnexpectedResponseException::class],
]);

it('reports VM network updates that remain pending', function () {
    $config = ['digest' => str_repeat('a', 40), 'net0' => 'virtio'];
    Http::fake(['*/config*' => Http::sequence()
        ->push(['data' => $config])->push(['data' => $config])->push(['data' => null])->push(['data' => $config]),
    ]);

    expect(fn () => Cluster::node('pve1')->virtualMachine(101)->disconnectNetwork())
        ->toThrow(RuntimeException::class, 'net0');
});
