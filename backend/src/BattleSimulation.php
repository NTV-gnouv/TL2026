<?php
declare(strict_types=1);

const PVE_ENGINE = 'pve-1';
const PVE_TICK_MS = 250;
const PVE_DURATION_MS = 120_000;
const PVE_DIRECTIONS = [[0, -1], [1, 0], [0, 1], [-1, 0]];

function gridDistance(int $x, int $y, array $building): int
{
    return max($building['x'] - $x, $x - ($building['x'] + $building['w'] - 1), 0)
        + max($building['y'] - $y, $y - ($building['y'] + $building['h'] - 1), 0);
}

// RangeMap::setBuilding visits [-1,width] × [-1,height] on the city grid.
// Recompute the union from live buildings so removing one never opens an overlap.
function deploymentRows(array $map): array
{
    $w = $map['width'];
    $h = $map['height'];
    $rows = array_fill(0, $h, str_repeat('0', $w));
    foreach ($map['buildings'] as $b) {
        if ($b['hp'] <= 0 || str_starts_with($b['code'] ?? '', 'TRA_')) {
            continue;
        }
        $start = max(0, $b['x'] - 1);
        $end = min($w, $b['x'] + $b['w'] + 1);
        if ($end <= $start) continue;
        $mask = str_repeat('1', $end - $start);
        for ($y = max(0, $b['y'] - 1); $y < min($h, $b['y'] + $b['h'] + 1); $y++) {
            $rows[$y] = substr_replace($rows[$y], $mask, $start, $end - $start);
        }
    }
    return $rows;
}

function isDeploymentTile(array $map, int $x, int $y): bool
{
    return $x >= 0 && $x < $map['width'] && $y >= 0 && $y < $map['height']
        && deploymentRows($map)[$y][$x] === '0';
}

function battleStars(int $destroyed, int $total, bool $hall): int
{
    if ($destroyed === $total && $total > 0) {
        return 3;
    }
    return (int) $hall + (int) ($total > 0 && $destroyed * 2 >= $total);
}

function battleScore(array $buildings): array
{
    $destroyed = 0;
    $total = 0;
    $hall = false;
    foreach ($buildings as $building) {
        if ($building['kind'] === 'wall') {
            continue;
        }
        $total++;
        if ($building['hp'] <= 0) {
            $destroyed++;
            $hall = $hall || $building['kind'] === 'hall';
        }
    }
    return [
        'stars' => battleStars($destroyed, $total, $hall),
        'destruction_bp' => $total ? intdiv($destroyed * 10000, $total) : 0,
        'hall_destroyed' => $hall,
        'destroyed' => $destroyed,
        'total' => $total,
    ];
}

function blockedBattleTiles(array $buildings, int $width): array
{
    $blocked = [];
    foreach ($buildings as $building) {
        if ($building['hp'] <= 0) {
            continue;
        }
        for ($y = $building['y']; $y < $building['y'] + $building['h']; $y++) {
            for ($x = $building['x']; $x < $building['x'] + $building['w']; $x++) {
                $blocked[$y * $width + $x] = true;
            }
        }
    }
    return $blocked;
}

function isPreferredTarget(string $kind, string $favorite): bool
{
    return match ($favorite) {
        'RES' => $kind === 'storage' || $kind === 'mine',
        'WAL' => $kind === 'wall',
        'DEF' => $kind === 'defense',
        default => false,
    };
}

function battleTargets(array $buildings, string $favorite, bool $wallFallback): array
{
    $preferred = [];
    $normal = [];
    foreach ($buildings as $id => $building) {
        if ($building['hp'] <= 0 || ($building['kind'] === 'wall' && !$wallFallback)) {
            continue;
        }
        if (isPreferredTarget($building['kind'], $favorite)) {
            $preferred[$id] = $building;
        } else {
            $normal[$id] = $building;
        }
    }
    return $preferred ? [$preferred, $normal] : [$normal];
}

