<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Console;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;

/**
 * Detects Artisan diagnostic/inspection commands so provider boot avoids crashing before diagnostics run.
 */
#[Internal]
final class ConsoleCommandProbe
{
    /** @var list<string> */
    private const array DIAGNOSTIC_COMMANDS = [
        'package:discover',
        'packman:doctor',
        'packman:config:validate',
        'list',
    ];

    public static function isDiagnosticCommand(Application $app): bool
    {
        if (! $app->runningInConsole()) {
            return false;
        }

        $command = self::consoleCommandName();

        return $command !== null && in_array($command, self::DIAGNOSTIC_COMMANDS, true);
    }

    private static function consoleCommandName(): ?string
    {
        try {
            $tokens = new ArgvInput()->getRawTokens();
        } catch (Throwable) {
            return null;
        }

        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token === '') {
                continue;
            }

            if ($token === '--') {
                $next = $tokens[$index + 1] ?? null;

                return $next !== null && $next !== '' ? $next : null;
            }

            if ($token === '--env') {
                $next = $tokens[$index + 1] ?? null;

                if ($next !== null && ! str_starts_with($next, '-')) {
                    $index++;
                }

                continue;
            }

            if (str_starts_with($token, '-')) {
                continue;
            }

            return $token;
        }

        return null;
    }
}
