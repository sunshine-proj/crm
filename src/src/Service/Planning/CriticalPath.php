<?php

namespace App\Service\Planning;

/**
 * Critical path over day-based activities with finish-to-start dependencies. Each activity starts no earlier than
 * its planned start and no earlier than the day after its predecessors finish; the latest dates come from the project
 * finish backwards. Float is in calendar days; activities with zero float are critical. Pure function, unit-tested.
 */
final class CriticalPath
{
    /**
     * @param array<int, array{start: int, duration: int}> $activities day offsets from the project start, duration ≥ 1
     * @param list<array{0: int, 1: int}> $links predecessor id => successor id
     * @return array{activities: array<int, array{early_start: int, early_finish: int, late_start: int, late_finish: int, float: int, critical: bool}>, finish: int}|null null when the links form a cycle
     */
    public function compute(array $activities, array $links): ?array
    {
        $predecessors = array_fill_keys(array_keys($activities), []);
        $successors = array_fill_keys(array_keys($activities), []);
        foreach ($links as [$from, $to]) {
            if (isset($activities[$from], $activities[$to]) && $from !== $to) {
                $predecessors[$to][] = $from;
                $successors[$from][] = $to;
            }
        }
        $order = $this->topological($predecessors, $successors);
        if ($order === null) {
            return null;
        }
        $early = [];
        foreach ($order as $id) {
            $start = $activities[$id]['start'];
            foreach ($predecessors[$id] as $predecessor) {
                $start = max($start, $early[$predecessor]['finish'] + 1);
            }
            $early[$id] = ['start' => $start, 'finish' => $start + max(1, $activities[$id]['duration']) - 1];
        }
        $finish = $early === [] ? 0 : max(array_column($early, 'finish'));
        $late = [];
        foreach (array_reverse($order) as $id) {
            $lateFinish = $finish;
            foreach ($successors[$id] as $successor) {
                $lateFinish = min($lateFinish, $late[$successor]['start'] - 1);
            }
            $late[$id] = ['finish' => $lateFinish, 'start' => $lateFinish - max(1, $activities[$id]['duration']) + 1];
        }
        $result = [];
        foreach ($activities as $id => $activity) {
            $float = $late[$id]['start'] - $early[$id]['start'];
            $result[$id] = ['early_start' => $early[$id]['start'], 'early_finish' => $early[$id]['finish'], 'late_start' => $late[$id]['start'], 'late_finish' => $late[$id]['finish'], 'float' => $float, 'critical' => $float === 0];
        }

        return ['activities' => $result, 'finish' => $finish];
    }

    /**
     * @param array<int, list<int>> $predecessors
     * @param array<int, list<int>> $successors
     * @return list<int>|null
     */
    private function topological(array $predecessors, array $successors): ?array
    {
        $remaining = array_map('count', $predecessors);
        $queue = array_keys(array_filter($remaining, static fn (int $count): bool => $count === 0));
        sort($queue);
        $order = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            $order[] = $id;
            foreach ($successors[$id] as $successor) {
                if (--$remaining[$successor] === 0) {
                    $queue[] = $successor;
                }
            }
        }

        return count($order) === count($predecessors) ? $order : null;
    }
}
