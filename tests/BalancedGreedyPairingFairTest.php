<?php

use haugstrup\TournamentUtils\BalancedGreedyPairing;
use haugstrup\TournamentUtils\BalancedGreedyPairingFair;
use PHPUnit\Framework\TestCase;

class BalancedGreedyPairingFairTest extends TestCase
{
    private function players(int $n): array
    {
        $list = [];
        for ($i = 1; $i <= $n; $i++) {
            $list['P'.$i] = 'P'.$i;
        }

        return $list;
    }

    public function test_same_group_sizes_as_parent()
    {
        for ($n = 4; $n <= 40; $n++) {
            $list = $this->players($n);
            $a = (new BalancedGreedyPairing($list, [], 4, []))->build()['groups'];
            $b = (new BalancedGreedyPairingFair($list, [], 4, []))->build()['groups'];
            $sizes = fn ($groups) => array_map('count', $groups);
            $this->assertEquals($sizes($a), $sizes($b), "$n players");
        }
        for ($n = 2; $n <= 21; $n++) {
            $list = $this->players($n);
            $a = (new BalancedGreedyPairing($list, [], 2, []))->build()['groups'];
            $b = (new BalancedGreedyPairingFair($list, [], 2, []))->build()['groups'];
            $this->assertEquals(array_map('count', $a), array_map('count', $b), "$n players, pairs");
        }
    }

    public function test_short_spots_go_to_players_with_fewest_short_groups()
    {
        // 13 players: 3 groups of 3 and 1 of 4, so 9 short spots. Exactly
        // 9 players have no short group yet, so they must get the short spots,
        // even though they have all played each other.
        $list = $this->players(13);
        $three = [];
        $matched = [];
        for ($i = 10; $i <= 13; $i++) {
            $three['P'.$i] = 1;
        }
        for ($i = 1; $i <= 9; $i++) {
            for ($j = 1; $j <= 9; $j++) {
                if ($i !== $j) {
                    $matched['P'.$i][] = 'P'.$j;
                }
            }
        }
        for ($k = 0; $k < 20; $k++) {
            // The history above is made up and doesn't add up to whole
            // rounds, so don't infer rounds played from it.
            $c = new BalancedGreedyPairingFair($list, $matched, 4, $three);
            $c->infer_rounds = false;
            $groups = $c->build()['groups'];
            foreach ($groups as $g) {
                foreach ($g as $p) {
                    $this->assertSame(count($g) === 4, isset($three[$p]), "$p in a group of ".count($g));
                }
            }
        }
    }

    public function test_spread_stays_at_most_one_over_an_event()
    {
        foreach ([5, 6, 7, 9, 10, 11, 13, 14, 15, 18, 19, 22, 23] as $n) {
            $list = $this->players($n);
            $opp = [];
            $three = [];
            for ($r = 0; $r < 8; $r++) {
                $groups = (new BalancedGreedyPairingFair($list, $opp, 4, $three))->build()['groups'];
                $placed = [];
                foreach ($groups as $g) {
                    foreach ($g as $p) {
                        $placed[] = $p;
                        foreach ($g as $q) {
                            if ($p !== $q) {
                                $opp[$p][] = $q;
                            }
                        }
                        if (count($g) < 4) {
                            $three[$p] = ($three[$p] ?? 0) + 1;
                        }
                    }
                }
                sort($placed);
                $expected = array_values($list);
                sort($expected);
                $this->assertEquals($expected, $placed, "$n players, round $r: everyone placed once");

                $counts = array_map(fn ($p) => $three[$p] ?? 0, array_keys($list));
                $this->assertLessThanOrEqual(1, max($counts) - min($counts), "$n players, round $r");
            }
        }
    }

    public function test_cost_matches_parent()
    {
        $list = $this->players(12);
        $matched = ['P1' => ['P2', 'P2', 'P3', 'P5'], 'P2' => ['P1', 'P1', 'P4'], 'P3' => ['P1'], 'P4' => ['P2'], 'P5' => ['P1']];
        $three = ['P1' => 1, 'P4' => 2];
        $old = new BalancedGreedyPairing($list, $matched, 4, $three);
        $new = new BalancedGreedyPairingFair($list, $matched, 4, $three);
        foreach ([['P1', 'P2'], ['P1', 'P2', 'P3'], ['P2', 'P1', 'P4', 'P5'], ['P3', 'P6', 'P1'], ['P7', 'P8']] as $g) {
            $this->assertSame($old->cost_for_players($g, false), $new->cost_for_players($g, false));
            $this->assertSame($old->cost_for_players($g, true), $new->cost_for_players($g, true));
        }
    }

