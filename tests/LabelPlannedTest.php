<?php

use haugstrup\TournamentUtils\BalancedArena;
use haugstrup\TournamentUtils\BalancedGreedyPairing;
use haugstrup\TournamentUtils\LabelPlannedArena;
use haugstrup\TournamentUtils\LabelPlannedPairing;
use haugstrup\TournamentUtils\LabelPlanner;
use PHPUnit\Framework\TestCase;

class LabelPlannedTest extends TestCase
{
    /** $perLabel machines each for New (100s), Mid (200s) and Old (300s). */
    private function arenas(int $perLabel): array
    {
        $labels = [];
        foreach (['New' => 100, 'Mid' => 200, 'Old' => 300] as $label => $base) {
            for ($i = 1; $i <= $perLabel; $i++) {
                $labels[$base + $i] = [$label];
            }
        }

        return $labels;
    }

    private function list(int $count): array
    {
        $ids = range(1, $count);

        return array_combine($ids, $ids);
    }

    public function test_without_grouping_labels_both_calls_match_the_usual_classes()
    {
        $list = $this->list(22);
        $machines = array_keys($this->arenas(3));

        mt_srand(5);
        $a = (new LabelPlannedPairing($list, [], 4, []))->build();
        mt_srand(5);
        $b = (new BalancedGreedyPairing($list, [], 4, []))->build();
        $this->assertSame($b['groups'], $a['groups']);
        $this->assertSame([], $a['labels']);

        mt_srand(6);
        $c = (new LabelPlannedArena($a['groups'], $machines, 1, []))->build();
        mt_srand(6);
        $d = (new BalancedArena($a['groups'], $machines, 1, []))->build();
        $this->assertSame($d, $c);
    }

    public function test_every_group_plays_one_grouping_on_a_machine_of_that_grouping()
    {
        mt_srand(7);
        $labels = $this->arenas(4);
        $list = $this->list(45);
        $grouping = ['New', 'Mid', 'Old'];
        $result = (new LabelPlannedPairing($list, [], 4, [], [], $labels, array_keys($labels), $grouping))->build();

        $this->assertCount(count($result['groups']), $result['labels']);
        $seen = [];
        foreach ($result['groups'] as $gi => $group) {
            $this->assertContains(count($group), [3, 4]);
            $this->assertContains($result['labels'][$gi], $grouping);
            foreach ($group as $p) {
                $this->assertArrayNotHasKey($p, $seen);
                $seen[$p] = true;
            }
        }
        $this->assertCount(45, $seen);

        $arenas = (new LabelPlannedArena($result['groups'], array_keys($labels), 1, [], $labels, $grouping, $result['labels']))->build()['groups'];
        $used = [];
        foreach ($arenas as $gi => [$arena]) {
            $this->assertNotNull($arena);
            $this->assertSame($result['labels'][$gi], $labels[$arena][0]);
            $this->assertArrayNotHasKey($arena, $used);
            $used[$arena] = true;
        }
    }

    public function test_a_whole_event_through_the_two_calls_ends_with_equal_games_per_grouping()
    {
        mt_srand(8);
        $grouping = ['New', 'Mid', 'Old'];
        $labels = $this->arenas(4);
        $list = $this->list(48);
        $plays = [];
        $opponents = [];
        $three = [];

        for ($round = 0; $round < 6; $round++) {
            $result = (new LabelPlannedPairing($list, $opponents, 4, $three, $plays, $labels, array_keys($labels), $grouping))->build();
            $arenas = (new LabelPlannedArena($result['groups'], array_keys($labels), 1, $plays, $labels, $grouping, $result['labels']))->build()['groups'];
            foreach ($result['groups'] as $gi => $group) {
                foreach ($group as $p) {
                    $plays[$p][$arenas[$gi][0]] = ($plays[$p][$arenas[$gi][0]] ?? 0) + 1;
                    if (count($group) === 3) {
                        $three[$p] = ($three[$p] ?? 0) + 1;
                    }
                    foreach ($group as $q) {
                        if ($q !== $p) {
                            $opponents[$p][] = $q;
                        }
                    }
                }
            }
        }

        $counts = (new LabelPlanner(array_keys($list), $plays, $labels, [], $grouping))->labelCounts(['Mid', 'New', 'Old']);
        foreach ($counts as $p => $c) {
            $this->assertEquals(['Mid' => 2, 'New' => 2, 'Old' => 2], $c, "player $p");
        }
    }

