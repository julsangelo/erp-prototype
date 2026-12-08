<?php

namespace App\Inventory\Planning;

/**
 * Low-level code = the deepest level at which an item appears in any BOM structure
 * (finished goods 0, their components 1, …). Pure: works on a parent => children map.
 */
final class LowLevelCodes
{
    /**
     * @param  array<int, list<int>>  $children  parent item id => component item ids
     * @return array<int, int> item id => low-level code, for every item in the map
     */
    public static function compute(array $children): array
    {
        $levels = [];

        foreach ($children as $parent => $components) {
            $levels[$parent] ??= 0;

            foreach ($components as $component) {
                $levels[$component] ??= 0;
            }
        }

        // Longest path from a root; at most one pass per node (a cycle — refused by BomService — stops here too).
        for ($pass = 0, $nodes = count($levels); $pass < $nodes; $pass++) {
            $changed = false;

            foreach ($children as $parent => $components) {
                foreach ($components as $component) {
                    if ($levels[$component] < $levels[$parent] + 1) {
                        $levels[$component] = $levels[$parent] + 1;
                        $changed = true;
                    }
                }
            }

            if (! $changed) {
                break;
            }
        }

        ksort($levels);

        return $levels;
    }
}
