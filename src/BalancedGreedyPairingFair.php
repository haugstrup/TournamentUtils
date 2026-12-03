<?php

namespace haugstrup\TournamentUtils;

require_once 'BalancedGreedyPairing.php';

/**
 * BalancedGreedyPairing with fair 3-player groups.
 *
 * Same inputs, output and greedy search as BalancedGreedyPairing. One rule is
 * added when building groups of 4: the spots in short groups (3-player
 * groups, and the 2-player group at 5 players) go to the players with the
 * fewest short groups so far. Players below the cut-off must take a short
 * spot, players above it can't, and players exactly at the cut-off compete
 * for the remaining short spots on the usual repeat-opponent cost. With a
 * stable field this keeps the spread of short groups across players at most
 * 1 for the whole event: nobody gets a second 3-player group until everyone
 * has had one.
 *
 * The parent class only discourages short groups through its cost
 * ((count * 2)^2 per player), which loses to repeat-opponent costs and to the
 * order players happen to be placed in, so the spread reaches 2 or more in
 * small leagues.
 *
 * Opponent counts are tallied once per build instead of in every cost call.
 * cost_for_players() returns exactly what the parent's does.
 *
 * Optional inputs, each with a default used when the caller doesn't pass
 * it: $rounds_played (5th argument; worked out from the history when
 * empty) and $standings (6th argument; skill mixing is off when empty). With
 * standings from this event only, a second swap pass gives each player a
 * fair mix of opponent strengths over the event, without ever adding a
 * repeat opponent or breaking the 3-player rule.
 */
class BalancedGreedyPairingFair extends BalancedGreedyPairing
{
    /** @var array<string|int, array<string|int, int>> player => [opponent => meetings] */
    protected $opponent_counts = [];

    /** @var array<string|int, int> player => total meetings */
    protected $opponent_totals = [];

    /**
     * Keep the parent's 3-player cost term on top of the hard rule. It no
     * longer decides who plays in a short group, but turning it off measured slightly
     * worse for repeat opponents.
     */
    public $three_player_cost = true;

    /** Swap passes over the best greedy solution (0 turns them off). */
    public $swap_passes = 2;

    /**
     * Optional [player_id => rounds played so far in this event]. Short
     * spots go by short groups per round played instead of by total, so a
     * late arrival isn't pushed into short groups round after round to catch
     * up with players who have played more rounds. When it isn't given, it
     * is worked out from $previously_matched and the 3-player counts (see
     * infer_rounds_played()), so MPE doesn't need to pass anything new.
     */
    public $rounds_played = [];

    /** Work out rounds played from the history when $rounds_played isn't given. */
    public $infer_rounds = true;

    /**
     * 1: strict, nobody gets a second short group until everyone has had
     * one. 2: a player may fall 2 behind when the usual cost prefers it (for
     * example to avoid a repeat opponent), but never 3. Only counts are used
     * in mode 2.
     */
    public $max_spread = 1;

    /**
     * Optional [player_id => score so far in this event]: points, points
     * per game, or standings position. Only the order is used, and either
     * direction works equally well (higher is stronger, or 1 = first
     * place), because the pass evens out each player's distance from the
     * middle of the field. With standings, a second swap pass evens out the
     * strength of each player's opponents over the event (see mix()). Never
     * pass outside ratings (Match Play rating, IFPA rank). Empty (round 1,
     * or not passed): no skill mixing.
     */
    public $standings = [];

    /** Swap passes for the skill mix (0 turns it off). */
    public $mix_passes = 1;

    /** In larger rounds, how many partner groups each group tries swaps with. */
    public $partners = 4;

    /** @var array<string|int, float> player => what decides who plays in a short group (count or rate) */
    protected $short_key = [];