    public function test_a_waiting_game_gets_a_machine_from_its_planned_grouping_without_storing_it()
    {
        mt_srand(10);
        $grouping = ['New', 'Mid', 'Old'];
        $labels = $this->arenas(4);
        $list = $this->list(36);
        $plays = [];
        // Two rounds played, so players need different groupings.
        for ($round = 0; $round < 2; $round++) {
            $result = (new LabelPlannedPairing($list, [], 4, [], $plays, $labels, array_keys($labels), $grouping))->build();
            $arenas = (new LabelPlannedArena($result['groups'], array_keys($labels), 1, $plays, $labels, $grouping, $result['labels']))->build()['groups'];
            foreach ($result['groups'] as $gi => $group) {
                foreach ($group as $p) {
                    $plays[$p][$arenas[$gi][0]] = ($plays[$p][$arenas[$gi][0]] ?? 0) + 1;
                }
            }
        }

        // Round 3: each group waits, then gets its machine in a later call
        // that knows only the group, the free machines and the history.
        $result = (new LabelPlannedPairing($list, [], 4, [], $plays, $labels, array_keys($labels), $grouping))->build();
        foreach ($result['groups'] as $gi => $group) {
            $planned = $result['labels'][$gi];
            $later = (new LabelPlannedArena([$group], array_keys($labels), 1, $plays, $labels, $grouping))->build()['groups'][0][0];
            $this->assertSame($planned, $labels[$later][0], "group $gi");

            // With only other groupings' machines free, it keeps waiting.
            $others = array_keys(array_filter($labels, fn ($ls) => $ls[0] !== $planned));
            $none = (new LabelPlannedArena([$group], $others, 1, $plays, $labels, $grouping))->build()['groups'][0][0];
            $this->assertNull($none, "group $gi");
        }
    }

    public function test_a_machine_with_two_grouping_labels_serves_only_its_first()
    {
        // 201 to 204 are Mid machines that also carry New, listed Mid first.
        $labels = [101 => ['New'], 102 => ['New'], 201 => ['Mid', 'New'], 202 => ['Mid', 'New'], 203 => ['Mid'], 204 => ['Mid'], 301 => ['R1 Old', 'Old'], 302 => ['Old', 'EB Off']];
        $groups = [[1, 2, 3, 4], [5, 6, 7, 8], [9, 10, 11, 12], [13, 14, 15, 16], [17, 18, 19, 20]];
        $groupLabels = [0 => 'New', 1 => 'New', 2 => 'New', 3 => 'Old', 4 => 'Mid'];
        mt_srand(9);
        $arenas = (new LabelPlannedArena($groups, array_keys($labels), 1, [], $labels, ['New', 'Mid', 'Old'], $groupLabels))->build()['groups'];

        $newMachines = array_filter([$arenas[0][0], $arenas[1][0], $arenas[2][0]]);
        sort($newMachines);
        // Only 2 New machines: one New group waits rather than taking a Mid machine.
        $this->assertSame([101, 102], array_values($newMachines));
        $this->assertContains($arenas[3][0], [301, 302]);
        $this->assertContains($arenas[4][0], [201, 202, 203, 204]);
    }

