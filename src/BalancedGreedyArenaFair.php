<?php

namespace haugstrup\TournamentUtils;

require_once 'BalancedGreedyArena.php';

/**
 * BalancedGreedyArena, faster, spreading plays over every machine, and with
 * optional Label banks.
 *
 * Same constructor arguments, skip_list, cost function and return shape as
 * BalancedGreedyArena. The differences:
 *
 * - Speed: each (group, arena) cost and each player's total plays are
 *   computed once per build() and reused by every iteration, and the skip
 *   lists are hash lookups. On its own this picks the same arenas as
 *   BalancedGreedyArena.
 * - Every machine gets used: among arenas with the same cost for a group,
 *   the one played least so far in the event wins (ties stay random). Usage
 *   is summed from $arena_plays, so there is no new input.
 * - Optional Label banks (5th and 6th arguments): give each arena's labels
 *   and the director's label for each game of the round, and every group
 *   plays one game per label in that order (see build_label_banks()).
 *   Without them the class does plain arena assignment.
 *
 * solution(), cost_for_selection() and build() follow the parent's code line
 * by line, so comparing each with the parent's shows only these changes.
 */
class BalancedGreedyArenaFair extends BalancedGreedyArena
{
    /**
     * Optional, for Label banks: [arena_id => label] or
     * [arena_id => [label, ...]]. An arena counts for a slot label when it
     * carries it in any position; labels not named in $slot_labels (notes,
     * locations) are ignored.
     */
    public $arena_labels = [];

    /**
     * Optional, for Label banks: the director's label for each game of the
     * round, in order (for example ['NEW', 'MID', 'OLD']). When given, it
     * replaces $amount and the skip list isn't used.
     */
    public $slot_labels = [];

    private $cost_cache = [];

    private $play_totals = [];

    private $skip_set = [];

    // Plays per arena so far in the event (all players), for the tie-breaker.
    private $arena_usage = [];

    public function __construct(
        $groups,
        $available_arenas,
        $amount = 1,
        $arena_plays = [],
        $arena_labels = [],
        $slot_labels = []
    ) {
        parent::__construct($groups, $available_arenas, $amount, $arena_plays);
        $this->arena_labels = $arena_labels;
        $this->slot_labels = array_values($slot_labels);
    }

    public function solution($input)
    {
        $solution = [];

        // A group must not get the same arena twice in a round.
        $group_skiplist = [];

        // Plays handed out in this round's earlier game slots.
        $round_usage = [];

        for ($i = 0; $i < $this->amount; $i++) {
            // Shuffle the list of arenas and groups to get a fresh
            // starting point for each iteration
            $arenas = $this->shuffle($input['available_arenas']);

            // Least-played arenas first, so that among arenas with the same
            // cost the least-played one wins and every machine gets used.
            // The sort is stable, so equally played arenas stay in random order.
            usort($arenas, fn ($a, $b) => (($this->arena_usage[$a] ?? 0) + ($round_usage[$a] ?? 0))
                <=> (($this->arena_usage[$b] ?? 0) + ($round_usage[$b] ?? 0)));

            $group_keys = $this->shuffle(array_keys($input['groups']));

            // For each group find the lowest cost arena
            $subsolution = [
                'arenas' => [],
                'cost' => 0,
            ];
            foreach ($group_keys as $group_index) {
                // If there are no more arenas available, bail out early
                if (count($arenas) < 1) {
                    continue;
                }

                // If this entry is in the skip list, skip it
                if (isset($this->skip_set[$group_index.','.$i])) {
                    continue;
                }

                // Go through each of the available arenas and find the one
                // with the lowest cost.
                $best_cost = 0;
                $best_cost_delta = 0;
                $best_arena = null;
                $best_arena_index = null;
                foreach ($arenas as $arena_index => $arena) {

                    if (isset($group_skiplist[$group_index][$arena])) {
                        continue;
                    }

                    $current_cost = $this->cost_cache[$group_index][$arena]
                        ??= $this->cost_for_selection($input['groups'][$group_index], $arena);
                    $current_cost_delta = $current_cost - $subsolution['cost'];

                    // Strictly better only, so the least-played of the
                    // equal-cost arenas (the first one, after the sort) wins.
                    if ($best_arena === null || $current_cost_delta < $best_cost_delta) {
                        $best_arena = $arena;
                        $best_arena_index = $arena_index;
                        $best_cost = $current_cost;
                        $best_cost_delta = $current_cost_delta;

                        // If the current cost is zero, no need to look at more groups
                        // No other group can do better
                        if ($current_cost === 0) {
                            break;
                        }
                    }
                }

                if ($best_arena !== null) {
                    $group_skiplist[$group_index][$best_arena] = true;
                    $round_usage[$best_arena] = ($round_usage[$best_arena] ?? 0) + count($input['groups'][$group_index]);
                }

                $subsolution['arenas'][$group_index] = $best_arena;
                $subsolution['cost'] = $subsolution['cost'] + $best_cost;

                // Remove the chosen arena from the list of available arenas
                unset($arenas[$best_arena_index]);
            }
            $solution[] = $subsolution;
        }

        return $solution;
    }