    public function __construct($list, $previously_matched = [], $group_size = 2, $three_player_group_counts = [], $rounds_played = [], $standings = [])
    {
        parent::__construct($list, $previously_matched, $group_size, $three_player_group_counts);
        $this->rounds_played = $rounds_played;
        $this->standings = $standings;

        foreach ($this->previously_matched as $id => $opponents) {
            $counts = array_count_values($opponents);
            $this->opponent_counts[$id] = $counts;
            $this->opponent_totals[$id] = array_sum($counts);
        }
    }

    /**
     * Group sizes for a round, in the same order as the parent class builds
     * them (short groups first).
     */
    public function group_sizes($player_count)
    {
        if ($this->group_size === 4) {
            $special = [5 => [2, 3], 6 => [3, 3], 7 => [3, 4], 9 => [3, 3, 3], 10 => [3, 3, 4], 11 => [3, 4, 4]];
            if (isset($special[$player_count])) {
                return $special[$player_count];
            }
        }

        $num_of_three_player_groups = 0;
        if ($this->group_size === 4) {
            $num_of_three_player_groups = 4 - ($player_count % 4);
            if ($num_of_three_player_groups === 4) {
                $num_of_three_player_groups = 0;
            }
        }

        $sizes = [];
        for ($i = 0; $i < ceil($player_count / $this->group_size); $i++) {
            $size = ($i < $num_of_three_player_groups) ? 3 : $this->group_size;
            if ($this->group_size === 2 && $player_count % 2 > 0 && $i === 0) {
                $size = 1;
            }
            $sizes[] = $size;
        }

        return $sizes;
    }

    /**
     * What decides who plays in a short group: the short-group count. With
     * $rounds_played, a player who missed rounds is compared by their count
     * scaled up to the rounds the longest-present players have played
     * (rounded), that is by rate. A late arrival who just played in a short group then
     * looks "ahead" and waits, instead of catching up round after round.
     * Players who played every round keep their plain count, so the strict
     * rule and the ties among them are unchanged. A player in their first
     * round gets the field's average count.
     */
    /**
     * Rounds played per player, from inputs MPE already passes. In a group of
     * 4 a player gets 3 opponent entries per game, in a group of 3 they get
     * 2, so entries = games per round x (3 x rounds - short groups). Games
     * per round is the greatest common divisor of all opponent counts (every
     * meeting adds one entry per game the group plays). So
     * rounds = (entries / games per round + short groups) / 3. This is exact
     * for groups of 3 and 4; the 2-player group at 5 players is off by a
     * third and gets rounded.
     */
    public function infer_rounds_played()
    {
        if ($this->group_size !== 4) {
            return [];
        }
        $games = 0;
        foreach ($this->opponent_counts as $counts) {
            foreach ($counts as $c) {
                $games = $this->gcd($games, $c);
                if ($games === 1) {
                    break 2;
                }
            }
        }
        if ($games === 0) {
            return [];
        }

        $rounds = [];
        foreach ($this->list as $id => $_) {
            $entries = $this->opponent_totals[$id] ?? 0;
            $short = $this->three_player_group_counts[$id] ?? 0;
            $rounds[$id] = (int) round(($entries / $games + $short) / 3);
        }

        return $rounds;
    }

    private function gcd($a, $b)
    {
        while ($b) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }

    protected function short_keys($ids)
    {
        $keys = [];
        foreach ($ids as $id) {
            $keys[$id] = $this->three_player_group_counts[$id] ?? 0;
        }
        if ($this->max_spread >= 2) {
            return $keys;
        }
        if (! $this->rounds_played && $this->infer_rounds) {
            $this->rounds_played = $this->infer_rounds_played();
        }
        if (! $this->rounds_played) {
            return $keys;
        }

        $most = 0;
        foreach ($ids as $id) {
            $most = max($most, $this->rounds_played[$id] ?? 0);
        }
        if ($most === 0) {
            return $keys;
        }
        $short = 0;
        $full = 0;
        foreach ($ids as $id) {
            if (($this->rounds_played[$id] ?? 0) === $most) {
                $short += $keys[$id];
                $full++;
            }
        }
        foreach ($ids as $id) {
            $n = $this->rounds_played[$id] ?? 0;
            if ($n === 0) {
                $keys[$id] = (int) round($short / $full);
            } elseif ($n < $most) {
                $keys[$id] = (int) round($keys[$id] * $most / $n);
            }
        }

        return $keys;
    }