    /** Runs an event of several games per round through both calls; returns each player's games per grouping. */
    private function severalGamesEvent(array $labels, array $grouping, array $weights, int $players, int $games, int $rounds): array
    {
        $list = $this->list($players);
        $machines = array_keys($labels);
        $plays = [];
        $previous = [];
        $planner = new LabelPlanner([], [], $labels, [], $grouping);
        for ($r = 0; $r < $rounds; $r++) {
            mt_srand(100 + $r);
            $pairing = (new LabelPlannedPairing($list, $previous, 4, [], $plays, $labels, $machines, $grouping, $weights, $games))->build();
            $this->assertSame([], $pairing['labels']);
            mt_srand(100 + $r);
            $usual = (new BalancedGreedyPairing($list, $previous, 4, []))->build();
            $this->assertSame($usual['groups'], $pairing['groups']);

            $result = (new LabelPlannedArena($pairing['groups'], $machines, $games, $plays, $labels, $grouping, [], $weights))->build();
            $mix = reset($result['labels']);
            sort($mix);
            foreach ($pairing['groups'] as $gi => $group) {
                $assigned = $result['groups'][$gi];
                $this->assertCount($games, $assigned);
                $own = $result['labels'][$gi];
                sort($own);
                $this->assertSame($mix, $own);
                foreach ($assigned as $slot => $arena) {
                    $this->assertNotNull($arena);
                    $this->assertSame($result['labels'][$gi][$slot], $planner->groupingOf($arena));
                }
                foreach ($group as $p) {
                    foreach ($assigned as $arena) {
                        $plays[$p][$arena] = ($plays[$p][$arena] ?? 0) + 1;
                    }
                    foreach ($group as $q) {
                        if ($p !== $q) {
                            $previous[$p][] = $q;
                        }
                    }
                }
            }
        }
        $planner->players = array_keys($list);
        $planner->arena_plays = $plays;

        return $planner->labelCounts($grouping);
    }

    public function test_several_games_per_round_give_every_group_the_same_groupings()
    {
        // 2 New machines for 7 groups: groups share them, as with Label banks.
        $labels = [];
        foreach ([101, 102] as $a) {
            $labels[$a] = ['New'];
        }
        foreach (range(301, 306) as $a) {
            $labels[$a] = ['Old'];
        }
        $counts = $this->severalGamesEvent($labels, ['New', 'Old'], [], 26, 3, 6);
        foreach ($counts as $c) {
            $this->assertSame(['New' => 9, 'Old' => 9], $c);
        }
    }

    public function test_several_games_per_round_follow_the_directors_shares()
    {
        $counts = $this->severalGamesEvent($this->arenas(4), ['New', 'Mid', 'Old'], ['New' => 3, 'Mid' => 2, 'Old' => 1], 24, 2, 6);
        foreach ($counts as $c) {
            $this->assertSame(['New' => 6, 'Mid' => 4, 'Old' => 2], $c);
        }
    }

    public function test_a_round_of_several_games_skips_a_grouping_with_no_free_machine()
    {
        $labels = $this->arenas(3);
        $free = array_keys(array_filter($labels, fn ($l) => $l[0] !== 'Mid'));
        $planner = new LabelPlanner(range(1, 8), [], $labels, $free, ['New', 'Mid', 'Old']);
        $this->assertSame(['New', 'Old', 'New'], $planner->roundSlots(3));
    }

    public function test_several_games_per_round_vary_the_order_instead_of_sharing_a_short_grouping()
    {
        // 4 New and 8 Old machines for 6 groups, one game of each per round.
        $labels = [];
        foreach (range(101, 104) as $a) {
            $labels[$a] = ['New'];
        }
        foreach (range(301, 308) as $a) {
            $labels[$a] = ['Old'];
        }
        $groups = array_chunk(range(1, 24), 4);
        $shared = function (array $assigned) {
            $n = 0;
            for ($k = 0; $k < 2; $k++) {
                $machines = array_column($assigned, $k);
                $n += count($machines) - count(array_unique($machines));
            }

            return $n;
        };

        mt_srand(3);
        $staggered = (new LabelPlannedArena($groups, array_keys($labels), 2, [], $labels, ['New', 'Old']))->build();
        $this->assertSame(0, $shared($staggered['groups']));
        $orders = array_count_values(array_map(fn ($l) => implode(',', $l), $staggered['labels']));
        $this->assertSame([4, 2], array_values($orders));

        mt_srand(3);
        $arena = new LabelPlannedArena($groups, array_keys($labels), 2, [], $labels, ['New', 'Old']);
        $arena->stagger = false;
        $same = $arena->build();
        $this->assertCount(1, array_unique(array_map(fn ($l) => implode(',', $l), $same['labels'])));
        $this->assertSame(2, $shared($same['groups']));
    }

