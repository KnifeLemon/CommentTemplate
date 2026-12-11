<?php

namespace KnifeLemon\CommentTemplate;

/**
 * EchoProcessor handles the processing of @echo directives in templates and assets.
 */
class EchoProcessor
{
    /**
     * Process @echo directives by executing PHP code
     *
     * @param string $content Content to process (passed by reference)
     * @param array $data Template data for variable scope
     * @param array<string, true>|null $allowed Directive tokens that may run (null runs all, for asset files read from disk).
     *                                         Others are left untouched, so a directive that arrived through data never runs.
     * @return void
     */
    public static function process(string &$content, array $data, ?array $allowed = null): void
    {
        // Extract template data to make variables available in eval scope
        extract($data);

        $pos = 0;
        while (($directive = self::findNext($content, $pos)) !== null) {
            $token = $directive['token'];

            if ($allowed !== null && isset($allowed[$token]) === false) {
                $pos = $directive['start'] + strlen($token);
                continue;
            }

            $level = ob_get_level();
            try {
                // Execute PHP code and capture output
                ob_start();
                $result = eval('return ' . $directive['code'] . ';');
                $output = ob_get_clean();

                // Use eval result or output buffer content
                $value = $output !== '' ? $output : (string)$result;

                $content = substr_replace($content, $value, $directive['start'], strlen($token));
                $pos = $directive['start'] + strlen($value);
            } catch (\Throwable $e) {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
                // Replace with empty string on error
                $content = substr_replace($content, '', $directive['start'], strlen($token));
                $pos = $directive['start'];
            }
        }
    }

    /**
     * Every well-formed @echo directive in the content
     *
     * @param string $content
     * @return array<int, array{start: int, token: string, code: string}>
     */
    public static function findDirectives(string $content): array
    {
        $found = [];
        $pos = 0;
        while (($directive = self::findNext($content, $pos)) !== null) {
            $found[] = $directive;
            $pos = $directive['start'] + strlen($directive['token']);
        }
        return $found;
    }

    /**
     * Next well-formed @echo directive from an offset
     *
     * Manual parsing to handle nested parentheses and string literals.
     *
     * @return array{start: int, token: string, code: string}|null
     */
    private static function findNext(string $content, int $pos): ?array
    {
        $length = strlen($content);
        while (($start = strpos($content, '<!--@echo(', $pos)) !== false) {
            $codeStart = $start + 10; // Length of '<!--@echo('
            $depth = 1;
            $i = $codeStart;
            $end = null;
            $inString = false;
            $stringChar = null;
            $escaped = false;

            // Find matching closing parenthesis, respecting string literals
            while ($i < $length && $depth > 0) {
                $char = $content[$i];

                // Handle escape sequences
                if ($escaped) {
                    $escaped = false;
                    $i++;
                    continue;
                }

                if ($char === '\\') {
                    $escaped = true;
                    $i++;
                    continue;
                }

                // Track string boundaries
                if (($char === '"' || $char === "'") && !$inString) {
                    $inString = true;
                    $stringChar = $char;
                } elseif ($inString && $char === $stringChar) {
                    $inString = false;
                    $stringChar = null;
                }

                // Only count parentheses outside of strings
                if (!$inString) {
                    if ($char === '(') {
                        $depth++;
                    } elseif ($char === ')') {
                        $depth--;
                        if ($depth === 0) {
                            $end = $i;
                            break;
                        }
                    }
                }

                $i++;
            }

            if ($end !== null && substr($content, $end + 1, 3) === '-->') {
                $code = substr($content, $codeStart, $end - $codeStart);
                return [
                    'start' => $start,
                    'token' => '<!--@echo(' . $code . ')-->',
                    'code'  => $code,
                ];
            }

            // Malformed directive, skip
            $pos = $codeStart;
        }
        return null;
    }
}
