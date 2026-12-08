<?php

namespace App\Study;

use Illuminate\Support\Arr;

final class Spelling
{
    public static function make(string $word): array
    {
        preg_match_all('/\X/u', $word, $characters);
        $slots = $tiles = [];
        foreach ($characters[0] as $character) {
            if (preg_match('/[\p{L}\p{N}]/u', $character) === 1) {
                $tiles[] = ['id' => count($tiles) + 1, 'text' => $character];
                $slots[] = null;
            } else {
                $slots[] = $character;
            }
        }

        $shuffled = Arr::shuffle($tiles);
        if (array_column($shuffled, 'text') === array_column($tiles, 'text')) {
            foreach ($shuffled as $index => $tile) {
                if ($tile['text'] !== $shuffled[0]['text']) {
                    [$shuffled[0], $shuffled[$index]] = [$tile, $shuffled[0]];
                    break;
                }
            }
        }

        return ['slots' => $slots, 'tiles' => $shuffled];
    }

    public static function assemble(array $spelling, array $ids): ?string
    {
        $tiles = array_column($spelling['tiles'], 'text', 'id');
        if (count($ids) !== count($tiles) || count(array_unique($ids)) !== count($tiles)
            || array_diff($ids, array_keys($tiles)) !== []) {
            return null;
        }

        $index = 0;
        $text = '';
        foreach ($spelling['slots'] as $slot) {
            $text .= $slot ?? $tiles[$ids[$index++]];
        }

        return $text;
    }
}
