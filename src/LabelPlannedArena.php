<?php

namespace haugstrup\TournamentUtils;

require_once 'BalancedArena.php';
require_once 'LabelPlanner.php';

/**
 * Arena assignment for rounds paired by LabelPlannedPairing, in one call.
 * In single-game rounds each group gets a machine from its planned grouping
 * only, chosen by the usual arena class among that grouping's available
 * machines. In rounds of several games ($amount above 1) every group plays
 * the same groupings, chosen for the round from the players' counts and
 * the shares (see LabelPlanner::roundSlots), and gets a machine of the
 * right grouping for each game.
 *
 * The first four constructor arguments are BalancedArena's. The rest are
 * optional: each arena's labels, the grouping labels the director names,
 * each group's grouping ('labels' from LabelPlannedPairing) and each
 * grouping's share. A machine belongs to the first of its labels that is a
 * grouping label, as in LabelPlanner. Without grouping labels it runs the
 * usual arena class on all groups and machines, exactly as that class
 * would.
 *
 * A game that waited for a machine: call it later with just that group,
 * the free machines, the arena history, the labels and the grouping labels,
 * and no group labels. The class works out the group's grouping from its
 * players' counts, which haven't changed since the round was planned (one
 * game per round), so nothing new has to be stored on the game: the
 * groupings every player in the group is furthest behind on, and among
 * them one with a free machine. If none of those has a free machine, the
 * group keeps waiting (null).
 *
 * build() returns ['cost' => int, 'groups' => [group index => [arena, ...]]],
 * the arena class's shape. In single-game rounds a group gets null when its
 * grouping has no free machine; the director then assigns it one later,
 * from that grouping. In rounds of several games it also returns
 * 'labels' => [group index => [grouping of game 1, of game 2, ...]]: every
 * group has the same groupings, in the round's order or, when a grouping
 * is short of machines, a rotation of it, so groups don't all queue for
 * the same few machines in the same game. Groups share a machine only when
 * there are still too few, as Label banks does, and a game is null only
 * when its grouping has no free machine at all. Group labels are not used
 * then.
 *
 *   $arenas = new LabelPlannedArena($result['groups'], $available_arenas, 1,
 *       $arena_plays, $arena_labels, $grouping_labels, $result['labels']);
 *   $assigned = $arenas->build();
 */
class LabelPlannedArena
{
    /** The class that chooses machines within each grouping. */
    public $arena_class = BalancedArena::class;

    public $groups = [];

    public $available_arenas = [];

    public $amount = 1;

    public $arena_plays = [];

    public $arena_labels = [];

    public $grouping_labels = [];

    public $group_labels = [];

    public $grouping_weights = [];

    /**
     * Rounds of several games: let groups play the round's games in
     * different orders when a grouping is short of machines.
     */
    public $stagger = true;

    public function __construct(
        $groups,
        $available_arenas,
        $amount = 1,
        $arena_plays = [],
        $arena_labels = [],
        $grouping_labels = [],
        $group_labels = [],
        $grouping_weights = []
    ) {
        $this->groups = $groups;
        $this->available_arenas = $available_arenas;
        $this->amount = $amount;
        $this->arena_plays = $arena_plays;
        $this->arena_labels = $arena_labels;
        $this->grouping_labels = $grouping_labels;
        $this->group_labels = $group_labels;
        $this->grouping_weights = $grouping_weights;
    }

