<?php

declare(strict_types=1);

namespace CafeFinder\Testing;

final class RepositorySensitiveArtifactPolicy
{
    public static function containsPersonalRecordDump(string $contents): bool
    {
        $lines = preg_split('/\R/', $contents) ?: [];
        $lineCount = count($lines);

        for ($start = 0; $start < $lineCount; $start += 10) {
            $window = implode("\n", array_slice($lines, $start, 30));
            $hasStructuredLabels = true;

            foreach (["name", "email", "phone", "password"] as $field) {
                $labelPattern = '/(?:^|[,{\r\n])\s*["\\\']?'.preg_quote($field, '/').'["\\\']?\s*:/i';

                if (preg_match($labelPattern, $window) !== 1) {
                    $hasStructuredLabels = false;

                    break;
                }
            }

            $hasCsvHeader = preg_match('/(?:^|\R)\s*name\s*,\s*email\s*,\s*phone\s*,\s*password\s*(?:\R|$)/i', $window) === 1;
            $hasDebugDumpCall = preg_match('/\b(?:var_dump|print_r|dd|dump)\s*\(/i', $window) === 1;
            $hasEmailValue = preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $window) === 1;
            $hasPhoneValue = preg_match('/(?<![A-Za-z0-9])\+?[0-9][0-9 ().\-]{6,}[0-9](?![A-Za-z0-9])/', $window) === 1;

            if (($hasStructuredLabels || $hasCsvHeader || $hasDebugDumpCall) && $hasEmailValue && $hasPhoneValue) {
                return true;
            }
        }

        return false;
    }
}
