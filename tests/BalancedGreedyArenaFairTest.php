<?php

use haugstrup\TournamentUtils\BalancedGreedyArenaFair;
use PHPUnit\Framework\TestCase;

/**
 * The first tests are BalancedGreedyArenaTest's, run on this class (same
 * behavior without labels). The rest cover Label banks.
 */
class BalancedGreedyArenaFairTest extends TestCase
{
    public function test_assigns_arena_to_every_group()
    {
        $groups = [
            [1, 2, 3, 4],
            [5, 6, 7, 8],
            [9, 10, 11, 12],
        ];
        $arenas = [90, 91, 92, 93, 94, 95];
        $amount = 1;

        $builder = new BalancedGreedyArenaFair($groups, $arenas, $amount, []);
        $solution = $builder->build();
        foreach ($solution['groups'] as $group) {
            $this->assertEquals(count($group), $amount);
            $this->assertContainsOnly('integer', $group);
        }
        $this->assertEquals(count($solution['groups']), count($groups));
        $this->assertEquals($solution['cost'], 0);
    }

    public function test_does_not_assign_to_skip_list_entry()
    {
        $groups = [
            [1, 2, 3, 4],
            [5, 6, 7, 8],
            [9, 10, 11, 12],
        ];
        $arenas = [90, 91, 92, 93, 94, 95, 96, 97, 98, 99];
        $amount = 3;

        $builder = new BalancedGreedyArenaFair($groups, $arenas, $amount, []);
        $builder->skip_list = ['1,1'];
        $solution = $builder->build();
        $this->assertEquals($solution['groups'][1][1], null);
        $this->assertEquals(count($solution['groups']), count($groups));
        $this->assertEquals($solution['cost'], 0);
    }

    public function test_assigns_arena_only_once()
    {
        $groups = [
            [1, 2, 3, 4],
            [5, 6, 7, 8],
            [9, 10, 11, 12],
        ];
        $arenas = [90, 91];
        $amount = 1;

        $builder = new BalancedGreedyArenaFair($groups, $arenas, $amount, []);
        $solution = $builder->build();

        $used_arenas = [];
        foreach ($solution['groups'] as $group) {
            $used_arenas[] = $group[0];
        }
        sort($used_arenas);
        $this->assertEquals($used_arenas, [null, 90, 91]);

        $this->assertEquals(count($solution['groups']), count($groups));
        $this->assertEquals($solution['cost'], 0);
    }

    public function test_assigns_arena_once_per_amount()
    {
        $groups = [
            [1, 2, 3, 4],
            [5, 6, 7, 8],
            [9, 10, 11, 12],
        ];
        $arenas = [90, 91];
        $amount = 2;

        $builder = new BalancedGreedyArenaFair($groups, $arenas, $amount, []);
        $solution = $builder->build();

        $first_used_arenas = [];
        $second_used_arenas = [];
        foreach ($solution['groups'] as $group) {
            $first_used_arenas[] = $group[0];
            $second_used_arenas[] = $group[1];
        }
        sort($first_used_arenas);
        sort($second_used_arenas);
        $this->assertEquals($first_used_arenas, [null, 90, 91]);
        $this->assertEquals($second_used_arenas, [null, 90, 91]);

        $this->assertEquals(count($solution['groups']), count($groups));
        $this->assertEquals($solution['cost'], 0);
    }

    public function test_does_not_assign_same_arena_more_than_once_to_group()
    {
        $groups = [
            [1, 2, 3, 4],
        ];
        $arenas = [90, 91, 92, 93];
        $arena_plays = [
            // player 1 has played everything except 93
            1 => [90 => 1, 91 => 2, 92 => 2],
        ];
        $amount = 2;

        $builder = new BalancedGreedyArenaFair($groups, $arenas, $amount, $arena_plays);
        $solution = $builder->build();

        $sorted = $solution['groups'][0];
        sort($sorted);

        $this->assertEquals($sorted, [90, 93]);
        $this->assertEquals($solution['cost'], 5);
    }

