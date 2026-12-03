<?php

namespace haugstrup\TournamentUtils;

/**
 * Plans which arena label (machine grouping) each player plays in a
 * single-game round, so that over the event every player plays the same
 * number of games on each grouping label (the IFPA grouping rule), while
 * different groups play different labels in the same round and every
 * label's machines stay in use.
 *
 * It runs before pairing. The caller then pairs each label's players with
 * the usual pairing class (one call per label, with the full opponent
 * history) and assigns machines within the label with the usual arena
 * class, given only that label's free machines.
 *
 * The rule it keeps: a player may only play a label they are furthest
 * behind on (their "needs"). With equal shares (the default) that is the
 * label they have played least, so after every round each player's label
 * counts are within 1 of each other, and once a player's games are a
 * multiple of the number of labels their counts are exactly equal. If an
 * event stops early, nobody is more than one game off.
 *
 * Unequal shares: the IFPA rule asks that every player gets the same mix,
 * not that the labels are played equally. $grouping_weights gives each
 * label a share in whole numbers, for example ['New' => 1, 'Old' => 2] for
 * one New game per two Old games. A player's target for a label after t+1
 * games is ceil(weight * (t + 1) / total weight), and they may only play
 * the labels furthest below their target. While the plan keeps that rule,
 * no player goes above a target, so once a player's games are a multiple of
 * the total weight (3 here) their counts are exactly in the ratio.
 *
 * Grouping labels: machines carry labels for many reasons (notes such as
 * "EB Off", locations such as "Row 2", several labels on one machine such as
 * "R1 Old, Old, R1"), so the planner only counts the labels the caller names
 * in $grouping_labels. A machine belongs to the first of its own labels that
 * is a grouping label; a machine with none is not used in a planned round.
 * With no grouping labels, plan() returns [] and the caller generates the
 * round as it does today.
 *
 * Other inputs are ones the pairing and arena classes already take: each
 * player's plays per arena (for label counts), the arena labels, the
 * machines available this round and, optionally, the opponent history and
 * each player's 3-player group count. No outside ratings.
 *
 * Groups of 4 (with 3-player groups when the count needs them) only.
 *
 * Rounds of several games: roundSlots() picks one list of groupings for the
 * round, the same for every group, instead of a plan per player.
 *
 *   $planner = new LabelPlanner($players, $arena_plays, $arena_labels,
 *       $available_arenas, $grouping_labels, $previously_matched,
 *       $three_player_group_counts, $grouping_weights);
 *   $buckets = $planner->plan();   // [label => [player ids]], or [] without grouping labels
 */
class LabelPlanner
{
    // Penalties, in "players off target squared" units.
    public const EXTRA_SHORT_GROUP = 400;     // a 3-player group beyond the round's minimum

    public const GROUP_WITHOUT_MACHINE = 2000; // a group that has to wait for a machine

    public const BAD_NEXT_ROUND = 1000;       // next round would force an unplayable bucket size

    public const RELAXED_PLAYER = 5000;       // a player sent to a label they don't need

    public const SHORT_SPOT_MISS = 30;        // a 3-player group spot that can't go to a player with the fewest

    public $players = [];

    public $arena_plays = [];

    /** [arena_id => label] or [arena_id => [label, ...]], as MPE stores them. */
    public $arena_labels = [];

    public $available_arenas = [];

    /** The labels the director names as machine groupings, for example ['New', 'Mid', 'Old']. */
    public $grouping_labels = [];

    /**
     * Optional share of each grouping label, in whole numbers ([label =>
     * weight], for example ['New' => 1, 'Old' => 2]). Labels not listed
     * weigh 1, so the default is equal shares.
     */
    public $grouping_weights = [];

    // Optional: opponent history as the pairing classes take it
    // ([player => [opponent, opponent, ...]], one entry per game). When
    // given, players with the same label needs are swapped between labels
    // so each label's players have met each other as little as possible,
    // which leaves the pairing class more fresh opponents to choose from.
    public $previously_matched = [];

    // Local search passes for that mixing step.
    public $mix_passes = 8;

    // Optional: each player's 3-player groups so far, as the pairing classes
    // take them ([player => count]). When given, players with the same label
    // needs are swapped between labels so that each label's short spots can
    // go to players with the fewest 3-player groups per game played, field
    // wide, as they would without labels. Without it, labels are planned
    // without regard to who has played short.
    public $three_player_groups = [];

    // Filled by plan(): [player => 0, 1 or 2], below, at or above the level
    // of 3-player groups per game that this round's short spots reach.
    protected $shortClass = [];

    // Filled by plan(), for reporting.
    public $relaxed = 0;

    /**
     * Small fields, up to 3 rounds left in a cycle: pick this round's plan by
     * the total score of the rest of the cycle (extra 3-player groups,
     * groups without a machine), not only by whether the rest of the cycle
     * can be planned. Without it, the last round of a cycle can be left
     * with bucket sizes that need several extra 3-player groups, and the
     * same players tend to land in them every cycle.
     */
    public $cycle_cost = true;

    public $label_counts = [];