    public function solution($input)
    {
        $ids = array_keys($input);
        shuffle($ids);
        $player_count = count($ids);

        $solution = [];
        $short_spots = 0;
        $full_spots = 0;
        foreach ($this->group_sizes($player_count) as $size) {
            $short = $this->group_size === 4 && $size < 4;
            $solution[] = ['size' => $size, 'players' => [], 'cost' => 0, 'short' => $short];
            if ($short) {
                $short_spots += $size;
            } else {
                $full_spots += $size;
            }
        }
        // With 1 or 2 players the parent makes one group of 3 that isn't
        // full; only the players present take its spots.
        $short_spots = min($short_spots, $player_count);

        $role = [];   // id => 'must' | 'may' | 'not'
        $may_left = 0;
        $not_left = 0;
        if ($short_spots > 0) {
            $this->short_key = $this->short_keys($ids);
            if ($this->max_spread >= 2) {
                // Relaxed: only players already 2 ahead of the lowest are
                // kept out of short groups; everyone else is free and the
                // cost decides. Falls back to strict if that can't fit.
                $low = min($this->short_key);
                $not = array_filter($ids, fn ($id) => $this->short_key[$id] >= $low + $this->max_spread);
                if (count($not) <= $full_spots) {
                    foreach ($ids as $id) {
                        if (in_array($id, $not, true)) {
                            $role[$id] = 'not';
                            $not_left++;
                        } else {
                            $role[$id] = 'may';
                            $may_left++;
                        }
                    }
                }
            }
            if (! $role) {
                // Strict: everyone below the cut-off must play in a short group, the
                // players at the cut-off may, the rest may not.
                $sorted = array_values($this->short_key);
                sort($sorted);
                $cutoff = $sorted[$short_spots - 1];
                $must = [];
                $rest = [];
                foreach ($ids as $id) {
                    $k = $this->short_key[$id];
                    if ($k < $cutoff - 1e-9) {
                        $role[$id] = 'must';
                        $must[] = $id;
                    } else {
                        $role[$id] = $k <= $cutoff + 1e-9 ? 'may' : 'not';
                        $rest[] = $id;
                        $role[$id] === 'may' ? $may_left++ : $not_left++;
                    }
                }
                // Place the players who must take a short spot first, so the
                // spots are still free for them. Order within each part stays
                // random.
                $ids = array_merge($must, $rest);
            }
        }

        foreach ($ids as $id) {
            $r = $role[$id] ?? null;
            $allow_short = $r !== 'not';
            $allow_full = $r !== 'must';
            if ($r === 'may') {
                // Leave enough full spots for the players who can't go short,
                // and enough short spots get filled by the players at the cut-off.
                if ($full_spots - 1 < $not_left || $short_spots > $may_left - 1) {
                    $allow_full = false;
                }
                if ($short_spots === 0) {
                    $allow_short = false;
                }
            }

            $best_cost = 0;
            $best_cost_delta = 0;
            $best_group = null;

            foreach ($solution as $group_id => $group) {
                if (count($group['players']) >= $group['size']) {
                    continue;
                }
                if ($group['short'] ? ! $allow_short : ! $allow_full) {
                    continue;
                }

                $is_three_player_group = $this->three_player_cost && $group['short'];
                $current_cost = $this->cost_for_players(array_merge($group['players'], [$id]), $is_three_player_group);
                $current_cost_delta = $current_cost - $group['cost'];

                if ($best_group === null || $current_cost_delta <= $best_cost_delta) {
                    $best_group = $group_id;
                    $best_cost = $current_cost;
                    $best_cost_delta = $current_cost_delta;

                    if ($current_cost === 0) {
                        break;
                    }
                }
            }

            $solution[$best_group]['players'][] = $id;
            $solution[$best_group]['cost'] = $best_cost;

            if ($solution[$best_group]['short']) {
                $short_spots--;
            } else {
                $full_spots--;
            }
            if ($r === 'may') {
                $may_left--;
            } elseif ($r === 'not') {
                $not_left--;
            }
        }

        return $solution;
    }

