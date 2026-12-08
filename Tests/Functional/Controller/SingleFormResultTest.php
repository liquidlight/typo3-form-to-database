<?php

declare(strict_types=1);

namespace LiquidLight\FormToDatabase\Test\Functional\Controller;

use LiquidLight\FormToDatabase\Exception\FormResultNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Core\Bootstrap;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The editor (backend user 1) has a web mount on site one only.
 *
 * Submission 1: form "contact" on site one
 * Submission 2: form "contact" on site two
 * Submission 3: form "application", which is only used on site two
 */
#[IgnoreDeprecations]
final class SingleFormResultTest extends FunctionalTestCase
{
    private const EDITOR_OF_SITE_ONE = 1;
    private const ADMIN = 2;

    protected array $testExtensionsToLoad = [
        'liquidlight/typo3-form-to-database',
    ];

    protected array $coreExtensionsToLoad = [
        'typo3/cms-form',
    ];

    protected array $pathsToProvideInTestInstance = [
        'typo3conf/ext/form_to_database/Tests/Functional/Controller/Fixtures/fileadmin/' => 'fileadmin',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/resultsOfTwoSites.csv');
        $this->writeSite('site-one', 1);
        $this->writeSite('site-two', 2);
    }

    #[Test]
    public function resultOfTheListIsShown(): void
    {
        $response = $this->callModule(self::EDITOR_OF_SITE_ONE, ['action' => 'result', 'uid' => '1']);

        self::assertStringContainsString('Alice from site one', (string)$response->getBody());
    }

    #[Test]
    public function resultOfTheListIsDeleted(): void
    {
        $this->callModule(self::EDITOR_OF_SITE_ONE, ['action' => 'deleteFormResult', 'formResult' => '1']);

        self::assertSame([2, 3], $this->findSubmissionUids());
    }

    #[Test]
    public function adminSeesResultsOfAllSites(): void
    {
        $response = $this->callModule(self::ADMIN, ['action' => 'result', 'uid' => '2']);

        self::assertStringContainsString('Bob from site two', (string)$response->getBody());
    }

    public static function submissionsOfSiteTwo(): \Generator
    {
        yield 'form used on both sites' => ['uid' => '2'];
        yield 'form only used on site two' => ['uid' => '3'];
    }

    #[Test]
    #[DataProvider('submissionsOfSiteTwo')]
    public function resultNotInTheListIsNotFound(string $uid): void
    {
        $this->expectException(FormResultNotFoundException::class);

        $this->callModule(self::EDITOR_OF_SITE_ONE, ['action' => 'result', 'uid' => $uid]);
    }

    #[Test]
    #[DataProvider('submissionsOfSiteTwo')]
    public function pdfOfResultNotInTheListIsNotFound(string $uid): void
    {
        $this->expectException(FormResultNotFoundException::class);

        $this->callModule(self::EDITOR_OF_SITE_ONE, ['action' => 'downloadResultPdf', 'uid' => $uid]);
    }

    #[Test]
    #[DataProvider('submissionsOfSiteTwo')]
    public function resultNotInTheListIsKept(string $uid): void
    {
        try {
            $this->callModule(self::EDITOR_OF_SITE_ONE, ['action' => 'deleteFormResult', 'formResult' => $uid]);
        } catch (FormResultNotFoundException) {
        }

        self::assertSame([1, 2, 3], $this->findSubmissionUids());
    }

    #[Test]
    public function deleteAllRemovesTheResultsOfTheList(): void
    {
        $this->callModule(self::EDITOR_OF_SITE_ONE, [
            'action' => 'deleteAllFormResult',
            'formPersistenceIdentifier' => '1:/form_definitions/contact.form.yaml',
        ]);

        self::assertSame([2, 3], $this->findSubmissionUids());
    }

    /**
     * @param array<string, string> $parameters
     */
    private function callModule(int $backendUserUid, array $parameters): ResponseInterface
    {
        $backendUser = $this->setUpBackendUser($backendUserUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);

        $parameters['controller'] = 'FormResults';
        $request = new ServerRequest('https://example.com/typo3/module/web/FormToDatabaseFormresults', 'GET');
        $request = $request
            ->withQueryParams($parameters)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request))
            ->withAttribute('route', $this->get(Router::class)->getRoute('web_FormToDatabaseFormresults'))
            ->withAttribute(
                'module',
                $this->get(ModuleProvider::class)->getModule('web_FormToDatabaseFormresults', $backendUser)
            );
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->get(Bootstrap::class)->handleBackendRequest($request);
    }

    private function writeSite(string $identifier, int $rootPageId): void
    {
        $path = Environment::getConfigPath() . '/sites/' . $identifier;
        GeneralUtility::mkdir_deep($path);
        file_put_contents($path . '/config.yaml', Yaml::dump([
            'rootPageId' => $rootPageId,
            'base' => 'https://' . $identifier . '.example.com/',
            'languages' => [
                [
                    'languageId' => 0,
                    'title' => 'English',
                    'locale' => 'en_GB.UTF-8',
                    'base' => '/',
                ],
            ],
        ]));
    }

    /**
     * @return list<int>
     */
    private function findSubmissionUids(): array
    {
        $result = $this->getConnectionPool()
            ->getQueryBuilderForTable('tx_formtodatabase_domain_model_formresult')
            ->select('uid')
            ->from('tx_formtodatabase_domain_model_formresult')
            ->orderBy('uid')
            ->executeQuery();
        $uids = [];
        while ($row = $result->fetchAssociative()) {
            $uids[] = (int)$row['uid'];
        }

        return $uids;
    }
}