    protected $rankMemo = [];

    public function __construct(
        $players,
        $arena_plays,
        $arena_labels,
        $available_arenas,
        $grouping_labels = [],
        $previously_matched = [],
        $three_player_groups = [],
        $grouping_weights = []
    ) {
        $this->players = array_values($players);
        $this->arena_plays = $arena_plays;
        $this->arena_labels = $arena_labels;
        $this->available_arenas = array_values($available_arenas);
        $this->grouping_labels = array_values(array_unique(array_map(fn ($l) => trim((string) $l), $grouping_labels)));
        $this->previously_matched = $previously_matched;
        $this->three_player_groups = $three_player_groups;
        foreach ($grouping_weights as $l => $w) {
            $this->grouping_weights[trim((string) $l)] = max(1, (int) round($w));
        }
    }

    /**
     * How far each label is from the player's most-needed label: 0 for the
     * labels they may play (furthest below target), 1 for one game less
     * needed, and so on. With equal weights this is count - min(counts).
     *
     * @param  array  $c  [label => games so far], over the event's labels
     */
    public function levels(array $c): array
    {
        $t = array_sum($c);
        $W = 0;
        foreach ($c as $l => $_) {
            $W += $this->grouping_weights[$l] ?? 1;
        }
        $d = [];
        foreach ($c as $l => $n) {
            $w = $this->grouping_weights[$l] ?? 1;
            $d[$l] = intdiv($w * ($t + 1) + $W - 1, $W) - $n;
        }
        $max = max($d);
        foreach ($d as $l => $x) {
            $d[$l] = $max - $x;
        }

        return $d;
    }

    /** Machines available this round per grouping label. */
    public function capacity(): array
    {
        $cap = [];
        foreach ($this->available_arenas as $a) {
            $l = $this->groupingOf($a);
            if ($l !== null) {
                $cap[$l] = ($cap[$l] ?? 0) + 1;
            }
        }
        ksort($cap);

        return $cap;
    }

    /**
     * The grouping label a machine belongs to: the first of its labels, in
     * its own order, that is a grouping label. null if it carries none.
     */
    public function groupingOf($arena)
    {
        $ls = $this->arena_labels[$arena] ?? [];
        foreach (is_array($ls) ? $ls : [$ls] as $l) {
            $l = trim((string) $l);
            if (in_array($l, $this->grouping_labels, true)) {
                return $l;
            }
        }

        return null;
    }

    /** Each player's games per label so far (labels of the whole event). */
    public function labelCounts(array $labels): array
    {
        $counts = [];
        foreach ($this->players as $p) {
            $c = array_fill_keys($labels, 0);
            foreach ($this->arena_plays[$p] ?? [] as $arena => $n) {
                $l = $this->groupingOf($arena);
                if ($l !== null && isset($c[$l]) && $n > 0) {
                    $c[$l] += $n;
                }
            }
            $counts[$p] = $c;
        }

        return $counts;
    }

    /**
     * The groupings for a round of several games, one per game in playing
     * order, the same for every group (for example ['New', 'Old', 'New']).
     * Every player in the round plays the same mix, so no group spends the
     * round on long games while another plays short ones.
     *
     * The mix is the one that brings the players in this round closest to
     * their shares after the round (least squared distance, summed over
     * players), using only groupings with a free machine when there are
     * any. Players who have played every round so far all have the same
     * counts, so their counts stay exactly the same as each other's, and are
     * in the shares whenever their games are a multiple of the total weight.
     * A player who missed a round stays off by what they missed. After a
     * round without some grouping (none of its machines free), the field
     * catches up over the next rounds, at most one game more of a grouping
     * per round than its usual share, rather than in one round of only that
     * grouping. Ties go to the mix whose busiest grouping has the most free
     * machines per game, then to groupings earlier in the director's order.
     * The games of each grouping are spread through the round (New, Old, New
     * rather than New, New, Old).
     *
     * @return array [label, ...] with $games entries, or [] without grouping labels
     */
    public function roundSlots(int $games): array
    {
        $labels = $this->grouping_labels;
        if (! $labels || $games < 1) {
            return [];
        }
        $cap = $this->capacity();
        $usable = array_values(array_filter($labels, fn ($l) => ($cap[$l] ?? 0) > 0)) ?: $labels;
        $W = 0;
        foreach ($labels as $l) {
            $W += $this->grouping_weights[$l] ?? 1;
        }
        $counts = $this->labelCounts($labels);

        // Catching up is spread over rounds: a grouping gets at most one
        // game more than its usual share of the round (floor of weight x
        // games / total weight, plus 1), unless no mix fits that.
        $limit = [];
        foreach ($labels as $l) {
            $limit[$l] = intdiv(($this->grouping_weights[$l] ?? 1) * $games, $W) + 1;
        }
        $options = array_values(array_filter($this->compositions($games, count($usable)), function ($parts) use ($usable, $limit) {
            foreach ($usable as $i => $l) {
                if ($parts[$i] > $limit[$l]) {
                    return false;
                }
            }

            return true;
        })) ?: $this->compositions($games, count($usable));

        $best = null;
        $bestKey = null;
        foreach ($options as $parts) {
            $m = array_fill_keys($labels, 0);
            foreach ($usable as $i => $l) {
                $m[$l] = $parts[$i];
            }
            $dist = 0.0;
            foreach ($counts as $c) {
                $t = array_sum($c) + $games;
                foreach ($labels as $l) {
                    $x = $c[$l] + $m[$l] - ($this->grouping_weights[$l] ?? 1) * $t / $W;
                    $dist += $x * $x;
                }
            }
            $room = INF;
            foreach ($labels as $l) {
                if ($m[$l] > 0) {
                    $room = min($room, ($cap[$l] ?? 0) / $m[$l]);
                }
            }
            // Smaller is better: distance, then less room, then later groupings.
            $key = [round($dist, 6), -$room, array_map(fn ($l) => -$m[$l], $labels)];
            if ($bestKey === null || $key < $bestKey) {
                $best = $m;
                $bestKey = $key;
            }
        }

        // Spread each grouping's games through the round.
        $slots = [];
        foreach ($labels as $order => $l) {
            for ($j = 0; $j < $best[$l]; $j++) {
                $slots[] = [($j + 0.5) / $best[$l], $order, $l];
            }
        }
        sort($slots);

        return array_map(fn ($s) => $s[2], $slots);
    }

