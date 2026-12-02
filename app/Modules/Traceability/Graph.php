<?php
declare(strict_types=1);
namespace App\Modules\Traceability;

use SplQueue;

final class Graph
{
    /** @param callable(string):iterable<string> $neighbors */
    public static function reachable(string $start, string $target, callable $neighbors): bool
    {
        $queue = new SplQueue();
        $queue->enqueue($start);
        $visited = [$start=>true];
        while (!$queue->isEmpty()) {
            $node = $queue->dequeue();
            if ($node === $target) return true;
            foreach ($neighbors($node) as $child) {
                if (isset($visited[$child])) continue;
                $visited[$child] = true;
                $queue->enqueue($child);
            }
        }
        return false;
    }

    /** Kahn integrity check. Returns vertices not processed, including descendants of cycles. */
    public static function remaining(array $vertices, iterable $edges): array
    {
        $degree = array_fill_keys($vertices, 0);
        $adj = [];
        foreach ($edges as [$parent,$child]) {
            $degree[$parent] ??= 0;
            $degree[$child] = ($degree[$child] ?? 0) + 1;
            $adj[$parent][] = $child;
        }
        $queue = new SplQueue();
        foreach ($degree as $node=>$count) if ($count===0) $queue->enqueue($node);
        while (!$queue->isEmpty()) {
            $node=$queue->dequeue();
            unset($degree[$node]);
            foreach ($adj[$node]??[] as $child) if (--$degree[$child]===0) $queue->enqueue($child);
        }
        return array_keys($degree);
    }
}