    /** Whether two players can swap between a short and a full group without breaking the rule. */
    public function same_short_key($a, $b)
    {
        if ($this->max_spread >= 2) {
            // Relaxed: either may play in a short group as long as neither is 2 ahead.
            $low = $this->short_key ? min($this->short_key) : 0;

            return ($this->short_key[$a] ?? 0) < $low + $this->max_spread && ($this->short_key[$b] ?? 0) < $low + $this->max_spread;
        }

        return abs(($this->short_key[$a] ?? 0) - ($this->short_key[$b] ?? 0)) < 1e-9;
    }

    public function solve($input)
    {
        $result = parent::solve($input);
        if ($result['cost'] > 0 && $this->swap_passes > 0) {
            $result['solution'] = $this->improve($result['solution']);
            $result['cost'] = $this->cost($result['solution']);
        }
        if ($this->standings && $this->mix_passes > 0 && count($result['solution']) > 1) {
            $result['solution'] = $this->mix($result['solution']);
            $result['cost'] = $this->cost($result['solution']);
        }

        return $result;
    }

    /**
     * Swap pass on the best greedy solution: swap two players in different
     * groups when that lowers the two groups' total cost. A swap between a
     * short group and a full group is allowed only when both players have
     * the same number of short groups, so the 3-player rule still holds.
     * Only groups that have a cost are used as the starting side, so a
     * round that is already free of repeats costs nothing extra.
     */
    public function improve($solution)
    {
        $g = count($solution);
        for ($pass = 0; $pass < $this->swap_passes; $pass++) {
            $improved = false;
            for ($a = 0; $a < $g; $a++) {
                if ($solution[$a]['cost'] === 0) {
                    continue;
                }
                for ($b = 0; $b < $g; $b++) {
                    if ($b === $a) {
                        continue;
                    }
                    $mixed = $solution[$a]['short'] !== $solution[$b]['short'];
                    $three_a = $this->three_player_cost && $solution[$a]['short'];
                    $three_b = $this->three_player_cost && $solution[$b]['short'];
                    foreach ($solution[$a]['players'] as $i => $pa) {
                        foreach ($solution[$b]['players'] as $j => $pb) {
                            if ($mixed && ! $this->same_short_key($pa, $pb)) {
                                continue;
                            }
                            $new_a = $solution[$a]['players'];
                            $new_b = $solution[$b]['players'];
                            $new_a[$i] = $pb;
                            $new_b[$j] = $pa;
                            $cost_a = $this->cost_for_players($new_a, $three_a);
                            $cost_b = $this->cost_for_players($new_b, $three_b);
                            if ($cost_a + $cost_b < $solution[$a]['cost'] + $solution[$b]['cost']) {
                                $solution[$a]['players'] = $new_a;
                                $solution[$b]['players'] = $new_b;
                                $solution[$a]['cost'] = $cost_a;
                                $solution[$b]['cost'] = $cost_b;
                                $improved = true;
                                if ($cost_a === 0) {
                                    continue 3;
                                }
                                $pa = $pb;
                            }
                        }
                    }
                }
            }
            if (! $improved) {
                break;
            }
        }

        return $solution;
    }

