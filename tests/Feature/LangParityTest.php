<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * G0-03: every backend translation file exists in both lang/ms and lang/en with the same keys and
 * the same :placeholders (the React side has scripts/check-i18n.mjs).
 */
class LangParityTest extends TestCase
{
    public function test_ms_and_en_have_the_same_files_keys_and_placeholders(): void
    {
        $files = fn (string $locale) => collect(glob(lang_path($locale).'/*.php'))->map(fn ($f) => basename($f))->sort()->values()->all();
        $this->assertNotEmpty($files('ms'));
        $this->assertSame($files('ms'), $files('en'), 'lang/ms and lang/en must have the same files');

        $problems = [];
        foreach ($files('ms') as $file) {
            $ms = Arr::dot(require lang_path("ms/{$file}"));
            $en = Arr::dot(require lang_path("en/{$file}"));

            foreach (array_diff(array_keys($ms), array_keys($en)) as $key) {
                $problems[] = "{$file}: '{$key}' missing in en";
            }
            foreach (array_diff(array_keys($en), array_keys($ms)) as $key) {
                $problems[] = "{$file}: '{$key}' missing in ms";
            }
            foreach (array_intersect_key($ms, $en) as $key => $text) {
                $placeholders = fn ($s) => collect(preg_match_all('/:([a-z_]+)/', (string) $s, $m) ? $m[1] : [])->unique()->sort()->values()->all();
                if ($placeholders($text) !== $placeholders($en[$key])) {
                    $problems[] = "{$file}: '{$key}' placeholders differ";
                }
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }
}
