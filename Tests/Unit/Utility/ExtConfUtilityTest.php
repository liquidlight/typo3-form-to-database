<?php

declare(strict_types=1);

namespace LiquidLight\FormToDatabase\Test\Unit\Utility;

use LiquidLight\FormToDatabase\Domain\Finishers\FormToDatabaseFinisher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ExtConfUtilityTest extends UnitTestCase
{
    /**
     * @return \Generator<string, array{
     *     additionalExcludeFields: string,
     *     expected: list<string>
     * }>
     */
    public static function getExcludeFieldsDataProvider(): \Generator
    {
        yield 'Empty setting returns the built-in list' => [
            'additionalExcludeFields' => '',
            'expected' => FormToDatabaseFinisher::EXCLUDE_FIELDS,
        ];

        yield 'Single type is added' => [
            'additionalExcludeFields' => 'Recaptcha',
            'expected' => [...FormToDatabaseFinisher::EXCLUDE_FIELDS, 'Recaptcha'],
        ];

        yield 'Several types are trimmed and empty entries ignored' => [
            'additionalExcludeFields' => ' Recaptcha , ,AltchaField ,',
            'expected' => [...FormToDatabaseFinisher::EXCLUDE_FIELDS, 'Recaptcha', 'AltchaField'],
        ];

        yield 'Built-in types are not duplicated' => [
            'additionalExcludeFields' => 'Honeypot,Recaptcha',
            'expected' => [...FormToDatabaseFinisher::EXCLUDE_FIELDS, 'Recaptcha'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('getExcludeFieldsDataProvider')]
    public function getExcludeFieldsAddsConfiguredTypesToTheBuiltInList(string $additionalExcludeFields, array $expected): void
    {
        $subject = ExtConfUtilityTestHelper::create(['additionalExcludeFields' => $additionalExcludeFields]);

        self::assertSame($expected, $subject->getExcludeFields());
    }

    #[Test]
    public function getExcludeFieldsReturnsTheBuiltInListWhenTheSettingIsMissing(): void
    {
        $subject = ExtConfUtilityTestHelper::create([]);

        self::assertSame(FormToDatabaseFinisher::EXCLUDE_FIELDS, $subject->getExcludeFields());
    }
}