    public function build()
    {
        if (! $this->grouping_labels) {
            return $this->assign($this->groups, $this->available_arenas);
        }

        // Same rule as the planner for which grouping a machine belongs to.
        $planner = new LabelPlanner([], [], $this->arena_labels, [], $this->grouping_labels, [], [], $this->grouping_weights);
        if ((int) $this->amount > 1) {
            return $this->buildSeveralGames($planner);
        }
        if (! $this->group_labels) {
            $this->group_labels = $this->inferLabels($planner);
        }

        $cost = 0;
        $out = [];
        $byLabel = [];
        foreach ($this->groups as $gi => $group) {
            $byLabel[(string) ($this->group_labels[$gi] ?? '')][$gi] = $group;
        }
        foreach ($byLabel as $label => $groups) {
            $machines = $label === ''
                ? []
                : array_values(array_filter($this->available_arenas, fn ($a) => $planner->groupingOf($a) === $label));
            if (! $machines) {
                foreach ($groups as $gi => $_) {
                    $out[$gi] = array_fill(0, $this->amount, null);
                }

                continue;
            }
            $result = $this->assign($groups, $machines);
            $cost += $result['cost'];
            foreach ($groups as $gi => $_) {
                $out[$gi] = $result['groups'][$gi] ?? array_fill(0, $this->amount, null);
            }
        }
        ksort($out);

        return ['cost' => $cost, 'groups' => $out];
    }

    /**
     * Each group's grouping, worked out from its players: the groupings
     * every player is furthest behind on (fewest levels behind in total, if
     * they don't share one), preferring one with the most free machines.
     * '' when no grouping has a free machine.
     */
    protected function inferLabels(LabelPlanner $planner): array
    {
        $all = [];
        foreach ($this->arena_labels as $a => $_) {
            $l = $planner->groupingOf($a);
            if ($l !== null) {
                $all[$l] = true;
            }
        }
        $all = array_keys($all);
        sort($all);
        $free = array_fill_keys($all, 0);
        foreach ($this->available_arenas as $a) {
            $l = $planner->groupingOf($a);
            if ($l !== null) {
                $free[$l]++;
            }
        }

        $out = [];
        foreach ($this->groups as $gi => $group) {
            $planner->players = array_values($group);
            $planner->arena_plays = $this->arena_plays;
            $behind = array_fill_keys($all, 0);
            foreach ($planner->labelCounts($all) as $c) {
                foreach ($planner->levels($c) as $l => $level) {
                    $behind[$l] += $level;
                }
            }
            $best = min($behind);
            $choice = '';
            foreach ($all as $l) {
                if ($behind[$l] === $best && $free[$l] > 0 && ($choice === '' || $free[$l] > $free[$choice])) {
                    $choice = $l;
                }
            }
            $out[$gi] = $choice;
        }

        return $out;
    }