// A multi-source BFS is shared by all units of the same range and targeting mode.
function makeBattleField(array $map, array $buildings, array $blocked, int $range, string $favorite): array
{
    $width = $map['width'];
    $height = $map['height'];
    $field = [];
    foreach ([false, true] as $includeWalls) {
        foreach (battleTargets($buildings, $favorite, $includeWalls || $favorite === 'WAL') as $targets) {
            $frontier = [];
            foreach ($targets as $targetId => $target) {
                for ($y = max(0, $target['y'] - $range); $y < min($height, $target['y'] + $target['h'] + $range); $y++) {
                    for ($x = max(0, $target['x'] - $range); $x < min($width, $target['x'] + $target['w'] + $range); $x++) {
                        $tile = $y * $width + $x;
                        if (!isset($blocked[$tile]) && !isset($field[$tile])
                            && gridDistance($x, $y, $target) <= $range) {
                            $field[$tile] = ['target' => $targetId, 'next' => $tile];
                            $frontier[] = $tile;
                        }
                    }
                }
            }
            for ($index = 0; $index < count($frontier); $index++) {
                $tile = $frontier[$index];
                foreach (PVE_DIRECTIONS as [$dx, $dy]) {
                    $x = $tile % $width + $dx;
                    $y = intdiv($tile, $width) + $dy;
                    $neighbor = $y * $width + $x;
                    if ($x < 0 || $x >= $width || $y < 0 || $y >= $height
                        || isset($blocked[$neighbor]) || isset($field[$neighbor])) {
                        continue;
                    }
                    $field[$neighbor] = ['target' => $field[$tile]['target'], 'next' => $tile];
                    $frontier[] = $neighbor;
                }
            }
        }
    }
    return $field;
}

function healAlly(array &$units, int $index, int $tick): void
{
    $unit = &$units[$index];
    $nearest = null;
    $distance = PHP_INT_MAX;
    foreach ($units as $i => $ally) {
        if ($ally['hp'] <= 0 || $ally['hp'] >= $ally['max_hp'] || $i === $index) continue;
        $d = abs($ally['x'] - $unit['x']) + abs($ally['y'] - $unit['y']);
        if ($d < $distance) {
            $nearest = $i;
            $distance = $d;
        }
    }
    if ($nearest === null) return;
    $ally = $units[$nearest];
    if ($distance <= $unit['range']) {
        $units[$nearest]['hp'] = min($ally['max_hp'], $ally['hp'] + $unit['heal']);
        $unit['next_tick'] = $tick + $unit['attack_ticks'];
    } else {
        $axis = $ally['x'] === $unit['x'] ? 'y' : 'x';
        $unit[$axis] += ($ally[$axis] <=> $unit[$axis]);
        $unit['next_tick'] = $tick + $unit['move_ticks'];
    }
}

function stepBattleUnits(array $map, array &$buildings, array &$units, int $tick, array &$fieldCache): void
{
    $width = $map['width'];
    foreach ($units as $index => &$unit) {
        if ($unit['hp'] <= 0 || $unit['next_tick'] > $tick) {
            continue;
        }
        if (($unit['heal'] ?? 0) > 0) {
            healAlly($units, $index, $tick);
            continue;
        }
        $favorite = $unit['favorite'] ?? ($unit['prefer_defense'] ? 'DEF' : 'NONE');
        $key = $unit['range'] . ':' . $favorite;
        $fieldCache[$key] ??= makeBattleField($map, $buildings, blockedBattleTiles($buildings, $width),
            $unit['range'], $favorite);
        $tile = $unit['y'] * $width + $unit['x'];
        $step = $fieldCache[$key][$tile] ?? null;
        if ($step === null) {
            continue;
        }
        if ($step['next'] === $tile) {
            $target = &$buildings[$step['target']];
            $unit['strike'] = ['tick' => $tick, 'x' => $target['x'] + $target['w'] / 2, 'y' => $target['y'] + $target['h'] / 2];
            $damage = $unit['damage'];
            if (isPreferredTarget($target['kind'], $favorite)) {
                $damage = $favorite === 'WAL' && !empty($unit['wall_damage'])
                    ? $unit['wall_damage'] : $damage * max(1, $unit['scale'] ?? 1);
            }
            $target['hp'] = max(0, $target['hp'] - $damage);
            if ($target['hp'] === 0) {
                $fieldCache = [];
            }
            unset($target);
            $unit['next_tick'] = $tick + $unit['attack_ticks'];
        } else {
            $unit['x'] = $step['next'] % $width;
            $unit['y'] = intdiv($step['next'], $width);
            $unit['next_tick'] = $tick + $unit['move_ticks'];
        }
    }
    unset($unit);
}

