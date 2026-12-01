<?php

namespace App\Services\OmopVocabulary;

use Generator;

class VocabularyChunkReader
{
    private const READ_PAST_END_BYTES = 1048576;

    /**
     * @return Generator<int, string>
     */
    public function lines(VocabularyFileStore $store, string $path, int $start, int $end, int $fileSize): Generator
    {
        $buffer = '';
        $cursor = 0;
        $bufferStart = max($start - 1, 0);
        $fetchedTo = $bufferStart;
        $ownsNextLine = false;

        while (true) {
            $newline = strpos($buffer, "\n", $cursor);

            if ($newline === false) {
                if ($fetchedTo >= $fileSize) {
                    $lineStart = $bufferStart + $cursor;
                    if ($ownsNextLine && $cursor < strlen($buffer) && $lineStart < $end) {
                        yield rtrim(substr($buffer, $cursor), "\r");
                    }

                    return;
                }

                $buffer = substr($buffer, $cursor);
                $bufferStart += $cursor;
                $cursor = 0;

                $length = min(max($end - $fetchedTo, 0) + self::READ_PAST_END_BYTES, $fileSize - $fetchedTo);
                $buffer .= $store->read($path, $fetchedTo, $length);
                $fetchedTo += $length;

                continue;
            }

            $lineStart = $bufferStart + $cursor;
            $line = substr($buffer, $cursor, $newline - $cursor);
            $cursor = $newline + 1;

            if (! $ownsNextLine) {
                $ownsNextLine = true;

                continue;
            }

            if ($lineStart >= $end) {
                return;
            }

            yield rtrim($line, "\r");
        }
    }
}
