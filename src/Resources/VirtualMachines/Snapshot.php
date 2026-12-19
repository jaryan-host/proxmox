<?php

declare(strict_types=1);

namespace Proxmox\Resources\VirtualMachines;

use InvalidArgumentException;
use Proxmox\Proxmox;
use Proxmox\Resources\Tasks\Task;
use Proxmox\Support\Identifier;
use Proxmox\Support\ResponseData;

final readonly class Snapshot
{
    private string $path;

    public function __construct(private Proxmox $client, private string $node, int $vmid, public string $name)
    {
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{1,39}$/D', $name) || $name === 'current' || strtolower($name) === 'pending') {
            throw new InvalidArgumentException('Expected a non-reserved Proxmox snapshot name of 2 to 40 characters.');
        }

        $this->path = 'nodes/'.rawurlencode(Identifier::node($node)).'/qemu/'.Identifier::vmid($vmid).'/snapshot/'.$name;
    }

    /** @return array<array-key, mixed> */
    public function config(): array
    {
        return ResponseData::attributes($this->client->get($this->path.'/config'));
    }

    public function rollback(): Task
    {
        return new Task($this->client, $this->node, ResponseData::taskId(
            $this->client->post($this->path.'/rollback'),
        ));
    }

    public function delete(): Task
    {
        return new Task($this->client, $this->node, ResponseData::taskId(
            $this->client->delete($this->path),
        ));
    }
}