    public function test_after_a_round_without_a_grouping_several_games_catch_up_over_rounds()
    {
        $labels = [];
        foreach ([101, 102, 103, 104] as $a) {
            $labels[$a] = ['New'];
        }
        foreach ([301, 302, 303, 304] as $a) {
            $labels[$a] = ['Old'];
        }
        $players = range(1, 8);
        $plays = [];
        $rounds = [];
        for ($r = 0; $r < 6; $r++) {
            // No New machine is free in round 3.
            $free = array_keys(array_filter($labels, fn ($l) => $r !== 2 || $l[0] !== 'New'));
            $planner = new LabelPlanner($players, $plays, $labels, $free, ['New', 'Old']);
            $slots = $planner->roundSlots(3);
            $rounds[] = implode(',', $slots);
            foreach ($players as $p) {
                foreach ($slots as $l) {
                    $a = $l === 'New' ? 101 : 301;
                    $plays[$p][$a] = ($plays[$p][$a] ?? 0) + 1;
                }
            }
        }
        $this->assertSame('Old,Old,Old', $rounds[2]);
        $this->assertNotContains('New,New,New', $rounds);
        $planner = new LabelPlanner($players, $plays, $labels, [], ['New', 'Old']);
        $this->assertSame(['New' => 9, 'Old' => 9], $planner->labelCounts(['New', 'Old'])[1]);
    }

    public function test_a_machine_replaced_mid_round_comes_from_the_games_own_grouping()
    {
        $labels = $this->arenas(3);
        $groups = array_chunk(range(1, 24), 4);
        $grouping = ['New', 'Mid', 'Old'];
        $round = (new LabelPlannedArena($groups, array_keys($labels), 3, [], $labels, $grouping))->build();

        // Group 0 has played its first two games; its third machine breaks.
        $plays = [];
        foreach ($groups[0] as $p) {
            foreach (array_slice($round['groups'][0], 0, 2) as $a) {
                $plays[$p][$a] = 1;
            }
        }
        $broken = $round['groups'][0][2];
        $grouping_of_game = $round['labels'][0][2];
        $free = array_values(array_diff(array_keys($labels), [$broken]));
        $replacement = (new LabelPlannedArena([$groups[0]], $free, 1, $plays, $labels, $grouping,
            [$grouping_of_game]))->build();
        $planner = new LabelPlanner([], [], $labels, [], $grouping);
        $this->assertSame($grouping_of_game, $planner->groupingOf($replacement['groups'][0][0]));
    }

    public function test_three_player_groups_go_to_players_with_the_fewest_so_far_in_every_grouping()
    {
        // 47 players, 5/4/3 machines: one 3-player group per round is enough.
        $labels = [];
        foreach (['New' => [101, 105], 'Mid' => [201, 204], 'Old' => [301, 303]] as $l => [$from, $to]) {
            foreach (range($from, $to) as $a) {
                $labels[$a] = [$l];
            }
        }
        $grouping = ['New', 'Mid', 'Old'];
        $list = $this->list(47);
        $plays = [];
        $three = [];
        $previous = [];
        for ($r = 0; $r < 15; $r++) {
            mt_srand(40 + $r);
            $pairing = (new LabelPlannedPairing($list, $previous, 4, $three, $plays, $labels, array_keys($labels), $grouping))->build();
            $result = (new LabelPlannedArena($pairing['groups'], array_keys($labels), 1, $plays, $labels, $grouping, $pairing['labels']))->build();
            $short = 0;
            foreach ($pairing['groups'] as $gi => $group) {
                if (count($group) === 3) {
                    $short++;
                }
                foreach ($group as $p) {
                    if (count($group) === 3) {
                        $three[$p] = ($three[$p] ?? 0) + 1;
                    }
                    foreach ($group as $q) {
                        if ($p !== $q) {
                            $previous[$p][] = $q;
                        }
                    }
                    $a = $result['groups'][$gi][0] ?? array_key_first(array_filter($labels, fn ($l) => $l[0] === $pairing['labels'][$gi]));
                    $plays[$p][$a] = ($plays[$p][$a] ?? 0) + 1;
                }
            }
            $this->assertSame(1, $short, "round $r");
        }
        // 15 rounds x 3 spots = 45 spots for 47 players. Today's pairing
        // class without groupings gives 3 players a second one on these
        // seeds; with groupings at most 4 may, and nobody a third.
        $this->assertLessThanOrEqual(2, max($three));
        $this->assertLessThanOrEqual(4, count(array_filter($three, fn ($c) => $c === 2)));
        $this->assertGreaterThanOrEqual(41, count($three));
    }
}