    /** Every way to split $n into $k parts of 0 or more, in a fixed order. */
    protected function compositions(int $n, int $k): array
    {
        if ($k === 1) {
            return [[$n]];
        }
        $out = [];
        for ($first = $n; $first >= 0; $first--) {
            foreach ($this->compositions($n - $first, $k - 1) as $rest) {
                $out[] = array_merge([$first], $rest);
            }
        }

        return $out;
    }

    /** @return array [label => [player ids]], or [] when no grouping labels are given */
    public function plan(): array
    {
        if (! $this->grouping_labels) {
            return [];
        }
        $cap = $this->capacity();
        $labels = array_keys($cap);
        $n = count($this->players);
        if ($n === 0) {
            return [];
        }
        if (count($labels) <= 1 || $n < 2 * 3) {
            // One label, or too few players to split: everyone together.
            return [$labels[0] ?? '' => $this->players];
        }

        // Labels of the whole event (so a label with no free machine this
        // round still counts as a need, and its players wait for it).
        $all = [];
        foreach ($this->arena_labels as $a => $_) {
            $l = $this->groupingOf($a);
            if ($l !== null) {
                $all[$l] = true;
            }
        }
        $allLabels = array_keys($all);
        sort($allLabels);
        $counts = $this->labelCounts($allLabels);
        $this->label_counts = $counts;
        $this->rankMemo = [];

        // Tier 0: the player's most-needed labels. Tier 1 adds the next level, and
        // tier 2 is every label: used only if tier 0 can't be grouped.
        foreach ([0, 1, 2] as $tier) {
            $allowed = $this->allowedMasks($counts, $labels, $tier);
            $result = $this->solve($labels, $cap, $allowed, $counts, $tier);
            if ($result !== null) {
                return $result;
            }
        }

        return [$labels[0] => $this->players];
    }

    /** Allowed label mask per player: labels within $tier of the player's most-needed. */
    protected function allowedMasks(array $counts, array $labels, int $tier): array
    {
        $allowed = [];
        foreach ($counts as $p => $c) {
            $lv = $this->levels($c);
            $mask = 0;
            foreach ($labels as $j => $l) {
                if ($tier === 2 || $lv[$l] <= $tier) {
                    $mask |= 1 << $j;
                }
            }
            // Needs only labels with no machine this round: any label.
            $allowed[$p] = $mask ?: (1 << count($labels)) - 1;
        }

        return $allowed;
    }

