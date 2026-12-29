<?php

namespace Noo\CraftRemoteSync\console;

use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\TextPrompt;

abstract class Confirmation extends Prompt
{
    public static function ask(ConfirmPrompt|TextPrompt $prompt): bool
    {
        // Prompts normally exits on Ctrl+C, bypassing Run's lock cleanup.
        $previous = self::$cancelUsing ?? null;
        self::cancelUsing(static fn () => false);
        try {
            $answer = $prompt->prompt();

            return $prompt instanceof TextPrompt ? $answer === 'yes' : $answer === true;
        } finally {
            self::cancelUsing($previous);
        }
    }
}