    /**
     * A round of several games: every group plays the same groupings
     * (LabelPlanner::roundSlots), so every group's round is about as long.
     * When a grouping has fewer free machines than the groups that would
     * play it in the same game, groups get the same games in a different
     * order (rotations of the round's order) so that each game spreads them
     * over the groupings' machines instead of queueing them; with $stagger
     * false, or with enough machines, every group plays the same order.
     * Each game's machines are then picked by the arena class among that
     * grouping's free machines, avoiding a machine the group already has
     * this round. Groups still short of a machine share one in that game,
     * least-shared first, as Label banks does; a game is null only when its
     * grouping has no free machine at all.
     */
    protected function buildSeveralGames(LabelPlanner $planner): array
    {
        $amount = (int) $this->amount;
        $players = [];
        foreach ($this->groups as $group) {
            foreach ($group as $p) {
                $players[] = $p;
            }
        }
        $planner->players = $players;
        $planner->arena_plays = $this->arena_plays;
        $planner->available_arenas = array_values($this->available_arenas);
        $slots = $planner->roundSlots($amount);
        $cap = $planner->capacity();

        // Each group's order: the round's order or one of its rotations,
        // chosen group by group to keep each game's demand on each grouping
        // within its free machines.
        $orders = [];
        foreach (range(0, $this->stagger ? $amount - 1 : 0) as $r) {
            $o = array_merge(array_slice($slots, $r), array_slice($slots, 0, $r));
            $orders[implode("\0", $o)] = $o;
        }
        $orders = array_values($orders);
        $demand = [];
        $labels = [];
        foreach ($this->groups as $gi => $_) {
            $best = null;
            $bestKey = null;
            foreach ($orders as $r => $o) {
                $over = 0;
                foreach ($o as $k => $l) {
                    $over += max(0, ($demand[$k][$l] ?? 0) + 1 - ($cap[$l] ?? 0));
                }
                if ($bestKey === null || [$over, $r] < $bestKey) {
                    $best = $o;
                    $bestKey = [$over, $r];
                }
            }
            foreach ($best as $k => $l) {
                $demand[$k][$l] = ($demand[$k][$l] ?? 0) + 1;
            }
            $labels[$gi] = $best;
        }

        $machines = [];
        foreach (array_unique($slots) as $l) {
            $machines[$l] = array_values(array_filter($this->available_arenas, fn ($a) => $planner->groupingOf($a) === $l));
        }
        $out = array_fill_keys(array_keys($this->groups), array_fill(0, $amount, null));
        for ($k = 0; $k < $amount; $k++) {
            $byLabel = [];
            foreach ($this->groups as $gi => $group) {
                $byLabel[$labels[$gi][$k]][$gi] = $group;
            }
            foreach ($byLabel as $l => $groups) {
                if (! $machines[$l]) {
                    continue;
                }
                // This round's earlier games count as plays, heavily, so a
                // group gets a different machine for each game where it can.
                $plays = $this->arena_plays;
                foreach ($groups as $gi => $group) {
                    foreach ($out[$gi] as $a) {
                        if ($a !== null) {
                            foreach ($group as $p) {
                                $plays[$p][$a] = ($plays[$p][$a] ?? 0) + 10;
                            }
                        }
                    }
                }
                $class = $this->arena_class;
                $arena = new $class($groups, $machines[$l], 1, $plays);
                // A random-search class gets a share of its usual search for
                // this game's share of the groups, so the round costs about
                // what one call per game for all groups would.
                if (property_exists($arena, 'iterations') && count($groups) < count($this->groups)) {
                    $arena->iterations = max(100, (int) ceil($arena->iterations * count($groups) / count($this->groups)));
                }
                $result = $arena->build();
                $load = [];
                foreach ($groups as $gi => $_) {
                    $a = $result['groups'][$gi][0] ?? null;
                    if ($a !== null && in_array($a, $out[$gi], true)) {
                        $a = null;
                    }
                    $out[$gi][$k] = $a;
                    if ($a !== null) {
                        $load[$a] = ($load[$a] ?? 0) + 1;
                    }
                }
                // Groups left without a machine share one in this game.
                foreach ($groups as $gi => $_) {
                    if ($out[$gi][$k] !== null) {
                        continue;
                    }
                    $best = null;
                    $bestKey = null;
                    foreach ($machines[$l] as $a) {
                        $key = [in_array($a, $out[$gi], true) ? 1 : 0, $load[$a] ?? 0];
                        if ($bestKey === null || $key < $bestKey) {
                            $best = $a;
                            $bestKey = $key;
                        }
                    }
                    $out[$gi][$k] = $best;
                    $load[$best] = ($load[$best] ?? 0) + 1;
                }
            }
        }

        // Cost as the arena classes count it: squared earlier plays.
        $cost = 0;
        foreach ($this->groups as $gi => $group) {
            foreach ($group as $p) {
                foreach ($out[$gi] as $a) {
                    if ($a !== null && isset($this->arena_plays[$p][$a])) {
                        $cost += $this->arena_plays[$p][$a] ** 2;
                    }
                }
            }
        }

        return ['cost' => $cost, 'groups' => $out, 'labels' => $labels];
    }

    protected function assign(array $groups, array $machines, ?int $amount = null): array
    {
        $class = $this->arena_class;

        return (new $class($groups, $machines, $amount ?? $this->amount, $this->arena_plays))->build();
    }
}
