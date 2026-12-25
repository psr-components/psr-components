<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Waiter;

final class QueueProbe extends Waiter
{
    public function __construct(public string $name) {}
}

it('shifts in the order pushed', function (): void {
    $queue = new Queue();
    [$a, $b, $c] = [new QueueProbe('a'), new QueueProbe('b'), new QueueProbe('c')];
    $queue->push($a);
    $queue->push($b);
    $queue->push($c);

    expect($queue->first())->toBe($a)->and($queue->shift())->toBe($a)->and($a->queue)->toBeNull()
        ->and($queue->shift())->toBe($b)->and($queue->shift())->toBe($c)
        ->and($queue->shift())->toBeNull()->and($queue->isEmpty())->toBeTrue()->and($queue->first())->toBeNull();
});

it('removes a waiter from anywhere and ignores one it does not hold', function (): void {
    $queue = new Queue();
    [$a, $b, $c, $stranger] = [new QueueProbe('a'), new QueueProbe('b'), new QueueProbe('c'), new QueueProbe('x')];
    $queue->push($a);
    $queue->push($b);
    $queue->push($c);
    $queue->remove($b);
    $queue->remove($stranger);
    $queue->remove($b);

    expect($b->queue)->toBeNull()->and($queue->shift())->toBe($a)->and($queue->shift())->toBe($c);
});

it('removes the head and the tail and can be reused', function (): void {
    $queue = new Queue();
    [$a, $b, $c] = [new QueueProbe('a'), new QueueProbe('b'), new QueueProbe('c')];
    $queue->push($a);
    $queue->push($b);
    $queue->push($c);
    $queue->remove($a);
    $queue->remove($c);

    expect($queue->first())->toBe($b);

    $queue->remove($b);
    expect($queue->isEmpty())->toBeTrue();

    $queue->push($c);
    $queue->push($a);
    expect($queue->shift())->toBe($c)->and($queue->shift())->toBe($a)->and($queue->isEmpty())->toBeTrue();
});

it('does not remove a waiter held by another queue', function (): void {
    $one = new Queue();
    $two = new Queue();
    $a = new QueueProbe('a');
    $one->push($a);
    $two->remove($a);

    expect($a->queue)->toBe($one)->and($one->shift())->toBe($a);
});