    public function cost_for_selection($group, $arena)
    {
        $cost = 0;
        foreach ($group as $player_id) {
            if (isset($this->arena_plays[$player_id]) && isset($this->arena_plays[$player_id][$arena])) {
                $own = $this->arena_plays[$player_id][$arena];
                $cost = $cost + pow($own, 2);

                // Add additional cost for each previously played arena
                // that's been played more than once. This is to avoid
                // a player getting multiple repeat arenas before other
                // players get their first repeat. That is the player's
                // total plays on every other arena, computed once per build.
                $total = $this->play_totals[$player_id]
                    ??= array_sum(array_filter($this->arena_plays[$player_id], fn ($c) => $c > 0));
                $cost += $total - ($own > 0 ? $own : 0);
            }
        }

        return $cost;
    }

    public function build()
    {
        if ($this->slot_labels) {
            return $this->build_label_banks();
        }

        // The history does not change during a build, so each player's
        // total plays and each (group, arena) cost are computed once and
        // reused by every iteration.
        $this->cost_cache = [];
        $this->play_totals = [];
        $this->skip_set = array_flip($this->skip_list);
        $this->arena_usage = [];
        foreach ($this->arena_plays as $plays) {
            foreach ($plays as $arena => $count) {
                if ($count > 0) {
                    $this->arena_usage[$arena] = ($this->arena_usage[$arena] ?? 0) + $count;
                }
            }
        }

        $result = $this->solve([
            'groups' => $this->groups,
            'available_arenas' => $this->available_arenas,
        ]);
        $groups = [];

        // We need to return an array where the index is the group index
        // and the value is an array of selected arenas for that group
        foreach ($this->groups as $group_index => $current_group) {
            $groups[$group_index] = [];
            foreach ($result['solution'] as $subsolution) {
                if (! empty($subsolution['arenas'][$group_index])) {
                    $groups[$group_index][] = $subsolution['arenas'][$group_index];
                } else {
                    $groups[$group_index][] = null;
                }
            }
        }

        ksort($groups);

        return ['cost' => $result['cost'], 'groups' => $groups];
    }

    /**
     * Label banks: every group plays one game per slot label, in the
     * director's order, so in each game all groups are on the label the
     * director picked for it, and every player gets the same games per
     * label.
     *
     * Within a slot, arenas come from this class's plain assignment over that
     * label's machines, with the round's earlier slots added to the history
     * so a group doesn't repeat a machine across slots.
     *
     * When a label has fewer machines than groups, groups share machines in
     * fixed lanes: the group at position i (in one random order kept for the
     * whole round) is in lane i mod k for every label with k machines. Groups
     * that share a machine in one game share one in the next game too and
     * move through the bank one behind the other, instead of queueing again
     * at every game. Each lane's machine is picked for all its players
     * together.
     *
     * Returns ['cost' => int, 'groups' => [group_index => [arena per game]],
     * 'labels' => [group_index => [label per game]]]. An arena is null only
     * when the slot's label has no free machine.
     */
    public function build_label_banks()
    {
        $slot_count = count($this->slot_labels);

        $by_label = [];
        foreach (array_unique($this->slot_labels) as $label) {
            $by_label[$label] = [];
        }
        foreach ($this->available_arenas as $arena) {
            foreach ($this->labels_of($arena) as $label) {
                if (isset($by_label[$label])) {
                    $by_label[$label][] = $arena;
                }
            }
        }

        $keys = array_keys($this->groups);
        $order = $keys;
        shuffle($order);
        $position = array_flip($order);

        $arenas = [];
        $labels = [];
        foreach ($keys as $group_index) {
            $arenas[$group_index] = array_fill(0, $slot_count, null);
            $labels[$group_index] = $this->slot_labels;
        }

        $plays = $this->arena_plays;
        $cost = 0;
        foreach ($this->slot_labels as $slot => $label) {
            $groups = $this->groups;
            $machines = $by_label[$label] ?? [];
            if (! $machines || ! $groups) {
                continue;
            }

            $k = count($machines);
            $lane_of = [];
            if ($k >= count($groups)) {
                // A machine for every group.
                $units = $groups;
                foreach ($keys as $group_index) {
                    $lane_of[$group_index] = $group_index;
                }
            } else {
                $units = [];
                foreach ($keys as $group_index) {
                    $lane = $position[$group_index] % $k;
                    $lane_of[$group_index] = $lane;
                    foreach ($groups[$group_index] as $player_id) {
                        $units[$lane][] = $player_id;
                    }
                }
            }

            $step = new self($units, $machines, 1, $plays);
            $step->iterations = $this->iterations;
            $result = $step->build();
            $cost += $result['cost'];
            foreach ($keys as $group_index) {
                $arenas[$group_index][$slot] = $result['groups'][$lane_of[$group_index]][0] ?? null;
            }

            // Later slots see this slot's games in the history.
            foreach ($groups as $group_index => $players) {
                $arena = $arenas[$group_index][$slot];
                if ($arena === null) {
                    continue;
                }
                foreach ($players as $player_id) {
                    $plays[$player_id][$arena] = ($plays[$player_id][$arena] ?? 0) + 1;
                }
            }
        }

        ksort($arenas);
        ksort($labels);

        return ['cost' => $cost, 'groups' => $arenas, 'labels' => $labels];
    }

    /** All labels of an arena, trimmed, without duplicates. */
    public function labels_of($arena)
    {
        $labels = $this->arena_labels[$arena] ?? [];
        $labels = is_array($labels) ? $labels : [$labels];

        return array_values(array_unique(array_map(fn ($l) => trim((string) $l), $labels)));
    }
}
