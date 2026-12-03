<?php

use haugstrup\TournamentUtils\BalancedGreedyArena;
use haugstrup\TournamentUtils\BalancedGreedyPairing;
use haugstrup\TournamentUtils\LabelPlanner;
use PHPUnit\Framework\TestCase;

class LabelPlannerTest extends TestCase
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

    private function players(int $count): array
    {
        return range(1, $count);
    }

    /** Each player's games per grouping label, from their plays per arena. */
    private function counts(LabelPlanner $planner, array $grouping): array
    {
        sort($grouping);

        return $planner->labelCounts($grouping);
    }

    public function test_without_grouping_labels_it_plans_nothing()
    {
        $labels = $this->arenas(4);
        $planner = new LabelPlanner($this->players(24), [], $labels, array_keys($labels));

        $this->assertSame([], $planner->plan());
    }

    public function test_every_player_is_in_exactly_one_bucket_of_a_groupable_size()
    {
        mt_srand(1);
        $labels = $this->arenas(4);
        $players = $this->players(47);
        $buckets = (new LabelPlanner($players, [], $labels, array_keys($labels), ['New', 'Mid', 'Old']))->plan();

        $seen = [];
        foreach ($buckets as $label => $ps) {
            $this->assertContains($label, ['New', 'Mid', 'Old']);
            $this->assertTrue(LabelPlanner::validSize(count($ps)), "bucket $label has ".count($ps).' players');
            foreach ($ps as $p) {
                $this->assertArrayNotHasKey($p, $seen);
                $seen[$p] = true;
            }
        }
        $this->assertCount(47, $seen);
    }

    public function test_a_whole_event_ends_with_equal_games_per_label()
    {
        mt_srand(2);
        $grouping = ['New', 'Mid', 'Old'];
        $labels = $this->arenas(4);
        $players = $this->players(48);
        $plays = [];
        $opponents = [];
        $three = [];

        // 6 single-game rounds: everyone plays each label twice.
        for ($round = 0; $round < 6; $round++) {
            $planner = new LabelPlanner($players, $plays, $labels, array_keys($labels), $grouping, $opponents);
            $buckets = $planner->plan();
            $this->assertSame(0, $planner->relaxed);

            foreach ($buckets as $label => $ps) {
                $list = array_combine($ps, $ps);
                $groups = (new BalancedGreedyPairing($list, $opponents, 4, $three))->build()['groups'];
                $machines = array_keys(array_filter($labels, fn ($ls) => $ls[0] === $label));
                $arenas = (new BalancedGreedyArena($groups, $machines, 1, $plays))->build()['groups'];
                foreach ($groups as $gi => $group) {
                    $arena = $arenas[$gi][0];
                    $this->assertSame($label, $labels[$arena][0]);
                    foreach ($group as $p) {
                        $plays[$p][$arena] = ($plays[$p][$arena] ?? 0) + 1;
                        foreach ($group as $q) {
                            if ($q !== $p) {
                                $opponents[$p][] = $q;
                            }
                        }
                    }
                }
            }

            // After every round, each player's counts are within 1 of each other.
            $check = new LabelPlanner($players, $plays, $labels, [], $grouping);
            foreach ($this->counts($check, $grouping) as $p => $c) {
                $this->assertLessThanOrEqual(1, max($c) - min($c), "player $p after round $round");
            }
        }

        $check = new LabelPlanner($players, $plays, $labels, [], $grouping);
        foreach ($this->counts($check, $grouping) as $p => $c) {
            $this->assertEquals(['Mid' => 2, 'New' => 2, 'Old' => 2], $c, "player $p");
        }
    }

    public function test_unequal_shares_end_in_the_directors_ratio()
    {
        mt_srand(3);
        $grouping = ['New', 'Mid', 'Old'];
        $weights = ['New' => 1, 'Mid' => 1, 'Old' => 2];
        // Machines roughly in proportion to the shares.
        $labels = [];
        foreach (['New' => [100, 3], 'Mid' => [200, 3], 'Old' => [300, 6]] as $label => [$base, $count]) {
            for ($i = 1; $i <= $count; $i++) {
                $labels[$base + $i] = [$label];
            }
        }
        $players = $this->players(42);
        $plays = [];

        // 8 single-game rounds: everyone plays New twice, Mid twice, Old 4 times.
        for ($round = 0; $round < 8; $round++) {
            $planner = new LabelPlanner($players, $plays, $labels, array_keys($labels), $grouping, [], [], $weights);
            $buckets = $planner->plan();
            $this->assertSame(0, $planner->relaxed);

            foreach ($buckets as $label => $ps) {
                $this->assertTrue(LabelPlanner::validSize(count($ps)), "bucket $label has ".count($ps).' players');
                $groups = (new BalancedGreedyPairing(array_combine($ps, $ps), [], 4, []))->build()['groups'];
                $machines = array_keys(array_filter($labels, fn ($ls) => $ls[0] === $label));
                foreach (array_values($groups) as $gi => $group) {
                    $arena = $machines[$gi % count($machines)];
                    foreach ($group as $p) {
                        $plays[$p][$arena] = ($plays[$p][$arena] ?? 0) + 1;
                    }
                }
            }

            // Nobody is ever above their share: after t games, at most
            // ceil(weight * t / 4) on each label.
            $check = new LabelPlanner($players, $plays, $labels, [], $grouping);
            $t = $round + 1;
            foreach ($this->counts($check, $grouping) as $p => $c) {
                foreach ($c as $label => $n) {
                    $this->assertLessThanOrEqual((int) ceil($weights[$label] * $t / 4), $n, "player $p, $label after round $round");
                }
            }
        }

        $check = new LabelPlanner($players, $plays, $labels, [], $grouping);
        foreach ($this->counts($check, $grouping) as $p => $c) {
            $this->assertEquals(['Mid' => 2, 'New' => 2, 'Old' => 4], $c, "player $p");
        }
    }

    public function test_equal_weights_plan_exactly_as_no_weights()
    {
        $labels = $this->arenas(3);
        $players = $this->players(37);
        $plays = [];
        foreach ($players as $p) {
            $plays[$p][100 + $p % 3 + 1] = 1;
        }
        mt_srand(4);
        $a = (new LabelPlanner($players, $plays, $labels, array_keys($labels), ['New', 'Mid', 'Old']))->plan();
        mt_srand(4);
        $b = (new LabelPlanner($players, $plays, $labels, array_keys($labels), ['New', 'Mid', 'Old'], [], [], ['New' => 2, 'Mid' => 2, 'Old' => 2]))->plan();
        $this->assertSame($a, $b);
    }

    public function test_only_grouping_labels_count_and_a_machine_can_carry_several_labels()
    {
        $labels = [
            1 => ['R1 Old', 'Old', 'R1'],   // an Old machine, not listed first
            2 => ['Old'],
            3 => ['EB Off', 'New'],         // a note before the grouping label
            4 => 'New',                     // a plain string label
            5 => ['Row 2'],                 // a location only: not in any grouping
            6 => [' New '],                 // stray spaces
        ];
        $planner = new LabelPlanner([], [], $labels, array_keys($labels), ['New', 'Old']);

        $this->assertSame('Old', $planner->groupingOf(1));
        $this->assertSame('New', $planner->groupingOf(3));
        $this->assertSame('New', $planner->groupingOf(4));
        $this->assertNull($planner->groupingOf(5));
        $this->assertSame('New', $planner->groupingOf(6));
        $this->assertEquals(['New' => 3, 'Old' => 2], $planner->capacity());

        // Plays on machine 5 don't count toward any label.
        $planner = new LabelPlanner([7], [7 => [1 => 1, 3 => 2, 5 => 4]], $labels, [], ['New', 'Old']);
        $this->assertEquals([7 => ['New' => 2, 'Old' => 1]], $planner->labelCounts(['New', 'Old']));
    }

    public function test_machines_without_a_grouping_label_are_not_planned_for()
    {
        mt_srand(3);
        $labels = $this->arenas(3) + [401 => ['Row 2'], 402 => ['Row 2']];
        $buckets = (new LabelPlanner($this->players(24), [], $labels, array_keys($labels), ['New', 'Mid', 'Old']))->plan();

        $this->assertEqualsCanonicalizing(['New', 'Mid', 'Old'], array_keys($buckets));
    }

    public function test_opponent_mixing_keeps_the_planned_bucket_sizes()
    {
        $labels = $this->arenas(4);
        $players = $this->players(48);
        $grouping = ['New', 'Mid', 'Old'];
        // Everyone has played one New game; players 1 to 12 have all met each other.
        $plays = [];
        $opponents = [];
        foreach ($players as $p) {
            $plays[$p] = [101 => 1];
            if ($p <= 12) {
                $opponents[$p] = array_values(array_diff(range(1, 12), [$p]));
            }
        }

        mt_srand(4);
        $plain = (new LabelPlanner($players, $plays, $labels, array_keys($labels), $grouping))->plan();
        mt_srand(4);
        $mixed = (new LabelPlanner($players, $plays, $labels, array_keys($labels), $grouping, $opponents))->plan();

        $this->assertEquals(array_map('count', $plain), array_map('count', $mixed));
        $this->assertArrayNotHasKey('New', $mixed);

        // With mixing, players 1 to 12 are split as evenly as the sizes allow.
        foreach ($mixed as $ps) {
            $this->assertLessThanOrEqual(6, count(array_intersect($ps, range(1, 12))));
        }
    }

    public function test_short_spots_can_go_to_players_with_the_fewest_3_player_groups()
    {
        $labels = $this->arenas(4);
        $players = $this->players(30);
        $grouping = ['New', 'Mid', 'Old'];
        // Everyone has played 3 games, one per label; players 1 to 22 have
        // played one 3-player group, the rest none.
        $plays = [];
        $three = [];
        foreach ($players as $p) {
            $plays[$p] = [101 => 1, 201 => 1, 301 => 1];
            $three[$p] = $p <= 22 ? 1 : 0;
        }

        for ($seed = 1; $seed <= 20; $seed++) {
            mt_srand($seed);
            $buckets = (new LabelPlanner($players, $plays, $labels, array_keys($labels), $grouping, [], $three))->plan();
            $spots = 0;
            foreach ($buckets as $ps) {
                $short = 3 * LabelPlanner::shortGroups(count($ps));
                $spots += $short;
                // Every short spot in the bucket can go to a player without a 3-player group.
                $fresh = count(array_filter($ps, fn ($p) => $three[$p] === 0));
                $this->assertGreaterThanOrEqual($short, $fresh, "seed $seed");
            }
            $this->assertGreaterThan(0, $spots);
        }
    }

    public function test_too_few_players_to_split_stay_together()
    {
        $labels = $this->arenas(2);
        $buckets = (new LabelPlanner($this->players(5), [], $labels, array_keys($labels), ['New', 'Mid', 'Old']))->plan();

        $this->assertCount(1, $buckets);
        $this->assertCount(5, reset($buckets));
    }
}