    public function test_calculates_cost_with_no_previous_plays()
    {
        $arena_plays = [];
        $builder = new BalancedGreedyArenaFair([], [], 1, $arena_plays);
        $cost = $builder->cost_for_selection([1, 2, 3, 4], 90);
        $this->assertEquals(0, $cost);
    }

    public function test_calculates_cost_with_previous_plays()
    {
        $arena_plays = [
            1 => [90 => 1],
            3 => [90 => 2],
        ];
        $builder = new BalancedGreedyArenaFair([], [], 1, $arena_plays);
        $cost = $builder->cost_for_selection([1, 2, 3, 4], 90);
        $this->assertEquals(5, $cost);
    }

    public function test_calculates_cost_with_other_previous_plays()
    {
        $arena_plays = [
            1 => [90 => 1],
            4 => [90 => 2, 91 => 2, 92 => 1],
        ];
        $builder = new BalancedGreedyArenaFair([], [], 1, $arena_plays);
        $cost = $builder->cost_for_selection([1, 2, 3, 4], 90);
        $this->assertEquals(8, $cost);
    }

    // Label banks

    /** 4 machines each for NEW (100s), MID (200s) and OLD (300s). */
    private function arenas(int $perLabel): array
    {
        $labels = [];
        foreach (['NEW' => 100, 'MID' => 200, 'OLD' => 300] as $label => $base) {
            for ($i = 1; $i <= $perLabel; $i++) {
                $labels[$base + $i] = [$label];
            }
        }

        return $labels;
    }

    private function groups(int $count): array
    {
        $groups = [];
        for ($g = 0; $g < $count; $g++) {
            $groups[] = [4 * $g + 1, 4 * $g + 2, 4 * $g + 3, 4 * $g + 4];
        }

        return $groups;
    }

    public function test_every_group_plays_each_label_once()
    {
        $labels = $this->arenas(4);
        $result = (new BalancedGreedyArenaFair($this->groups(12), array_keys($labels), 1, [], $labels, ['NEW', 'MID', 'OLD']))->build();

        $this->assertCount(12, $result['groups']);
        foreach ($result['groups'] as $g => $arenas) {
            $this->assertCount(3, $arenas);
            $played = array_map(fn ($a) => $labels[$a][0], $arenas);
            sort($played);
            $this->assertEquals(['MID', 'NEW', 'OLD'], $played);
            $this->assertEquals(array_map(fn ($a) => $labels[$a][0], $arenas), $result['labels'][$g]);
        }
    }

    public function test_default_keeps_one_label_per_game_for_every_group()
    {
        $labels = $this->arenas(4);
        $result = (new BalancedGreedyArenaFair($this->groups(12), array_keys($labels), 1, [], $labels, ['NEW', 'MID', 'OLD']))->build();

        foreach ($result['groups'] as $g => $arenas) {
            $this->assertEquals(['NEW', 'MID', 'OLD'], array_map(fn ($a) => $labels[$a][0], $arenas));
            $this->assertEquals(['NEW', 'MID', 'OLD'], $result['labels'][$g]);
        }
    }

    public function test_short_labels_are_shared_in_lanes()
    {
        // 12 groups, 4 machines per label: each machine takes 3 groups per
        // game, and the groups that share a NEW machine also share their MID
        // and OLD machines, so they move through the bank together.
        $labels = $this->arenas(4);
        $result = (new BalancedGreedyArenaFair($this->groups(12), array_keys($labels), 1, [], $labels, ['NEW', 'MID', 'OLD']))->build();

        $lanes = [];
        foreach ($result['groups'] as $g => $arenas) {
            $lanes[implode(',', $arenas)][] = $g;
        }
        $this->assertCount(4, $lanes);
        foreach ($lanes as $members) {
            $this->assertCount(3, $members);
        }
        for ($slot = 0; $slot < 3; $slot++) {
            $used = array_count_values(array_map(fn ($arenas) => $arenas[$slot], $result['groups']));
            $this->assertCount(4, $used);
            $this->assertEquals(3, max($used));
        }
    }

