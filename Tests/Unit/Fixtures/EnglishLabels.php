<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Fixtures;

use Ochorocho\PackageManager\Service\Labels;

/**
 * Reads the language file directly, so tests notice missing labels
 */
final class EnglishLabels extends Labels
{
    public function __construct() {}

    public function get(string $identifier, string|int ...$arguments): string
    {
        $xliff = simplexml_load_file(__DIR__ . '/../../../Resources/Private/Language/module.xlf');
        foreach ($xliff->file->body->{'trans-unit'} ?? [] as $unit) {
            if ((string)$unit['id'] === $identifier) {
                return vsprintf((string)$unit->source, array_values($arguments));
            }
        }
        throw new \LogicException('Missing label: ' . $identifier, 1798318006);
    }
}
