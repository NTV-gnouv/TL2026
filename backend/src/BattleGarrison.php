<?php
declare(strict_types=1);

function rallyGarrison(array $map, array $buildings, array $attackers, int $tick, bool &$released): array
{
    $garrison = $map['garrison'] ?? [];
    if ($released || !$garrison) {
        return [];
    }
    $castle = $buildings[$garrison['castle_id']] ?? null;
    if (!$castle || $castle['hp'] <= 0) {
        return [];
    }
    $trigger = false;
    foreach ($attackers as $unit) {
        if ($unit['hp'] > 0 && gridDistance($unit['x'], $unit['y'], $castle) <= $garrison['trigger_range']) {
            $trigger = true;
            break;
        }
    }
    if (!$trigger) {
        return [];
    }
    $blocked = blockedBattleTiles($buildings, $map['width']);
    $entry = null;
    for ($y = max(0, $castle['y'] - 1); $y < min($map['height'], $castle['y'] + $castle['h'] + 1) && !$entry; $y++) {
        for ($x = max(0, $castle['x'] - 1); $x < min($map['width'], $castle['x'] + $castle['w'] + 1); $x++) {
            if (!isset($blocked[$y * $map['width'] + $x])) {
                $entry = [$x, $y];
                break;
            }
        }
    }
    if (!$entry) {
        return [];
    }
    $released = true;
    $units = [];
    foreach ($garrison['army'] as $unit) {
        for ($n = 0; $n < $unit['quantity']; $n++) {
            $units[] = $unit + ['x' => $entry[0], 'y' => $entry[1], 'max_hp' => $unit['hp'], 'next_tick' => $tick + 1];
        }
    }
    return $units;
}

function stepUnitSkirmish(array $map, array $buildings, array &$fighters, array &$enemies, int $tick, bool $pursue): void
{
    if (!$fighters || !$enemies) {
        return;
    }
    $fields = [];
    foreach ($fighters as $index => &$unit) {
        if ($unit['hp'] <= 0 || $unit['next_tick'] > $tick) {
            continue;
        }
        if (!empty($unit['heal'])) {
            if ($pursue) healAlly($fighters, $index, $tick);
            continue;
        }
        $best = $unit['range'] + 1;
        $target = null;
        foreach ($enemies as $id => $enemy) {
            $distance = abs($unit['x'] - $enemy['x']) + abs($unit['y'] - $enemy['y']);
            if ($enemy['hp'] > 0 && $distance < $best) {
                $target = $id;
                $best = $distance;
            }
        }
        if ($target !== null) {
            $unit['strike'] = ['tick' => $tick, 'x' => $enemies[$target]['x'] + 0.5, 'y' => $enemies[$target]['y'] + 0.5];
            $enemies[$target]['hp'] = max(0, $enemies[$target]['hp'] - $unit['damage']);
            $unit['next_tick'] = $tick + $unit['attack_ticks'];
            $fields = [];
        } elseif ($pursue) {
            $range = $unit['range'];
            if (!isset($fields[$range])) {
                $enemyTiles = [];
                foreach ($enemies as $id => $enemy) {
                    if ($enemy['hp'] > 0) {
                        $enemyTiles[$id] = $enemy + ['kind' => 'unit', 'w' => 1, 'h' => 1];
                    }
                }
                $fields[$range] = makeBattleField($map, $enemyTiles,
                    blockedBattleTiles($buildings, $map['width']), $range, 'NONE');
            }
            $tile = $unit['y'] * $map['width'] + $unit['x'];
            $next = $fields[$range][$tile]['next'] ?? $tile;
            if ($next !== $tile) {
                $unit['x'] = $next % $map['width'];
                $unit['y'] = intdiv($next, $map['width']);
                $unit['next_tick'] = $tick + $unit['move_ticks'];
            }
        }
    }
    unset($unit);
}