    public function test_late_arrivals_do_not_sit_short_round_after_round()
    {
        // 17 players for 3 rounds, then 4 more join (21 players, 9 short
        // spots per round). With rounds played given, no late arrival gets
        // short groups in two consecutive rounds.
        for ($seed = 1; $seed <= 10; $seed++) {
            mt_srand($seed);
            $list = $this->players(17);
            $opp = [];
            $three = [];
            $played = [];
            $last = [];
            for ($r = 0; $r < 8; $r++) {
                if ($r === 3) {
                    $list += ['L1' => 'L1', 'L2' => 'L2', 'L3' => 'L3', 'L4' => 'L4'];
                }
                // Odd seeds pass rounds played, even seeds let the class infer it.
                $groups = (new BalancedGreedyPairingFair($list, $opp, 4, $three, $seed % 2 ? $played : []))->build()['groups'];
                foreach ($groups as $g) {
                    foreach ($g as $p) {
                        foreach ($g as $q) {
                            if ($p !== $q) {
                                $opp[$p][] = $q;
                            }
                        }
                        if (count($g) < 4) {
                            $three[$p] = ($three[$p] ?? 0) + 1;
                            if ($p[0] === 'L') {
                                $this->assertNotSame($r - 1, $last[$p] ?? null, "seed $seed: $p short in rounds ".($r - 1)." and $r");
                            }
                            $last[$p] = $r;
                        }
                    }
                }
                foreach ($list as $p) {
                    $played[$p] = ($played[$p] ?? 0) + 1;
                }

                // Players present from the start still differ by at most 1.
                $full = array_map(fn ($i) => $three['P'.$i] ?? 0, range(1, 17));
                $this->assertLessThanOrEqual(1, max($full) - min($full), "seed $seed round $r");
            }
        }
    }

    public function test_relaxed_mode_never_lets_spread_reach_three()
    {
        foreach ([13, 18, 22] as $n) {
            $list = $this->players($n);
            $opp = [];
            $three = [];
            for ($r = 0; $r < 10; $r++) {
                $c = new BalancedGreedyPairingFair($list, $opp, 4, $three);
                $c->max_spread = 2;
                foreach ($c->build()['groups'] as $g) {
                    foreach ($g as $p) {
                        foreach ($g as $q) {
                            if ($p !== $q) {
                                $opp[$p][] = $q;
                            }
                        }
                        if (count($g) < 4) {
                            $three[$p] = ($three[$p] ?? 0) + 1;
                        }
                    }
                }
                $counts = array_map(fn ($p) => $three[$p] ?? 0, array_keys($list));
                $this->assertLessThanOrEqual(2, max($counts) - min($counts), "$n players, round $r");
            }
        }
    }

    public function test_infers_rounds_played_from_history()
    {
        // 13 players, then 3 join after round 2; 1 and 3 games per round.
        foreach ([1, 3] as $games) {
            $list = $this->players(13);
            $opp = [];
            $three = [];
            $played = [];
            for ($r = 0; $r < 6; $r++) {
                if ($r === 2) {
                    $list += ['L1' => 'L1', 'L2' => 'L2', 'L3' => 'L3'];
                }
                $c = new BalancedGreedyPairingFair($list, $opp, 4, $three);
                if ($r > 0) {
                    $inferred = $c->infer_rounds_played();
                    foreach ($list as $p) {
                        $this->assertSame($played[$p] ?? 0, $inferred[$p], "$games games, round $r, $p");
                    }
                }
                foreach ($c->build()['groups'] as $g) {
                    foreach ($g as $p) {
                        foreach ($g as $q) {
                            if ($p !== $q) {
                                for ($k = 0; $k < $games; $k++) {
                                    $opp[$p][] = $q;
                                }
                            }
                        }
                        if (count($g) < 4) {
                            $three[$p] = ($three[$p] ?? 0) + 1;
                        }
                        $played[$p] = ($played[$p] ?? 0) + 1;
                    }
                }
            }
        }
    }

    public function test_one_or_two_players_make_one_group_without_warnings()
    {
        foreach ([1, 2, 3] as $count) {
            $list = [];
            for ($i = 1; $i <= $count; $i++) {
                $list[$i] = $i;
            }
            $groups = (new BalancedGreedyPairingFair($list, [], 4, [1 => 1]))->build()['groups'];
            $this->assertSame([array_values($list)], array_map(function ($g) {
                sort($g);

                return $g;
            }, $groups));
        }
    }
}