function stepDefenses(array &$buildings, array &$units, int $tick): void
{
    foreach ($buildings as &$building) {
        if ($building['kind'] !== 'defense' || $building['hp'] <= 0 || $building['next_tick'] > $tick) {
            continue;
        }
        $target = null;
        $best = $building['range'] + 1;
        foreach ($units as $id => $unit) {
            $distance = gridDistance($unit['x'], $unit['y'], $building);
            if ($unit['hp'] > 0 && $distance >= ($building['min_range'] ?? 0) && $distance < $best) {
                $best = $distance;
                $target = $id;
            }
        }
        if ($target !== null) {
            // Keep the impact position even if the shot removes the victim.
            $building['shot'] = ['tick' => $tick, 'x' => $units[$target]['x'] + 0.5, 'y' => $units[$target]['y'] + 0.5];
            $units[$target]['hp'] = max(0, $units[$target]['hp'] - $building['damage']);
            $building['next_tick'] = $tick + $building['cooldown_ticks'];
        }
    }
    unset($building);
}

function simulateBattle(array $map, array $setup, array $commands, int $elapsedMs, ?callable $capture = null): array
{
    $untilTick = intdiv(min(PVE_DURATION_MS, max(0, $elapsedMs)), PVE_TICK_MS);
    $buildings = [];
    foreach ($map['buildings'] as $building) {
        $buildings[$building['id']] = $building + ['max_hp' => $building['hp'], 'next_tick' => 0];
    }
    $remaining = array_column($setup['army'], 'quantity', 'key');
    $available = array_column($setup['army'], null, 'key');
    $units = [];
    $fields = [];
    $defenders = [];
    $released = false;
    $index = 0;
    $reason = null;
    for ($tick = 0; $tick <= $untilTick; $tick++) {
        if ($tick > 0) {
            if (!$released && !empty($map['garrison'])) {
                $defenders = rallyGarrison($map, $buildings, $units, $tick, $released);
            }
            if ($defenders) {
                stepUnitSkirmish($map, $buildings, $units, $defenders, $tick, false);
                stepUnitSkirmish($map, $buildings, $defenders, $units, $tick, true);
            }
            stepBattleUnits($map, $buildings, $units, $tick, $fields);
            stepDefenses($buildings, $units, $tick);
        }
        $score = battleScore($buildings);
        if ($score['stars'] === 3 || $tick * PVE_TICK_MS >= PVE_DURATION_MS) {
            $reason = $score['stars'] === 3 ? 'destroyed' : 'timeout';
            break;
        }
        while (isset($commands[$index]) && $commands[$index]['elapsed_ms'] <= $tick * PVE_TICK_MS) {
            $command = $commands[$index++];
            if ($command['action'] === 'end') {
                $reason = 'ended';
                break 2;
            }
            $payload = $command['payload'];
            $unit = $available[$payload['unit_key']];
            $remaining[$payload['unit_key']]--;
            $units[$command['sequence_no']] = [
                'id' => $command['sequence_no'], 'code' => $unit['code'], 'level' => $unit['level'] ?? 1, 'x' => $payload['x'], 'y' => $payload['y'],
                'hp' => $unit['hp'], 'max_hp' => $unit['hp'], 'range' => $unit['range'], 'damage' => $unit['damage'],
                'attack_ticks' => $unit['attack_ticks'], 'move_ticks' => $unit['move_ticks'],
                'favorite' => $unit['favorite'] ?? null, 'scale' => $unit['scale'] ?? 1,
                'heal' => $unit['heal'] ?? 0, 'wall_damage' => $unit['wall_damage'] ?? 0,
                'prefer_defense' => $unit['prefer_defense'], 'next_tick' => $tick + 1,
            ];
        }
        if ($capture !== null && $tick < $untilTick && ($tick * PVE_TICK_MS) % 1000 === 0) {
            $capture($tick * PVE_TICK_MS, $score, $buildings, $units, $defenders);
        }
    }
    return [
        'elapsed_ms' => min($tick, $untilTick) * PVE_TICK_MS, 'end_reason' => $reason,
        'score' => $score, 'buildings' => array_values($buildings),
        'units' => array_values(array_filter($units, static fn (array $unit): bool => $unit['hp'] > 0)),
        'remaining' => $remaining, 'garrison_released' => $released,
        'defenders' => array_values(array_filter($defenders, static fn (array $unit): bool => $unit['hp'] > 0)),
    ];
}