    public function test_plentiful_labels_keep_the_directors_order()
    {
        $labels = $this->arenas(12);
        $result = (new BalancedGreedyArenaFair($this->groups(12), array_keys($labels), 1, [], $labels, ['NEW', 'MID', 'OLD']))->build();

        foreach ($result['labels'] as $order) {
            $this->assertEquals(['NEW', 'MID', 'OLD'], $order);
        }
    }

    public function test_shares_evenly_when_a_label_is_too_small()
    {
        // 9 groups; NEW and MID have 4 machines, OLD only 2.
        $labels = $this->arenas(4);
        unset($labels[303], $labels[304]);

        foreach (['lanes'] as $mode) {
            $result = (new BalancedGreedyArenaFair($this->groups(9), array_keys($labels), 1, [], $labels, ['NEW', 'MID', 'OLD']))->build();

            foreach ($result['groups'] as $arenas) {
                $this->assertNotContains(null, $arenas);
            }
            for ($slot = 0; $slot < 3; $slot++) {
                $byLabel = [];
                foreach ($result['groups'] as $arenas) {
                    $a = $arenas[$slot];
                    $byLabel[$labels[$a][0]][$a] = ($byLabel[$labels[$a][0]][$a] ?? 0) + 1;
                }
                foreach ($byLabel as $label => $counts) {
                    $this->assertLessThanOrEqual(1, max($counts) - min($counts), "$mode slot $slot: $label sharing should be even");
                }
            }
        }
    }

    public function test_avoids_machines_the_group_already_played()
    {
        $labels = $this->arenas(4);
        $groups = [[1, 2, 3, 4]];
        $plays = [];
        foreach ([1, 2, 3, 4] as $p) {
            $plays[$p] = [101 => 1, 102 => 1, 103 => 1, 201 => 1];
        }
        $result = (new BalancedGreedyArenaFair($groups, array_keys($labels), 1, $plays, $labels, ['NEW', 'MID', 'OLD']))->build();

        $this->assertEquals(104, $result['groups'][0][0]);
        $this->assertNotEquals(201, $result['groups'][0][1]);
    }

    public function test_accepts_plain_string_labels_and_keeps_group_keys()
    {
        $labels = [11 => 'A', 12 => 'A', 21 => 'B', 22 => 'B'];
        $groups = [5 => [1, 2, 3], 7 => [4, 5, 6]];
        $result = (new BalancedGreedyArenaFair($groups, array_keys($labels), 1, [], $labels, ['A', 'B']))->build();

        $this->assertEquals([5, 7], array_keys($result['groups']));
        foreach ($result['groups'] as $arenas) {
            $this->assertEquals(['A', 'B'], array_map(fn ($a) => $labels[$a], $arenas));
        }
    }

    public function test_machine_counts_for_a_slot_label_in_any_position_and_other_labels_are_ignored()
    {
        // "R1 Old, Old, R1": shown as "R1 Old", grouped as "Old". Notes and
        // locations ("EB Off", "Annex") are not groupings.
        $labels = [
            1 => ['R1 New', 'New', 'R1'],
            2 => ['EB Off', 'New'],
            3 => ['R1 Old', 'Old', 'R1'],
            4 => ['Annex', 'Old'],
            5 => ['Annex'],
        ];
        $result = (new BalancedGreedyArenaFair([[11, 12, 13, 14], [21, 22, 23, 24]], [1, 2, 3, 4, 5], 1, [], $labels, ['New', 'Old']))->build();

        foreach ($result['groups'] as $arenas) {
            $this->assertContains($arenas[0], [1, 2]);
            $this->assertContains($arenas[1], [3, 4]);
        }
        $this->assertNotSame($result['groups'][0][0], $result['groups'][1][0]);
        $this->assertNotSame($result['groups'][0][1], $result['groups'][1][1]);
    }
}
