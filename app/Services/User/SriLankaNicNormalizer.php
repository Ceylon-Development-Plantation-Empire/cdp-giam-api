<?php

namespace App\Services\User;

/**
 * Normalizer and validator for Sri Lankan National Identity Card (NIC) numbers.
 * Supports both:
 *  - Old Format: 9 digits followed by 'V' or 'X' (e.g., 951234567V)
 *  - New Format: 12 digits (e.g., 199512345678)
 */
class SriLankaNicNormalizer
{
    /**
     * Regex matching Sri Lankan NIC format:
     * - Old: 9 digits ending in V or X (case-insensitive)
     * - New: 12 numeric digits
     */
    public const NIC_REGEX = '/^([0-9]{9}[VX]|[0-9]{12})$/';

    /**
     * Normalize an NIC string:
     * - Trims surrounding whitespace
     * - Uppercases terminal letter ('v'/'x' -> 'V'/'X')
     * - Removes internal hyphens or spaces if accidentally typed
     *
     * @param string|null $nic
     * @return string|null
     */
    public static function normalize(?string $nic): ?string
    {
        if ($nic === null) {
            return null;
        }

        $cleaned = trim($nic);
        if ($cleaned === '') {
            return null;
        }

        // Remove accidental spaces or hyphens
        $cleaned = str_replace([' ', '-'], '', $cleaned);
        $cleaned = strtoupper($cleaned);

        return $cleaned;
    }

    /**
     * Check if the NIC is structurally valid according to Sri Lankan standards.
     *
     * @param string|null $nic
     * @return bool
     */
    public static function isValid(?string $nic): bool
    {
        $normalized = self::normalize($nic);
        if ($normalized === null) {
            return false;
        }

        return (bool) preg_match(self::NIC_REGEX, $normalized);
    }

    /**
     * Extract the 4-digit birth year from a valid Sri Lankan NIC.
     *
     * @param string|null $nic
     * @return int|null
     */
    public static function extractBirthYear(?string $nic): ?int
    {
        $normalized = self::normalize($nic);
        if (! self::isValid($normalized)) {
            return null;
        }

        if (strlen($normalized) === 10) {
            // Old format: First 2 digits represent the year (e.g., 95 -> 1995, 02 -> 2002)
            $twoDigitYear = (int) substr($normalized, 0, 2);
            // Conventional cutoff: >= 20 is 1900s, < 20 is 2000s
            $century = ($twoDigitYear >= 20) ? 1900 : 2000;
            return $century + $twoDigitYear;
        }

        if (strlen($normalized) === 12) {
            // New format: First 4 digits represent the full year (e.g., 1995)
            return (int) substr($normalized, 0, 4);
        }

        return null;
    }
}