    /**
     * Bucket size vectors that can be filled from these player types,
     * best first. A size vector is scored by how far it is from each
     * label's demand, extra 3-player groups, and groups left without a
     * machine.
     *
     * @return array [[score, [size per label]], ...]
     */
    protected function rank(array $types, array $cap, int $L, int $radius = 6, ?array $pressure = null): array
    {
        $n = 0;
        $sig = [];
        foreach ($types as $mask => $ps) {
            $n += count($ps);
            $sig[$mask] = count($ps);
        }
        ksort($sig);
        $key = $radius.':'.json_encode($sig).($pressure === null ? '' : ':'.json_encode(array_map(fn ($x) => round($x, 3), $pressure)));
        if (isset($this->rankMemo[$key])) {
            return $this->rankMemo[$key];
        }
        $full = (1 << $L) - 1;

        // Demand pressure per label: a player who could play k labels adds
        // 1/k to each (or, with unequal shares, in proportion to how many
        // games of each they still need this cycle; see pressure()). Bucket
        // sizes near this keep the field's needs even.
        $w = $pressure ?? array_fill(0, $L, 0.0);
        foreach ($pressure === null ? $types : [] as $mask => $ps) {
            $k = self::bits($mask);
            for ($j = 0; $j < $L; $j++) {
                if ($mask & (1 << $j)) {
                    $w[$j] += count($ps) / $k;
                }
            }
        }

        $minShort = self::minShort($n);
        $capList = array_values($cap);

        // Candidate sizes per label: valid bucket sizes near the target.
        $options = [];
        for ($j = 0; $j < $L - 1; $j++) {
            $lo = max(0, (int) floor($w[$j]) - $radius);
            $hi = min($n, (int) ceil($w[$j]) + $radius);
            $o = [];
            for ($s = $lo; $s <= $hi; $s++) {
                if (self::validSize($s)) {
                    $o[] = $s;
                }
            }
            $options[$j] = $o;
        }

        // Players whose allowed labels all lie inside each subset (Hall).
        $inside = array_fill(0, $full + 1, 0);
        foreach ($types as $mask => $ps) {
            for ($S = 1; $S <= $full; $S++) {
                if (($mask & ~$S) === 0) {
                    $inside[$S] += count($ps);
                }
            }
        }

        $scored = [];
        foreach ($this->candidates($options, $n, $L) as $sizes) {
            // Hall's condition: every subset of labels can hold everyone
            // whose allowed labels are all inside it.
            for ($S = 1; $S < $full; $S++) {
                $sum = 0;
                for ($j = 0; $j < $L; $j++) {
                    if ($S & (1 << $j)) {
                        $sum += $sizes[$j];
                    }
                }
                if ($inside[$S] > $sum) {
                    continue 2;
                }
            }
            $score = 0.0;
            $short = 0;
            for ($j = 0; $j < $L; $j++) {
                $score += ($sizes[$j] - $w[$j]) ** 2;
                $short += self::shortGroups($sizes[$j]);
                $score += max(0, (int) ceil($sizes[$j] / 4) - $capList[$j]) * self::GROUP_WITHOUT_MACHINE;
            }
            $score += max(0, $short - $minShort) * self::EXTRA_SHORT_GROUP;
            $scored[] = [$score, $sizes];
        }
        usort($scored, fn ($a, $b) => $a[0] <=> $b[0]);
        if (! $scored && $radius < $n) {
            // Nothing near the targets: search every size.
            $scored = $this->rank($types, $cap, $L, $n, $pressure);
        }

        return $this->rankMemo[$key] = $scored;
    }

    /**
     * Demand pressure per label with unequal shares, or null with equal
     * shares (rank() then uses 1/k per allowed label). Each player adds to
     * their allowed labels in proportion to the games of each they still
     * need to reach the end of their current cycle (total weight games), so
     * labels with a larger share are played earlier in the cycle instead of
     * piling up at its end.
     */
    /** Whether the event's labels have unequal shares. */
    protected function unequal(array $counts): bool
    {
        $ws = [];
        foreach (array_keys(reset($counts) ?: []) as $l) {
            $ws[$this->grouping_weights[$l] ?? 1] = true;
        }

        return count($ws) > 1;
    }

    protected function pressure(array $counts, array $allowed, array $labels): ?array
    {
        if (! $this->unequal($counts)) {
            return null;
        }
        $L = count($labels);
        $w = array_fill(0, $L, 0.0);
        foreach ($allowed as $p => $mask) {
            $c = $counts[$p];
            $W = 0;
            foreach ($c as $l => $_) {
                $W += $this->grouping_weights[$l] ?? 1;
            }
            $k = intdiv(array_sum($c), $W) + 1;
            $rem = [];
            foreach ($labels as $j => $l) {
                if ($mask & (1 << $j)) {
                    $rem[$j] = max(1, ($this->grouping_weights[$l] ?? 1) * $k - $c[$l]);
                }
            }
            $sum = array_sum($rem);
            foreach ($rem as $j => $r) {
                $w[$j] += $r / $sum;
            }
        }

        return $w;
    }

    /** Label counts after the players in $buckets play their bucket's label. */
    protected static function apply(array $counts, array $buckets, array $labels): array
    {
        foreach ($buckets as $j => $ps) {
            foreach ($ps as $p) {
                $counts[$p][$labels[$j]]++;
            }
        }

        return $counts;
    }

    protected static function typesOf(array $allowed): array
    {
        $types = [];
        foreach ($allowed as $p => $mask) {
            $types[$mask][] = $p;
        }

        return $types;
    }

