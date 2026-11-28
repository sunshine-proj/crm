<?php

namespace App\Tests\Unit\Service\Planning;

use App\Service\Planning\CriticalPath;
use PHPUnit\Framework\TestCase;

final class CriticalPathTest extends TestCase
{
    public function test_forward_and_backward_pass_find_float_and_the_critical_chain(): void
    {
        // 1 (5 d) → 2 (3 d) → 4 (2 d); 1 → 3 (1 d) → 4. Path 1-2-4 is critical; 3 has 2 days of float.
        $result = (new CriticalPath())->compute(
            [1 => ['start' => 0, 'duration' => 5], 2 => ['start' => 0, 'duration' => 3], 3 => ['start' => 0, 'duration' => 1], 4 => ['start' => 0, 'duration' => 2]],
            [[1, 2], [1, 3], [2, 4], [3, 4]],
        );
        self::assertNotNull($result);
        self::assertSame(9, $result['finish']);
        self::assertSame([5, 7], [$result['activities'][2]['early_start'], $result['activities'][2]['early_finish']]);
        self::assertSame([7, 7, 2, false], [$result['activities'][3]['late_start'], $result['activities'][3]['late_finish'], $result['activities'][3]['float'], $result['activities'][3]['critical']]);
        self::assertSame([true, true, true], [$result['activities'][1]['critical'], $result['activities'][2]['critical'], $result['activities'][4]['critical']]);
    }

    public function test_planned_starts_hold_activities_back_and_unlinked_work_gets_float(): void
    {
        $result = (new CriticalPath())->compute([1 => ['start' => 0, 'duration' => 10], 2 => ['start' => 3, 'duration' => 2], 3 => ['start' => 12, 'duration' => 1]], [[2, 3]]);
        self::assertSame([12, 12], [$result['activities'][3]['early_start'], $result['finish']], 'a planned start later than the predecessor finish wins');
        self::assertSame(7, $result['activities'][2]['float']);
        self::assertTrue($result['activities'][3]['critical']);
    }

    public function test_cycles_and_unknown_links(): void
    {
        self::assertNull((new CriticalPath())->compute([1 => ['start' => 0, 'duration' => 1], 2 => ['start' => 0, 'duration' => 1]], [[1, 2], [2, 1]]));
        $result = (new CriticalPath())->compute([1 => ['start' => 0, 'duration' => 2]], [[1, 99], [1, 1]]);
        self::assertSame([1, 0, true], [$result['finish'], $result['activities'][1]['float'], $result['activities'][1]['critical']]);
        self::assertSame(['activities' => [], 'finish' => 0], (new CriticalPath())->compute([], []));
    }
}
