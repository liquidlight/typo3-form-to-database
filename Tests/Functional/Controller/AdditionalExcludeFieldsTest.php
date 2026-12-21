<?php

declare(strict_types=1);

namespace LiquidLight\FormToDatabase\Test\Functional\Controller;

use LiquidLight\FormToDatabase\Controller\FormResultsController;
use LiquidLight\FormToDatabase\Test\Functional\SiteBasedTestTrait;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Field types listed in the "additionalExcludeFields" extension setting are
 * left out of the export, also for results saved before they were excluded
 */
final class AdditionalExcludeFieldsTest extends FunctionalTestCase
{
    use SiteBasedTestTrait;

    protected const LANGUAGE_PRESETS = [
        'en' => [
            'id' => 0,
            'title' => 'TYPO3 Form Save To Database',
            'locale' => 'en_GB',
            'flag' => 'en',
        ],
    ];

    protected array $testExtensionsToLoad = [
        'liquidlight/typo3-form-to-database',
    ];

    protected array $pathsToProvideInTestInstance = [
        'typo3conf/ext/form_to_database/Tests/Functional/Controller/Fixtures/fileadmin/' => 'fileadmin',
    ];

    protected array $coreExtensionsToLoad = [
        'typo3/cms-form',
    ];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'form_to_database' => [
                'additionalExcludeFields' => 'Hidden',
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/resultsBasicSetup.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/resultsWithCaptchaField.csv');

        $site = $this->buildSiteConfiguration(
            1,
            'https://localhost/'
        );

        $site['dependencies'] = [
            'liquidlight/form-to-database-test',
            'liquidlight/typo3-form-to-database',
        ];
        $this->writeSiteConfiguration(
            'test-base',
            $site,
            ['en' => $this->buildLanguageConfiguration('en', '/')]
        );

        $backendUser = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    #[Test]
    public function csvExportLeavesOutAdditionallyExcludedFieldTypes(): void
    {
        $form = '1:/form_definitions/captchaform.form.yaml';

        $extbaseRequestParameters = (new ExtbaseRequestParameters(FormResultsController::class))
            ->setPluginName('web_FormToDatabaseFormresults')
            ->setArgument('formPersistenceIdentifier', $form);
        $route = (new Route('web_FormToDatabaseFormresults', []));
        $serverRequest = (new ServerRequest('https://localhost/typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('extbase', $extbaseRequestParameters)
            ->withAttribute('route', $route)
            ->withQueryParams([
                'formPersistenceIdentifier' => $form,
                'tx_formtodatabase_formresults' => [
                    'action' => 'downloadCsv',
                    'controller' => 'FormResults',
                ],
            ]);
        $GLOBALS['TYPO3_REQUEST'] = $serverRequest;

        $extbaseRequest = (new Request($serverRequest))
            ->withControllerActionName('downloadCsv')
            ->withAttribute('formPersistenceIdentifier', $form);

        /** @var FormResultsController $controller */
        $controller = GeneralUtility::makeInstance(FormResultsController::class);
        $response = $controller->processRequest($extbaseRequest);

        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();

        self::assertEquals(200, $response->getStatusCode());
        self::assertEquals(
            '﻿"Date/Time","Full name","City"
"2023-11-07 16:37","John Doe","New York"',
            $body
        );
    }
}