    /**
     * Same result as BalancedGreedyPairing::cost_for_players(), using the
     * opponent counts tallied in the constructor.
     */
    public function cost_for_players($players, $three_player_group = false)
    {
        $cost = 0;

        if ($three_player_group) {
            foreach ($players as $id) {
                if (isset($this->three_player_group_counts[$id])) {
                    $cost += pow($this->three_player_group_counts[$id] * 2, 2);
                }
            }
        }

        $n = count($players);
        for ($i = 0; $i < $n; $i++) {
            $id = $players[$i];
            if (! isset($this->opponent_counts[$id])) {
                continue;
            }
            $counts = $this->opponent_counts[$id];

            // Repeat cost for pairs not counted yet (later in the group).
            $cost_was_added = false;
            for ($j = $i + 1; $j < $n; $j++) {
                if (isset($counts[$players[$j]])) {
                    $cost += $counts[$players[$j]] * $counts[$players[$j]];
                    $cost_was_added = true;
                }
            }

            // Spread term: once this player gets a repeat, every other past
            // meeting outside the group counts too.
            if ($cost_was_added) {
                $outside = $this->opponent_totals[$id];
                foreach ($players as $inner_id) {
                    if (isset($counts[$inner_id])) {
                        $outside -= $counts[$inner_id];
                    }
                }
                $cost += $outside;
            }
        }

        return $cost;
    }

