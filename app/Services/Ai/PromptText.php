<?php

namespace App\Services\Ai;

/**
 * Feed text for prompts: one line of plain text that cannot close the tags
 * the prompts wrap it in.
 */
class PromptText
{
    public static function clean(string $text, int $length): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return htmlspecialchars(mb_substr($text, 0, $length), ENT_QUOTES | ENT_SUBSTITUTE);
    }
}
