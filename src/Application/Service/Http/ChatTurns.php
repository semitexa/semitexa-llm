<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Http;

use Semitexa\Llm\Domain\Model\LlmRequest;

/**
 * The history and the new message as the APIs of chat models take them: the
 * user and the assistant in turn, the user first and last, no turn empty.
 *
 * Callers' histories hold what these refuse: a greeting the assistant sent
 * first, a blank turn, two turns of one side in a row. Claude answers those
 * with a 400, and so do the chat templates of many models one runs oneself.
 */
final class ChatTurns
{
    /** Stands in for a turn of the user's where there is none: before the assistant's first, or after its last. */
    private const NOBODY_SPOKE = '[conversation start]';

    /** @return non-empty-list<array{role: 'user'|'assistant', content: string}> */
    public static function of(LlmRequest $request): array
    {
        /** @var list<array{role: 'user'|'assistant', content: string}> $turns */
        $turns = [];
        foreach ([...$request->history, ['role' => 'user', 'content' => $request->userMessage]] as $turn) {
            $role = $turn['role'] === 'assistant' || $turn['role'] === 'model' ? 'assistant' : 'user';
            $text = trim($turn['content']);
            $last = array_key_last($turns);
            if ($text === '') {
                continue;
            }
            if ($last !== null && $turns[$last]['role'] === $role) {
                $turns[$last]['content'] .= "\n\n" . $text;
            } else {
                $turns[] = ['role' => $role, 'content' => $text];
            }
        }

        $nobody = ['role' => 'user', 'content' => self::NOBODY_SPOKE];
        if (($turns[0]['role'] ?? '') !== 'user') {
            array_unshift($turns, $nobody);
        }
        if ($turns[array_key_last($turns)]['role'] !== 'user') {
            $turns[] = $nobody;
        }

        return $turns;
    }
}
