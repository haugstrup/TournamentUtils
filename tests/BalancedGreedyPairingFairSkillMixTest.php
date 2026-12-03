<?php

use haugstrup\TournamentUtils\BalancedGreedyPairingFair;
use PHPUnit\Framework\TestCase;

class BalancedGreedyPairingFairSkillMixTest extends TestCase
{
    private function players(int $n): array
    {
        $list = [];
        for ($i = 1; $i <= $n; $i++) {
            $list['P'.$i] = 'P'.$i;
        }

        return $list;
    }

    public function test_without_standings_matches_fair_class()
    {
        foreach ([8, 13, 18, 33] as $n) {
            $list = $this->players($n);
            $matched = ['P1' => ['P2', 'P3'], 'P2' => ['P1'], 'P3' => ['P1']];
            mt_srand($n);
            $a = (new BalancedGreedyPairingFair($list, $matched, 4, ['P4' => 1]))->build();
            mt_srand($n);
            $b = (new BalancedGreedyPairingFair($list, $matched, 4, ['P4' => 1], [], []))->build();
            $this->assertSame($a, $b, "$n players");
        }
    }

    public function test_never_raises_repeat_cost_and_keeps_three_player_rule()
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            mt_srand($seed);
            $n = mt_rand(9, 40);
            $list = $this->players($n);
            $ids = array_keys($list);
            $matched = [];
            for ($k = 0; $k < $n * 3; $k++) {
                $p = $ids[mt_rand(0, $n - 1)];
                $q = $ids[mt_rand(0, $n - 1)];
                if ($p !== $q) {
                    $matched[$p][] = $q;
                    $matched[$q][] = $p;
                }
            }
            $three = [];
            foreach ($ids as $i => $id) {
                $three[$id] = $i % 3 === 0 ? 1 : 0;
            }
            $standings = [];
            foreach ($ids as $id) {
                $standings[$id] = mt_rand(0, 50);
            }

            mt_srand($seed * 7);
            $fair = (new BalancedGreedyPairingFair($list, $matched, 4, $three))->build();
            mt_srand($seed * 7);
            $mix = (new BalancedGreedyPairingFair($list, $matched, 4, $three, [], $standings))->build();

            $this->assertLessThanOrEqual($fair['cost'], $mix['cost'], "seed $seed");

            $placed = array_merge(...$mix['groups']);
            sort($placed);
            sort($ids);
            $this->assertEquals($ids, $placed, "seed $seed: everyone placed once");

            // The same short-group counts end up in short groups as in the fair solution.
            $shortCounts = function ($groups) use ($three) {
                $c = [];
                foreach ($groups as $g) {
                    if (count($g) < 4) {
                        foreach ($g as $p) {
                            $c[] = $three[$p];
                        }
                    }
                }
                sort($c);

                return $c;
            };
            $this->assertEquals($shortCounts($fair['groups']), $shortCounts($mix['groups']), "seed $seed");
        }
    }

    public function test_player_with_hard_schedule_meets_weaker_opponents()
    {
        // 16 players. P1 has met the four strongest players twice each so
        // far, so the mix should keep the other top players away from P1.
        $list = $this->players(16);
        $standings = [];
        for ($i = 1; $i <= 16; $i++) {
            $standings['P'.$i] = 100 - $i;   // P1 strongest ... P16 weakest
        }
        $matched = ['P1' => ['P2', 'P3', 'P4', 'P5', 'P2', 'P3', 'P4', 'P5']];
        foreach (['P2', 'P3', 'P4', 'P5'] as $p) {
            $matched[$p] = ['P1', 'P1'];
        }

        $sum = 0;
        for ($k = 0; $k < 30; $k++) {
            $groups = (new BalancedGreedyPairingFair($list, $matched, 4, [], [], $standings))->build()['groups'];
            foreach ($groups as $g) {
                if (in_array('P1', $g, true)) {
                    foreach ($g as $p) {
                        if ($p !== 'P1') {
                            $sum += (int) substr($p, 1);
                        }
                    }
                }
            }
        }
        // Mean opponent seed number; a random draw from P6..P16 averages 11.
        $this->assertGreaterThan(11, $sum / 90);
    }

    public function test_standings_ties_share_strength()
    {
        $list = $this->players(8);
        $m = new BalancedGreedyPairingFair($list, [], 4, [], [], ['P1' => 5, 'P2' => 5, 'P3' => 1, 'P4' => 9]);
        $groups = $m->build()['groups'];
        $this->assertCount(2, $groups);
    }
}
