<?php

declare(strict_types=1);

namespace LiquidLight\FormToDatabase\Test\Unit\Utility;

use LiquidLight\FormToDatabase\Utility\ExtConfUtility;

/**
 * Builds an ExtConfUtility with a given configuration, without reading the
 * extension configuration of a TYPO3 instance
 */
final class ExtConfUtilityTestHelper
{
    /**
     * @param array<string, mixed> $extConf
     */
    public static function create(array $extConf): ExtConfUtility
    {
        $subject = new ExtConfUtility();
        (new \ReflectionProperty(ExtConfUtility::class, 'extConf'))->setValue($subject, $extConf);

        return $subject;
    }
}
