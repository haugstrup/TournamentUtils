<?php

namespace haugstrup\TournamentUtils;

require_once 'BalancedGreedyPairing.php';
require_once 'LabelPlanner.php';

/**
 * Pairing that keeps the IFPA grouping rule, in one call. In single-game
 * rounds it plans which grouping each player plays (LabelPlanner), pairs
 * each grouping's players with the usual pairing class, and returns all the
 * groups in one list, with each group's grouping. In rounds of several
 * games every group plays the same groupings (LabelPlannedArena picks
 * them), so it pairs the whole list with the usual pairing class.
 *
 * The first four constructor arguments are BalancedGreedyPairing's. The
 * rest are optional: each player's plays per arena, each arena's labels,
 * the arenas available this round, the grouping labels the director names,
 * each grouping's share (see LabelPlanner) and the number of games per
 * round (default 1). Without grouping labels, with a group size other than
 * 4, or with more than one game per round, it pairs the whole list with the
 * usual pairing class, exactly as that class would.
 *
 * build() returns ['cost' => int, 'groups' => [[player, ...], ...],
 * 'labels' => [group index => grouping label]]. 'labels' is empty when no
 * grouping was planned. Groups come grouping by grouping, in the order the
 * planner returns them; within a grouping, in the pairing class's order
 * (3-player groups last). Pass 'labels' to LabelPlannedArena with the same
 * groups to give each group a machine from its grouping.
 *
 *   $pairing = new LabelPlannedPairing($list, $previously_matched, 4,
 *       $three_player_group_counts, $arena_plays, $arena_labels,
 *       $available_arenas, $grouping_labels, $grouping_weights, $games_per_round);
 *   $result = $pairing->build();   // ['cost', 'groups', 'labels']
 */
class LabelPlannedPairing
{
    /** The class that pairs each grouping's players. */
    public $pairing_class = BalancedGreedyPairing::class;

    public $list = [];

    public $previously_matched = [];

    public $group_size = 2;

    public $three_player_group_counts = [];

    public $arena_plays = [];

    public $arena_labels = [];

    public $available_arenas = [];

    public $grouping_labels = [];

    public $grouping_weights = [];

    public $games_per_round = 1;

    /** Pick each grouping's 3-player group players field-wide (see split()). */
    public $balance_three_player_groups = true;

    public function __construct(
        $list,
        $previously_matched = [],
        $group_size = 2,
        $three_player_group_counts = [],
        $arena_plays = [],
        $arena_labels = [],
        $available_arenas = [],
        $grouping_labels = [],
        $grouping_weights = [],
        $games_per_round = 1
    ) {
        $this->list = $list;
        $this->previously_matched = $previously_matched;
        $this->group_size = $group_size;
        $this->three_player_group_counts = $three_player_group_counts;
        $this->arena_plays = $arena_plays;
        $this->arena_labels = $arena_labels;
        $this->available_arenas = $available_arenas;
        $this->grouping_labels = $grouping_labels;
        $this->grouping_weights = $grouping_weights;
        $this->games_per_round = $games_per_round;
    }

    public function build()
    {
        $buckets = [];
        if ($this->grouping_labels && (int) $this->group_size === 4 && (int) $this->games_per_round === 1) {
            $planner = new LabelPlanner(array_keys($this->list), $this->arena_plays, $this->arena_labels,
                $this->available_arenas, $this->grouping_labels, $this->previously_matched,
                $this->three_player_group_counts, $this->grouping_weights);
            $buckets = $planner->plan();
        }
        if (! $buckets) {
            $result = $this->pair($this->list);

            return ['cost' => $result['cost'], 'groups' => $result['groups'], 'labels' => []];
        }

        $cost = 0;
        $groups = [];
        $labels = [];
        foreach ($buckets as $label => $players) {
            foreach ($this->split($players) as [$ps, $size]) {
                $sub = [];
                foreach ($ps as $p) {
                    $sub[$p] = $this->list[$p];
                }
                $result = $this->pair($sub, $size);
                $cost += $result['cost'];
                foreach ($result['groups'] as $group) {
                    $labels[count($groups)] = (string) $label;
                    $groups[] = $group;
                }
            }
        }

        return ['cost' => $cost, 'groups' => $groups, 'labels' => $labels];
    }

    /**
     * A grouping's players as [[players, group size], ...]. When its count
     * needs 3-player groups, the players with the fewest 3-player groups
     * per game played (ties drawn at random) are paired separately (3, 6
     * or 9 players, which the pairing class splits into groups of 3) and
     * the rest in groups of 4, so who plays short is decided field-wide by
     * the same measure in every grouping, not by each pairing call.
     */
    protected function split(array $players): array
    {
        $short = 3 * LabelPlanner::shortGroups(count($players));
        if ($short === 0 || $short >= count($players) || ! $this->balance_three_player_groups) {
            return [[$players, $this->group_size]];
        }
        $rate = [];
        foreach ($players as $p) {
            $games = array_sum($this->arena_plays[$p] ?? []);
            $rate[$p] = round(($this->three_player_group_counts[$p] ?? 0) / max(1, $games), 9);
        }
        $order = $players;
        shuffle($order);
        usort($order, fn ($a, $b) => $rate[$a] <=> $rate[$b]);
        $cut = $rate[$order[$short - 1]];
        // Everyone below the cut plays short; among the players at the cut,
        // take those who have met the chosen ones least, so 3-player groups
        // don't keep repeating opponents.
        $chosen = array_values(array_filter($order, fn ($p) => $rate[$p] < $cut));
        $pool = array_values(array_filter($order, fn ($p) => $rate[$p] == $cut));
        $met = function ($p) use (&$chosen) {
            $n = 0;
            $seen = array_count_values(array_map('strval', $this->previously_matched[$p] ?? []));
            foreach ($chosen as $q) {
                $n += $seen[(string) $q] ?? 0;
            }

            return $n;
        };
        while (count($chosen) < $short) {
            $best = null;
            foreach ($pool as $i => $p) {
                if ($best === null || $met($p) < $met($pool[$best])) {
                    $best = $i;
                }
            }
            $chosen[] = $pool[$best];
            array_splice($pool, $best, 1);
        }
        $players = array_merge($chosen, array_values(array_diff($order, $chosen)));

        // 3, 6 or 9 players: the pairing class splits them into groups of 3.
        return [[array_slice($players, $short), $this->group_size], [array_slice($players, 0, $short), $this->group_size]];
    }

    protected function pair(array $list, ?int $size = null): array
    {
        $class = $this->pairing_class;

        return (new $class($list, $this->previously_matched, $size ?? $this->group_size, $this->three_player_group_counts))->build();
    }
}