    /**
     * Whether the next $depth rounds can all be planned without sending
     * anyone to a label they don't need, assuming the same players come.
     */
    protected function chainOk(array $counts, array $labels, array $cap, int $depth): bool
    {
        $L = count($labels);
        $allowed = $this->allowedMasks($counts, $labels, 0);
        $types = self::typesOf($allowed);
        foreach (array_slice($this->rank($types, $cap, $L, 6, $this->pressure($counts, $allowed, $labels)), 0, 4) as [$score, $sizes]) {
            for ($try = 0; $try < 3; $try++) {
                $fill = $this->fill($types, $sizes, $L, $try > 0);
                if ($fill === null) {
                    continue;
                }
                if ($depth <= 1 || $this->chainOk(self::apply($counts, $fill, $labels), $labels, $cap, $depth - 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The lowest total score of the next $depth rounds (each round's size
     * score: extra 3-player groups, groups without a machine, distance
     * from demand), assuming the same players come; a very high cost for a
     * round that can't be planned without sending anyone to a label they
     * don't need, so any cycle that can be finished wins.
     */
    protected function chainCost(array $counts, array $labels, array $cap, int $depth): float
    {
        $L = count($labels);
        $allowed = $this->allowedMasks($counts, $labels, 0);
        $types = self::typesOf($allowed);
        $best = INF;
        foreach (array_slice($this->rank($types, $cap, $L, 6, $this->pressure($counts, $allowed, $labels)), 0, 4) as [$score, $sizes]) {
            if ($score >= $best) {
                break;
            }
            for ($try = 0; $try < 3; $try++) {
                $fill = $this->fill($types, $sizes, $L, $try > 0);
                if ($fill === null) {
                    continue;
                }
                $total = $score + ($depth <= 1 ? 0.0 : $this->chainCost(self::apply($counts, $fill, $labels), $labels, $cap, $depth - 1));
                $best = min($best, $total);
                if ($total < 1e9) {
                    break;
                }
            }
        }

        // A cycle that can't be finished without sending someone to a label
        // they don't need outweighs any cost of a cycle that can.
        return is_finite($best) ? $best : 1e9;
    }

    /**
     * Choose bucket sizes and fill them. Returns null if no grouping exists
     * with these allowed sets.
     *
     * At tier 0 it looks ahead to the end of the current label cycle (the
     * rounds until every player has played every label once more) and
     * prefers a plan after which the rest of the cycle can be planned
     * cleanly. Without that, small fields with 3 or 4 labels can reach the
     * last round of a cycle with, say, 5 players who all need the same
     * label and no way to group them.
     */
    protected function solve(array $labels, array $cap, array $allowed, array $counts, int $tier): ?array
    {
        $L = count($labels);
        $types = self::typesOf($allowed);
        $scored = $this->rank($types, $cap, $L, 6, $this->pressure($counts, $allowed, $labels));
        if (! $scored) {
            return null;
        }

        // Rounds left in the cycle after this one.
        // Only small fields need it: with many players per label, every
        // label's demand is a size that groups easily.
        $depth = 0;
        if ($tier === 0 && $this->unequal($counts)) {
            // Unequal shares: a cycle is total-weight rounds long, and a
            // label with a small share can end it with too few players in
            // any field size, so look to the end of every player's cycle.
            foreach ($counts as $c) {
                $W = 0;
                foreach ($c as $l => $_) {
                    $W += $this->grouping_weights[$l] ?? 1;
                }
                $depth = max($depth, $W - 1 - array_sum($c) % $W);
            }
        } elseif ($tier === 0 && count($allowed) < 16 * $L) {
            foreach ($allowed as $mask) {
                $depth = max($depth, self::bits($mask) - 1);
            }
        }

        $best = null;
        foreach (array_slice($scored, 0, 8) as [$score0, $sizes]) {
            for ($try = 0; $try < ($depth > 0 ? 3 : 1); $try++) {
                $score = $score0;
                $fill = $this->fill($types, $sizes, $L, $try > 0);
                if ($fill === null) {
                    continue;
                }
                if ($depth > 0 && $depth <= 2 && $this->cycle_cost) {
                    $score += $this->chainCost(self::apply($counts, $fill, $labels), $labels, $cap, $depth);
                } elseif ($depth > 0) {
                    if ($this->chainOk(self::apply($counts, $fill, $labels), $labels, $cap, $depth)) {
                        $best = [$score, $fill];
                        break 2;
                    }
                    $score += self::BAD_NEXT_ROUND;
                }
                $score += $this->lookahead($fill, $counts, $labels) * self::BAD_NEXT_ROUND;
                if ($this->three_player_groups) {
                    $score += $this->shortMisses($fill, $counts) * self::SHORT_SPOT_MISS;
                }
                if ($tier > 0) {
                    $fill = $this->repair($fill, $counts, $labels);
                    $score += $this->relaxedCount($fill, $counts, $labels) * self::RELAXED_PLAYER;
                }
                if ($best === null || $score < $best[0]) {
                    $best = [$score, $fill];
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $this->relaxed = $tier > 0 ? $this->relaxedCount($best[1], $counts, $labels) : 0;
        $this->shortClass = [];
        if ($this->three_player_groups) {
            $best[1] = $this->balanceShort($best[1], $counts);
        }
        if ($this->previously_matched) {
            $best[1] = $this->mix($best[1], $counts);
        }

        $out = [];
        foreach ($labels as $j => $l) {
            if ($best[1][$j]) {
                $out[$l] = $best[1][$j];
            }
        }

        return $out;
    }

    /**
     * Swaps players with identical label needs between labels so that every
     * label's short spots (3 per 3-player group its bucket size needs) can
     * be filled by the players with the fewest 3-player groups per game
     * played, as a pairing class would do on the whole field.
     *
     * Players are ranked by 3-player groups per game played (in single-game
     * rounds, games played is the sum of their arena plays, so a late
     * arrival isn't put short round after round). With K short spots in the
     * round, players below the K-th player's rate must play short, players
     * at it may, players above it should not. A bucket's cost is the number
     * of must-players beyond its spots plus the spots left for
     * should-not-players. Only identical players are swapped, so every
     * count, bucket size and look-ahead check stays as planned.
     */
    /**
     * After balanceShort(), the 3-player group spots that can't go to the
     * players with the fewest 3-player groups per game (field wide), plus
     * those players left without one: 0 when the plan lets the pairing
     * rotate 3-player groups as it would without groupings.
     */
    protected function shortMisses(array $buckets, array $counts): int
    {
        $buckets = $this->balanceShort($buckets, $counts);
        $miss = 0;
        foreach ($buckets as $ps) {
            $spots = 3 * self::shortGroups(count($ps));
            $n = [0, 0, 0];
            foreach ($ps as $p) {
                $n[$this->shortClass[$p] ?? 2]++;
            }
            $miss += max(0, $n[0] - $spots) + max(0, $spots - $n[0] - $n[1]);
        }

        return $miss;
    }

    protected function balanceShort(array $buckets, array $counts): array
    {
        $spots = [];
        $K = 0;
        foreach ($buckets as $j => $ps) {
            $spots[$j] = 3 * self::shortGroups(count($ps));
            $K += $spots[$j];
        }
        $rate = [];
        foreach ($buckets as $ps) {
            foreach ($ps as $p) {
                $games = array_sum($this->arena_plays[$p] ?? []);
                $rate[$p] = round(($this->three_player_groups[$p] ?? 0) / max(1, $games), 9);
            }
        }
        if ($K === 0 || $K >= count($rate)) {
            return $buckets;
        }
        $sorted = array_values($rate);
        sort($sorted);
        $cut = $sorted[$K - 1];
        foreach ($rate as $p => $r) {
            $this->shortClass[$p] = $r < $cut ? 0 : ($r == $cut ? 1 : 2);
        }

        $key = [];
        foreach ($counts as $p => $c) {
            $key[$p] = implode(',', $this->levels($c));
        }
        // Per bucket: players of each class.
        $n = [];
        $where = [];
        foreach ($buckets as $j => $ps) {
            $n[$j] = [0, 0, 0];
            foreach ($ps as $i => $p) {
                $n[$j][$this->shortClass[$p]]++;
                $where[$p] = [$j, $i];
            }
        }
        $cost = fn (array $c, int $k) => max(0, $c[0] - $k) + max(0, $k - $c[0] - $c[1]);
        $byKey = [];
        foreach ($where as $p => $_) {
            $byKey[$key[$p]][] = $p;
        }

        for ($pass = 0; $pass < $this->mix_passes; $pass++) {
            $improved = false;
            foreach ($byKey as $ps) {
                $m = count($ps);
                for ($a = 0; $a < $m; $a++) {
                    for ($b = $a + 1; $b < $m; $b++) {
                        $p = $ps[$a];
                        $q = $ps[$b];
                        [$A, $ia] = $where[$p];
                        [$B, $ib] = $where[$q];
                        $cp = $this->shortClass[$p];
                        $cq = $this->shortClass[$q];
                        if ($A === $B || $cp === $cq) {
                            continue;
                        }
                        $nA = $n[$A];
                        $nB = $n[$B];
                        $nA[$cp]--;
                        $nA[$cq]++;
                        $nB[$cq]--;
                        $nB[$cp]++;
                        $delta = $cost($nA, $spots[$A]) + $cost($nB, $spots[$B])
                            - $cost($n[$A], $spots[$A]) - $cost($n[$B], $spots[$B]);
                        if ($delta >= 0) {
                            continue;
                        }
                        $buckets[$A][$ia] = $q;
                        $buckets[$B][$ib] = $p;
                        $where[$p] = [$B, $ib];
                        $where[$q] = [$A, $ia];
                        $n[$A] = $nA;
                        $n[$B] = $nB;
                        $improved = true;
                    }
                }
            }
            if (! $improved) {
                break;
            }
        }

        return $buckets;
    }

    /**
     * Swaps players between labels to cut how often a label's players have
     * already met. Only players with the same label counts (relative to
     * their own minimum) are swapped, so every count, size and look-ahead
     * the plan was chosen on stays the same.
     *
     * Cost of a bucket: the sum over pairs in it of (times met)^2.
     */
    protected function mix(array $buckets, array $counts): array
    {
        $key = [];
        foreach ($counts as $p => $c) {
            // Same needs and, after balanceShort(), the same short class, so
            // a swap changes neither the plan nor who can play short.
            $key[$p] = implode(',', $this->levels($c)).'/'.($this->shortClass[$p] ?? 0);
        }
        $where = [];
        foreach ($buckets as $j => $ps) {
            foreach ($ps as $i => $p) {
                $where[$p] = [$j, $i];
            }
        }
        $w = [];
        foreach ($where as $p => $_) {
            foreach ($this->previously_matched[$p] ?? [] as $q) {
                if (isset($where[$q]) && $q !== $p) {
                    $w[$p][$q] = ($w[$p][$q] ?? 0) + 1;
                }
            }
        }
        foreach ($w as $p => $row) {
            foreach ($row as $q => $m) {
                $w[$p][$q] = $m * $m;
            }
        }
        // S[p][j] = cost between p and the players of bucket j.
        $S = [];
        foreach ($where as $p => $_) {
            $S[$p] = array_fill_keys(array_keys($buckets), 0);
            foreach ($w[$p] ?? [] as $q => $c) {
                $S[$p][$where[$q][0]] += $c;
            }
        }
        $byKey = [];
        foreach ($where as $p => $_) {
            $byKey[$key[$p]][] = $p;
        }

        for ($pass = 0; $pass < $this->mix_passes; $pass++) {
            $improved = false;
            foreach ($byKey as $ps) {
                $n = count($ps);
                for ($a = 0; $a < $n; $a++) {
                    for ($b = $a + 1; $b < $n; $b++) {
                        $p = $ps[$a];
                        $q = $ps[$b];
                        $A = $where[$p][0];
                        $B = $where[$q][0];
                        if ($A === $B) {
                            continue;
                        }
                        $wpq = $w[$p][$q] ?? 0;
                        $delta = ($S[$p][$B] - $wpq) + ($S[$q][$A] - $wpq) - $S[$p][$A] - $S[$q][$B];
                        if ($delta >= 0) {
                            continue;
                        }
                        // Swap p and q.
                        [$ia, $ib] = [$where[$p][1], $where[$q][1]];
                        $buckets[$A][$ia] = $q;
                        $buckets[$B][$ib] = $p;
                        $where[$p] = [$B, $ib];
                        $where[$q] = [$A, $ia];
                        foreach ($w[$p] ?? [] as $x => $c) {
                            $S[$x][$A] -= $c;
                            $S[$x][$B] += $c;
                        }
                        foreach ($w[$q] ?? [] as $x => $c) {
                            $S[$x][$B] -= $c;
                            $S[$x][$A] += $c;
                        }
                        $improved = true;
                    }
                }
            }
            if (! $improved) {
                break;
            }
        }

        return $buckets;
    }

    /** All size vectors (first L-1 from options, last = rest) with a valid last size. */
    protected function candidates(array $options, int $n, int $L): array
    {
        $out = [];
        $stack = [[[], 0]];
        while ($stack) {
            [$sizes, $sum] = array_pop($stack);
            $j = count($sizes);
            if ($j === $L - 1) {
                $rest = $n - $sum;
                if ($rest >= 0 && self::validSize($rest)) {
                    $sizes[] = $rest;
                    $out[] = $sizes;
                }

                continue;
            }
            foreach ($options[$j] as $s) {
                if ($sum + $s <= $n) {
                    $stack[] = [array_merge($sizes, [$s]), $sum + $s];
                }
            }
        }

        return $out;
    }

    /**
     * Fill buckets of the given sizes from the player types. Each type is
     * spread over its labels in proportion to free room (so next round's
     * needs stay mixed), then a small max-flow fixes whatever rounding left
     * over. Players within a type are picked at random.
     *
     * @return array|null [labelIndex => [player ids]]
     */
    protected function fill(array $types, array $sizes, int $L, bool $jitter = false): ?array
    {
        $typeKeys = array_keys($types);
        if ($jitter) {
            shuffle($typeKeys);
        }
        $flow = [];   // [mask][j] => players
        $room = $sizes;
        // Most constrained types first (stable sort keeps the shuffle).
        usort($typeKeys, fn ($a, $b) => self::bits($a) <=> self::bits($b));
        foreach ($typeKeys as $mask) {
            $cnt = count($types[$mask]);
            $js = [];
            $tot = 0;
            for ($j = 0; $j < $L; $j++) {
                if (($mask & (1 << $j)) && $room[$j] > 0) {
                    $js[] = $j;
                    $tot += $room[$j];
                }
            }
            foreach ($js as $j) {
                $x = $tot > 0 ? $cnt * $room[$j] / $tot : 0;
                $take = (int) floor($x);
                if ($jitter && mt_rand() / mt_getrandmax() < $x - $take) {
                    $take++;
                }
                $take = min($room[$j], $take);
                $flow[$mask][$j] = $take;
                $room[$j] -= $take;
            }
        }

        // Augment the rest with BFS over (type -> label -> type...) paths.
        $placed = [];
        foreach ($typeKeys as $mask) {
            $placed[$mask] = array_sum($flow[$mask] ?? []);
        }
        foreach ($typeKeys as $mask) {
            while ($placed[$mask] < count($types[$mask])) {
                if (! $this->augment($mask, $flow, $room, $typeKeys, $L)) {
                    return null;
                }
                $placed[$mask]++;
            }
        }

        $buckets = array_fill(0, $L, []);
        foreach ($typeKeys as $mask) {
            $ps = $types[$mask];
            shuffle($ps);
            $k = 0;
            for ($j = 0; $j < $L; $j++) {
                for ($x = 0; $x < ($flow[$mask][$j] ?? 0); $x++) {
                    $buckets[$j][] = $ps[$k++];
                }
            }
        }

        return $buckets;
    }

    /** One augmenting path from type $start to a label with room. */
    private function augment(int $start, array &$flow, array &$room, array $typeKeys, int $L): bool
    {
        // Nodes: 't'.mask and 'l'.j. Type -> label if allowed; label -> type if that type has flow on it.
        $prev = ['t'.$start => null];
        $queue = ['t'.$start];
        while ($queue) {
            $node = array_shift($queue);
            if ($node[0] === 't') {
                $mask = (int) substr($node, 1);
                for ($j = 0; $j < $L; $j++) {
                    if (! ($mask & (1 << $j)) || isset($prev['l'.$j])) {
                        continue;
                    }
                    $prev['l'.$j] = $node;
                    if ($room[$j] > 0) {
                        // Walk back and apply.
                        $room[$j]--;
                        $cur = 'l'.$j;
                        while ($prev[$cur] !== null) {
                            $p = $prev[$cur];
                            if ($cur[0] === 'l') {
                                $m = (int) substr($p, 1);
                                $jj = (int) substr($cur, 1);
                                $flow[$m][$jj] = ($flow[$m][$jj] ?? 0) + 1;
                            } else {
                                $m = (int) substr($cur, 1);
                                $jj = (int) substr($p, 1);
                                $flow[$m][$jj]--;
                            }
                            $cur = $p;
                        }

                        return true;
                    }
                    $queue[] = 'l'.$j;
                }
            } else {
                $j = (int) substr($node, 1);
                foreach ($typeKeys as $m) {
                    if (($flow[$m][$j] ?? 0) > 0 && ! array_key_exists('t'.$m, $prev)) {
                        $prev['t'.$m] = $node;
                        $queue[] = 't'.$m;
                    }
                }
            }
        }

        return false;
    }

    /** Labels whose next-round forced demand (players needing only that label) can't be grouped. */
    protected function lookahead(array $buckets, array $counts, array $labels): int
    {
        $L = count($labels);
        $only = array_fill(0, $L, 0);
        foreach ($buckets as $j => $ps) {
            foreach ($ps as $p) {
                $c = $counts[$p];
                $c[$labels[$j]]++;
                $lv = $this->levels($c);
                $need = [];
                foreach ($labels as $jj => $l) {
                    if ($lv[$l] === 0) {
                        $need[] = $jj;
                    }
                }
                if (count($need) === 1) {
                    $only[$need[0]]++;
                }
            }
        }
        $bad = 0;
        foreach ($only as $k) {
            if ($k > 0 && ! self::validSize($k)) {
                $bad++;
            }
        }

        return $bad;
    }

    /**
     * When some players must play a label they don't need, swap players
     * between buckets (sizes stay the same) until as few as possible do.
     */
    protected function repair(array $buckets, array $counts, array $labels): array
    {
        $lv = [];
        foreach ($counts as $p => $c) {
            $lv[$p] = $this->levels($c);
        }
        $off = fn ($p, $j) => $lv[$p][$labels[$j]] > 0 ? 1 : 0;
        $improved = true;
        while ($improved) {
            $improved = false;
            foreach ($buckets as $j => $ps) {
                foreach ($ps as $x => $p) {
                    if (! $off($p, $j)) {
                        continue;
                    }
                    foreach ($buckets as $k => $qs) {
                        if ($k === $j || $off($p, $k)) {
                            continue;
                        }
                        foreach ($qs as $y => $q) {
                            if ($off($q, $j) - $off($q, $k) < 1) {
                                $buckets[$j][$x] = $q;
                                $buckets[$k][$y] = $p;
                                $improved = true;

                                break 4;
                            }
                        }
                    }
                }
            }
        }

        return array_map('array_values', $buckets);
    }

    protected function relaxedCount(array $buckets, array $counts, array $labels): int
    {
        $r = 0;
        foreach ($buckets as $j => $ps) {
            foreach ($ps as $p) {
                if ($this->levels($counts[$p])[$labels[$j]] > 0) {
                    $r++;
                }
            }
        }

        return $r;
    }

    public static function bits(int $m): int
    {
        $c = 0;
        while ($m) {
            $c += $m & 1;
            $m >>= 1;
        }

        return $c;
    }

    /** A bucket size the 4-player pairing can split into groups of 3 and 4. */
    public static function validSize(int $s): bool
    {
        return $s === 0 || $s === 3 || $s === 4 || $s >= 6;
    }

    /** 3-player groups in a bucket of $s players (as BalancedGreedyPairing splits it). */
    public static function shortGroups(int $s): int
    {
        if ($s === 0) {
            return 0;
        }
        $special = [3 => 1, 6 => 2, 7 => 1, 9 => 3, 10 => 2, 11 => 1];

        return $special[$s] ?? (4 - $s % 4) % 4;
    }

    public static function minShort(int $n): int
    {
        if ($n <= 4) {
            return $n < 4 ? 1 : 0;
        }
        if ($n === 5) {
            return 1;
        }

        return self::shortGroups($n);
    }
}