    /**
     * Percentile of each player in the standings (ties share the average
     * rank). Players without a standing get the middle.
     */
    protected function strengths()
    {
        $scores = $this->standings;
        asort($scores);
        $n = count($scores);
        $strength = [];
        $ids = array_keys($scores);
        $vals = array_values($scores);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $vals[$j + 1] == $vals[$i]) {
                $j++;
            }
            $pct = $n > 1 ? (($i + $j) / 2) / ($n - 1) : 0.5;
            for ($k = $i; $k <= $j; $k++) {
                $strength[$ids[$k]] = $pct;
            }
            $i = $j + 1;
        }

        return $strength;
    }

    /**
     * Group pairs to try swaps between. Small rounds try every pair. Larger
     * rounds pair each group only with the $partners groups whose balance
     * sum is furthest from its own (a group of players whose schedules were
     * too hard with a group whose schedules were too easy), which keeps the
     * work linear in the number of groups.
     */
    protected function group_pairs($sx)
    {
        $g = count($sx);
        $pairs = [];
        if ($g - 1 <= $this->partners) {
            for ($a = 0; $a < $g - 1; $a++) {
                for ($b = $a + 1; $b < $g; $b++) {
                    $pairs[] = [$a, $b];
                }
            }

            return $pairs;
        }

        asort($sx);
        $order = array_keys($sx);
        $seen = [];
        for ($i = 0; $i < $g; $i++) {
            $a = $order[$i];
            // Furthest groups sit at the far end of the order from this one.
            $far = $i < $g / 2 ? range($g - 1, 0, -1) : range(0, $g - 1);
            $n = 0;
            foreach ($far as $k) {
                if ($n >= $this->partners) {
                    break;
                }
                $b = $order[$k];
                if ($b === $a) {
                    continue;
                }
                $n++;
                $key = $a < $b ? $a * $g + $b : $b * $g + $a;
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $pairs[] = [$a, $b];
                }
            }
        }

        return $pairs;
    }

    /**
     * Skill mix. Each player's strength is their percentile in $standings
     * (0 weakest, 1 strongest, ties share the average). A player's schedule
     * balance is
     *
     *   D = sum of past opponents' strengths - (number of past opponents) * target
     *
     * where target is the mean strength of everyone else, so a player who
     * has met mostly top players has D > 0 and should now meet weaker ones.
     * Past opponents come from $previously_matched, valued at their current
     * strength. This pass swaps players between groups to lower the sum of
     * D^2 after this round, taking a swap only if it doesn't raise the two
     * groups' repeat-opponent / 3-player cost and keeps the 3-player rule.
     */
    public function mix($solution)
    {
        $strength = $this->strengths();
        $total = 0.0;
        $count = 0;
        foreach ($solution as $group) {
            foreach ($group['players'] as $id) {
                $total += $strength[$id] ?? 0.5;
                $count++;
            }
        }

        // Per player: r = strength, base = past balance, t = target.
        $r = [];
        $base = [];
        $t = [];
        foreach ($solution as $group) {
            foreach ($group['players'] as $id) {
                $r[$id] = $strength[$id] ?? 0.5;
                $t[$id] = $count > 1 ? ($total - $r[$id]) / ($count - 1) : 0.5;
                $sum = 0.0;
                $n = 0;
                foreach ($this->opponent_counts[$id] ?? [] as $opp => $c) {
                    $sum += ($strength[$opp] ?? 0.5) * $c;
                    $n += $c;
                }
                $base[$id] = $sum - $n * $t[$id];
            }
        }

        // Per group: strength sum, size, and the sum and sum of squares of
        // its players' balances after this round, so a swap is scored in
        // constant time.
        $g = count($solution);
        $sum = [];
        $size = [];
        $x = [];
        $sx = [];
        $qx = [];
        $refresh = function ($gi) use (&$solution, &$sum, &$size, &$x, &$sx, &$qx, $r, $base, $t) {
            $s = 0.0;
            foreach ($solution[$gi]['players'] as $id) {
                $s += $r[$id];
            }
            $k = count($solution[$gi]['players']);
            $sum[$gi] = $s;
            $size[$gi] = $k;
            $sx[$gi] = 0.0;
            $qx[$gi] = 0.0;
            foreach ($solution[$gi]['players'] as $id) {
                $v = $base[$id] + ($s - $r[$id]) - ($k - 1) * $t[$id];
                $x[$id] = $v;
                $sx[$gi] += $v;
                $qx[$gi] += $v * $v;
            }
        };
        for ($gi = 0; $gi < $g; $gi++) {
            $refresh($gi);
        }

        for ($pass = 0; $pass < $this->mix_passes; $pass++) {
            $improved = false;
            foreach ($this->group_pairs($sx) as [$a, $b]) {
                $mixed = $solution[$a]['short'] !== $solution[$b]['short'];
                $ka = $size[$a];
                $kb = $size[$b];
                foreach ($solution[$a]['players'] as $i => $pa) {
                    foreach ($solution[$b]['players'] as $j => $pb) {
                        $delta = $r[$pb] - $r[$pa];
                        if ($delta == 0) {
                            continue;
                        }
                        if ($mixed && ! $this->same_short_key($pa, $pb)) {
                            continue;
                        }

                        // Sum of squared balances over both groups, before and after.
                        $xa = $x[$pa];
                        $xb = $x[$pb];
                        $old = $qx[$a] + $qx[$b];
                        $new = ($qx[$a] - $xa * $xa) + 2 * $delta * ($sx[$a] - $xa) + ($ka - 1) * $delta * $delta
                            + ($qx[$b] - $xb * $xb) - 2 * $delta * ($sx[$b] - $xb) + ($kb - 1) * $delta * $delta;
                        $ya = $base[$pa] + ($sum[$b] - $r[$pb]) - ($kb - 1) * $t[$pa];
                        $yb = $base[$pb] + ($sum[$a] - $r[$pa]) - ($ka - 1) * $t[$pb];
                        $new += $ya * $ya + $yb * $yb;
                        if ($new >= $old - 1e-9) {
                            continue;
                        }

                        // Never trade a repeat opponent or a 3-player cost for skill.
                        $new_a = $solution[$a]['players'];
                        $new_b = $solution[$b]['players'];
                        $new_a[$i] = $pb;
                        $new_b[$j] = $pa;
                        $cost_a = $this->cost_for_players($new_a, $this->three_player_cost && $solution[$a]['short']);
                        $cost_b = $this->cost_for_players($new_b, $this->three_player_cost && $solution[$b]['short']);
                        if ($cost_a + $cost_b > $solution[$a]['cost'] + $solution[$b]['cost']) {
                            continue;
                        }

                        $solution[$a]['players'] = $new_a;
                        $solution[$b]['players'] = $new_b;
                        $solution[$a]['cost'] = $cost_a;
                        $solution[$b]['cost'] = $cost_b;
                        $refresh($a);
                        $refresh($b);
                        $improved = true;
                        $pa = $pb;
                    }
                }

            }
            if (! $improved) {
                break;
            }
        }

        return $solution;
    }
}
