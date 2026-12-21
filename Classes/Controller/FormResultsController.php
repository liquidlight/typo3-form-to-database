<?php

declare(strict_types=1);

/**
 * This file is part of the "form_to_database" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace LiquidLight\FormToDatabase\Controller;

use Doctrine\DBAL\Exception;
use LiquidLight\FormToDatabase\Domain\Model\FormResult;
use LiquidLight\FormToDatabase\Domain\Repository\FormResultRepository;
use LiquidLight\FormToDatabase\Event\FormResultDeleteFormResultActionEvent;
use LiquidLight\FormToDatabase\Event\FormResultDownloadCSVActionEvent;
use LiquidLight\FormToDatabase\Event\FormResultShowActionEvent;
use LiquidLight\FormToDatabase\Event\FormResultSingleResultActionEvent;
use LiquidLight\FormToDatabase\Exception\FileWriteNotPossibleException;
use LiquidLight\FormToDatabase\Exception\FormResultNotFoundException;
use LiquidLight\FormToDatabase\Exception\MpdfNotLoadedException;
use LiquidLight\FormToDatabase\Exception\ResourceIsNotCreatableException;
use LiquidLight\FormToDatabase\Helpers\MiscHelper;
use LiquidLight\FormToDatabase\Service\FormResultDatabaseService;
use LiquidLight\FormToDatabase\Utility\ExtConfUtility;
use LiquidLight\FormToDatabase\Utility\FormDefinitionUtility;
use LiquidLight\FormToDatabase\Utility\FormPersistenceIdentifierUtility;
use LiquidLight\FormToDatabase\Utility\FormValueUtility;
use LiquidLight\FormToDatabase\Utility\PdfUtility;
use Mpdf\Mpdf;
use Mpdf\MpdfException;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Messaging\FlashMessageQueue;
use TYPO3\CMS\Core\Pagination\ArrayPaginator;
use TYPO3\CMS\Core\Pagination\SimplePagination;
use TYPO3\CMS\Core\Resource\Driver\LocalDriver;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Filter\FileExtensionFilter;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\Exception\IllegalObjectTypeException;
use TYPO3\CMS\Extbase\Persistence\Exception\InvalidQueryException;
use TYPO3\CMS\Extbase\Persistence\Exception\UnknownObjectException;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Form\Controller\FormManagerController;
use TYPO3\CMS\Form\Domain\Configuration\Exception\PrototypeNotFoundException;
use TYPO3\CMS\Form\Domain\DTO\SearchCriteria;
use TYPO3\CMS\Form\Domain\Exception\RenderingException;
use TYPO3\CMS\Form\Domain\Exception\TypeDefinitionNotFoundException;
use TYPO3\CMS\Form\Domain\Exception\TypeDefinitionNotValidException;
use TYPO3\CMS\Form\Domain\Factory\ArrayFormFactory;
use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use TYPO3\CMS\Form\Domain\Model\FormElements\AbstractFormElement;
use TYPO3\CMS\Form\Mvc\Persistence\FormPersistenceManagerInterface;
use TYPO3\CMS\Form\Slot\FilePersistenceSlot;
use TYPO3\CMS\Form\Storage\FileMountStorageAdapter;

/**
 * Class FormResultsController
 */
#[AsController]
class FormResultsController extends FormManagerController
{
    /**
     * CSV Linebreak
     */
    protected const CSV_LINEBREAK = "\n";

    /**
     * CSV Text Enclosure
     */
    protected const CSV_ENCLOSURE = '"';

    public const defaultNumberOfColumnsInListView = 4;

    protected const DATABASE_STORAGE_TABLE = 'form_definition';

    protected ExtConfUtility $extConfUtility;

    protected FormResultRepository $formResultRepository;

    protected BackendUserAuthentication $BEUser;

    protected FormResultDatabaseService $formResultDatabaseService;

    protected ModuleTemplate $moduleTemplate;

    protected FileMountStorageAdapter $fileMountStorageAdapter;

    protected PersistenceManagerInterface $persistenceManager;

    /**
     * Injects the FormResultRepository
     */
    public function injectFormResultRepository(FormResultRepository $formResultRepository): void
    {
        $this->formResultRepository = $formResultRepository;
    }

    /**
     * Injects the PersistenceManagerInterface
     *
     * Backend module actions (unlike frontend Extbase plugins dispatched via
     * TYPO3\CMS\Extbase\Core\Bootstrap::run()) are not followed by an automatic persistAll() —
     * confirmed by finding no such call anywhere in cms-backend or cms-core. Every action that
     * mutates and expects the change to survive the request must flush explicitly.
     */
    public function injectPersistenceManager(PersistenceManagerInterface $persistenceManager): void
    {
        $this->persistenceManager = $persistenceManager;
    }

    /**
     * Injects the FileMountStorageAdapter
     *
     * getAccessibleFormStorageFolders() moved here from FormPersistenceManagerInterface in TYPO3 v14
     * (the generic facade no longer exposes file-mount-specific capabilities).
     */
    public function injectFileMountStorageAdapter(FileMountStorageAdapter $fileMountStorageAdapter): void
    {
        $this->fileMountStorageAdapter = $fileMountStorageAdapter;
    }

    /**
     * Injects the FormResultDatabaseService
     */
    public function injectFormResultDatabaseService(FormResultDatabaseService $formResultDatabaseService): void
    {
        $this->formResultDatabaseService = $formResultDatabaseService;
    }

    /**
     * Injects the ExtConfUtility
     */
    public function injectExtConfUtility(ExtConfUtility $extConfUtility): void
    {
        $this->extConfUtility = $extConfUtility;
    }

    protected function initializeAction(): void
    {
        $this->BEUser = $GLOBALS['BE_USER'];
    }

    /**
     * Displays the Form Overview
     *
     * @param int $page
     * @param string $searchTerm
     * @return ResponseInterface
     * @throws Exception
     * @internal
     */
    public function indexAction(int $page = 1, string $searchTerm = '', string $orderField = '', ?string $orderDirection = null): ResponseInterface
    {
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);

        // 'name' and 'storageLocation' are FormMetadata properties, so listForms()'s
        // own SearchCriteria handles searching/sorting on them natively. 'maxCrDate'
        // and 'numberOfResults' are computed below (not part of FormMetadata), so
        // they're sorted here in PHP once known.
        $nativeSortFields = ['name', 'storageLocation'];
        $availableFormDefinitions = $this->getFormToDatabaseFormDefinitions(
            $this->getFormSettings(),
            $searchTerm,
            in_array($orderField, $nativeSortFields, true) ? $orderField : '',
            $orderDirection
        );

        $this->registerDocheaderButtons();
        $this->enrichFormDefinitionsWithHighestCrDate($availableFormDefinitions);

        if (in_array($orderField, ['maxCrDate', 'numberOfResults'], true)) {
            $direction = $orderDirection === 'desc' ? -1 : 1;
            $sortField = $orderField;
            usort(
                $availableFormDefinitions,
                static fn(array $a, array $b): int => (($a[$sortField] ?? null) <=> ($b[$sortField] ?? null)) * $direction
            );
        }

        $assignedValues = $this->getDefaultValuesForAssignment();
        $assignedValues['forms'] = $availableFormDefinitions;
        $assignedValues['searchKey'] = $searchTerm;
        $assignedValues['orderField'] = $orderField;
        $assignedValues['orderDirection'] = $orderDirection;
        $assignedValues['deletedForms'] = $this->getDeletedFormDefinitions($availableFormDefinitions);

        $this->moduleTemplate->assignMultiple($assignedValues);

        $this->moduleTemplate->setModuleName($this->request->getPluginName() . '_' . $this->request->getControllerName());
        $this->moduleTemplate->setFlashMessageQueue($this->getFlashMessageQueue(FlashMessageQueue::NOTIFICATION_QUEUE));

        return $this->moduleTemplate->renderResponse('FormResults/Index');
    }

    /**
     * Shows the results of a form
     *
     * @param string $formPersistenceIdentifier
     * @return ResponseInterface
     * @throws InvalidQueryException
     * @throws RenderingException
     * @throws \JsonException
     */
    public function showAction(string $formPersistenceIdentifier, string $orderField = '', ?string $orderDirection = null): ResponseInterface
    {
        $fieldsWithData = [];
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);

        $currentPage = (int)($this->request->getArguments()['currentPage'] ?? 1);
        $newDataExists = false;
        $languageFile = 'LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:';

        $this->pageRenderer->addCssFile(
            'EXT:form_to_database/Resources/Public/Css/ShowPrintStyles.min.css',
            'stylesheet',
            'print'
        );
        // Needed for the "Delete all" button's t3js-modal-trigger markup below.
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/modal.js');
        // Needed for the "Columns" button, which opens an on-demand-fetched form in a modal.
        $this->pageRenderer->loadJavaScriptModule('@form_to_database/column-settings.js');
        $this->pageRenderer->addInlineLanguageLabelArray([
            'ftd_deleteTitle' => $this->getLanguageService()->sL($languageFile . 'show.buttons.delete.title'),
            'ftd_deleteDescription' => $this->getLanguageService()->sL($languageFile . 'show.buttons.delete.description'),
        ]);

        $formResults = $this->formResultRepository->findByFormPersistenceIdentifier($formPersistenceIdentifier);
        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier, true);
        $formRenderables = $this->getFormRenderables($formDefinition);
        $lastView = $this->getCurrentBEUserLastViewTime($formDefinition);
        //Find if any new data exists
        if ($lastView) {
            foreach ($formResults as $formResult) {
                if ($formResult->getCrdate() > new \DateTime("@$lastView")) {
                    $newDataExists = true;
                }
            }
        }

        /** @var FormResult $formResult */
        foreach ($formResults as $formResult) {
            foreach ($formDefinition->getRenderingOptions()['fieldState'] ?? [] as $fieldIdentifier => $_) {
                if (!empty(FormValueUtility::findValuesByIdentifier($formResult->getResultAsArray(), $fieldIdentifier))) {
                    $fieldsWithData[$fieldIdentifier] = 1;
                }
            }
        }

        $fieldsWithNoData = array_diff_key(array_fill_keys(array_keys($formDefinition->getRenderingOptions()['fieldState'] ?? []), 1), $fieldsWithData);

        $this->eventDispatcher->dispatch(
            new FormResultShowActionEvent(
                $formPersistenceIdentifier,
                $formResults,
                $formDefinition,
                $formRenderables
            )
        );

        /** @var FormResult[] $formResultsArray */
        $formResultsArray = $formResults->toArray();
        if ($orderField === 'crdate') {
            $direction = $orderDirection === 'desc' ? -1 : 1;
            usort(
                $formResultsArray,
                static fn(FormResult $a, FormResult $b): int => ($a->getCrdate() <=> $b->getCrdate()) * $direction
            );
        }

        $paginator = new ArrayPaginator($formResultsArray, $currentPage, 20);
        $pagination = new SimplePagination($paginator);

        $this->registerDocheaderButtons($formPersistenceIdentifier, $formResults->count() > 0);
        $assignedValues = array_merge(
            $this->getDefaultValuesForAssignment(),
            [
                'formResults' => $formResults,
                'formDefinition' => $formDefinition,
                'formRenderables' => $formRenderables,
                'formPersistenceIdentifier' => $formPersistenceIdentifier,
                'orderField' => $orderField,
                'orderDirection' => $orderDirection,
                'newDataExists' => $newDataExists,
                'lastView' => $lastView,
                'paginator' => $paginator,
                'pagination' => $pagination,
                'fieldsWithData' => $fieldsWithData,
                'fieldsWithNoData' => $fieldsWithNoData,
                'extConfig' => $this->extConfUtility->getFullConfig(),
            ]
        );
        $this->moduleTemplate->assignMultiple($assignedValues);

        // For current formDefinition, add/replace lastView timestamp to uc with current time
        $this->BEUser->uc['tx_formtodatabase']['lastView'][$formDefinition->getIdentifier()] = time();
        $this->BEUser->writeUC();

        return $this->moduleTemplate->renderResponse('FormResults/Show');
    }

    /**
     * Renders the "column settings" form as a bare fragment, loaded on demand into a
     * modal via the `t3js-modal-trigger` `data-url` convention (see Show/Results.html).
     */
    public function itemListSelectAction(string $formPersistenceIdentifier): ResponseInterface
    {
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $this->moduleTemplate->getDocHeaderComponent()->disable();

        $fieldsWithData = [];
        $formResults = $this->formResultRepository->findByFormPersistenceIdentifier($formPersistenceIdentifier);
        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier, true);
        $formRenderables = $this->getFormRenderables($formDefinition);

        /** @var FormResult $formResult */
        foreach ($formResults as $formResult) {
            foreach ($formDefinition->getRenderingOptions()['fieldState'] ?? [] as $fieldIdentifier => $_) {
                if (!empty(FormValueUtility::findValuesByIdentifier($formResult->getResultAsArray(), $fieldIdentifier))) {
                    $fieldsWithData[$fieldIdentifier] = 1;
                }
            }
        }
        $fieldsWithNoData = array_diff_key(array_fill_keys(array_keys($formDefinition->getRenderingOptions()['fieldState'] ?? []), 1), $fieldsWithData);

        $this->moduleTemplate->assignMultiple([
            'formPersistenceIdentifier' => $formPersistenceIdentifier,
            'formRenderables' => $formRenderables,
            'fieldsWithData' => $fieldsWithData,
            'fieldsWithNoData' => $fieldsWithNoData,
        ]);

        return $this->moduleTemplate->renderResponse('FormResults/ItemListSelect');
    }

    /**
     * Shows the results of a form
     */
    public function resultAction(int $uid): ResponseInterface
    {
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);

        $variables = $this->getSingleResultProperties($uid);
        $this->moduleTemplate->assignMultiple($variables);

        $this->registerDocheaderButtons($variables['formPersistenceIdentifier']);

        return $this->moduleTemplate->renderResponse('FormResults/Result');
    }

    /**
     * @throws MpdfException
     * @throws MpdfNotLoadedException
     * @throws ResourceIsNotCreatableException
     * @throws FileWriteNotPossibleException
     */
    public function downloadResultPdfAction(int $uid): ResponseInterface
    {
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);

        if (!class_exists(Mpdf::class)) {
            return $this->htmlResponse('');
        }

        $excludeFields = array_diff($this->extConfUtility->getExcludeFields(), ['GridRow', 'SummaryPage', 'Page']);
        $variables = $this->getSingleResultProperties($uid, $excludeFields);
        $this->moduleTemplate->assignMultiple($variables);

        if ((int)($this->settings['pdf']['disable'] ?? 0) === 1) {
            $this->moduleTemplate->getDocHeaderComponent()->disable();
            return $this->moduleTemplate->renderResponse('FormResults/DownloadResultPdf');
        }

        $pdfUtility = GeneralUtility::makeInstance(PdfUtility::class, $this->settings['pdf'] ?? []);
        ['fileResource' => $fileResource, 'fileLength' => $fileLength] = $pdfUtility->generatePdf(
            $this->moduleTemplate->render('FormResults/DownloadResultPdf')
        );

        $fileName = $variables['formDefinition']->getIdentifier() . '-' . $variables['formResult']->getCrDate()->format('U') . '.pdf';

        $destination = ($this->settings['pdf']['disposition'] ?? 'attachment') === 'attachment' ? 'attachment' : 'inline';

        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Content-Length', (string)$fileLength)
            ->withHeader('Content-Disposition', $destination . '; filename="' . $fileName . '"')
            ->withBody((new StreamFactory())->createStreamFromResource($fileResource));
    }

    /**
     * Downloads the current results list as CSV
     *
     * @throws \Exception
     * @todo Add more charsets?
     */
    public function downloadCsvAction(): ResponseInterface
    {
        $charset = 'UTF-8';
        $formPersistenceIdentifier = $this->request->getArgument('formPersistenceIdentifier');
        $filtered = $this->request->hasArgument('filtered') === true && $this->request->getArgument('filtered') === '1';

        $csvContent = "\xEF\xBB\xBF" . $this->getCsvContent($formPersistenceIdentifier, $filtered);

        return $this->responseFactory
            ->createResponse()
            ->withHeader(
                'Content-Type',
                sprintf('text/csv; charset=%s', $charset)
            )
            ->withHeader(
                'Content-Disposition',
                sprintf('attachment; filename="%s";', $this->getCsvFileName($formPersistenceIdentifier))
            )
            ->withHeader(
                'Content-Length',
                (string)strlen($csvContent)
            )
            ->withBody($this->streamFactory->createStream((string)($csvContent)));

    }

    /**
     * Deletes a form result and forwards to the show action
     *
     * @throws IllegalObjectTypeException
     * @throws RenderingException
     */
    public function deleteFormResultAction(FormResult $formResult): ResponseInterface
    {
        $formResult = $this->getFormResult((int)$formResult->getUid());
        $formPersistenceIdentifier = $formResult->getFormPersistenceIdentifier();
        $this->formResultRepository->remove($formResult);
        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier);

        $this->eventDispatcher->dispatch(
            new FormResultDeleteFormResultActionEvent(
                $formPersistenceIdentifier,
                $formResult,
                $formDefinition,
                $this->getFormRenderables($formDefinition)
            )
        );

        // Backend module actions get no automatic persistAll() after dispatch (unlike frontend
        // Extbase plugins) — without this, remove() only marks the object in memory and the
        // deletion never reaches the database.
        $this->persistenceManager->persistAll();

        return new RedirectResponse($this->uriBuilder->uriFor(
            'show',
            ['formPersistenceIdentifier' => $formPersistenceIdentifier]
        ));
    }

    /**
     * Deletes all form results and forwards to the show action
     *
     * @throws IllegalObjectTypeException
     * @throws RenderingException
     */
    public function deleteAllFormResultAction(string $formPersistenceIdentifier): ResponseInterface
    {
        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier);

        $formResults = $this->formResultRepository->findByFormPersistenceIdentifier($formPersistenceIdentifier);

        /** @var FormResult $formResult */
        foreach ($formResults as $formResult) {
            $this->formResultRepository->remove($formResult);
            $this->eventDispatcher->dispatch(
                new FormResultDeleteFormResultActionEvent(
                    $formPersistenceIdentifier,
                    $formResult,
                    $formDefinition,
                    $this->getFormRenderables($formDefinition)
                )
            );
        }

        // Backend module actions get no automatic persistAll() after dispatch (unlike frontend
        // Extbase plugins) — without this, remove() only marks the objects in memory and the
        // deletions never reach the database.
        $this->persistenceManager->persistAll();

        return new RedirectResponse($this->uriBuilder->uriFor(
            'show',
            ['formPersistenceIdentifier' => $formPersistenceIdentifier]
        ));
    }

    /**
     * @throws IllegalObjectTypeException
     * @throws UnknownObjectException
     */
    public function unDeleteFormDefinitionAction(string $formDefinitionPath, string $formIdentifier): RedirectResponse
    {
        if (FormPersistenceIdentifierUtility::isDatabaseStored($formDefinitionPath)) {
            $this->restoreDatabaseStoredFormDefinition((int)$formDefinitionPath);

            return new RedirectResponse($this->uriBuilder->uriFor('index'));
        }

        /** @var ResourceFactory $resourceFactory */
        $resourceFactory = GeneralUtility::makeInstance(ResourceFactory::class);

        /** @var File $file */
        $file = $resourceFactory->getFileObjectFromCombinedIdentifier($formDefinitionPath);

        if ($file !== null) {
            $filename = "{$formIdentifier}.form.yaml";

            // Must allow the actual move *target* identifier ("{$formIdentifier}.form.yaml" in the
            // same folder), not a transformation of the source path — FilePersistenceSlot::
            // onPreFileMove() checks the destination identifier it's about to write.
            /** @var FilePersistenceSlot $formPersistenceSlot */
            $formPersistenceSlot = GeneralUtility::makeInstance(FilePersistenceSlot::class);
            $formPersistenceSlot->allowInvocation(
                FilePersistenceSlot::COMMAND_FILE_MOVE,
                $file->getParentFolder()->getCombinedIdentifier() . $filename
            );

            // @todo add to phpstan baseline, as this error is core made
            $newCombinedIdentifier = $file->moveTo($file->getParentFolder(), $filename)->getCombinedIdentifier();
            // TYPO3 v14's Extbase Repository dropped magic findBy<PropertyName>() methods
            // entirely (no __call() fallback); the explicit array-based findBy() is required.
            $results = $this->formResultRepository->findBy(['formIdentifier' => $formIdentifier]);
            /** @var FormResult $result */
            foreach ($results as $result) {
                $result->setFormPersistenceIdentifier($newCombinedIdentifier);
                $this->formResultRepository->update($result);
            }

            // Backend module actions get no automatic persistAll() after dispatch (unlike frontend
            // Extbase plugins) — without this, update() only marks the objects in memory and the
            // re-pointed identifier never reaches the database.
            $this->persistenceManager->persistAll();
        }

        return new RedirectResponse($this->uriBuilder->uriFor(
            'index'
        ));
    }

    /**
     * @throws \RuntimeException
     */
    private function restoreDatabaseStoredFormDefinition(int $uid): void
    {
        if (!$this->getBackendUser()->check('tables_modify', self::DATABASE_STORAGE_TABLE)) {
            throw new \RuntimeException(
                sprintf('Restoring form definition "%d" is not allowed: missing modify access to "%s"', $uid, self::DATABASE_STORAGE_TABLE),
                1751500000
            );
        }

        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::DATABASE_STORAGE_TABLE);
        $queryBuilder->getRestrictions()->removeByType(DeletedRestriction::class);
        $queryBuilder->update(self::DATABASE_STORAGE_TABLE)
            ->set('deleted', 0)
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT))
            )
            ->executeStatement();
    }

    /**
     * @param array<string, string> $field Selected columns; empty when all columns are deselected,
     *                                      since unchecked checkboxes are not submitted at all
     */
    public function updateItemListSelectAction(string $formPersistenceIdentifier = '', array $field = []): RedirectResponse
    {
        if ($formPersistenceIdentifier === '') {
            return new RedirectResponse($this->uriBuilder->uriFor('index'));
        }

        $formDefinition = $this->getFormDefinition($formPersistenceIdentifier);
        /** @var FormDefinitionUtility $formDefinitionUtility */
        $formDefinitionUtility = GeneralUtility::makeInstance(FormDefinitionUtility::class);
        $formDefinitionUtility->addFieldStateIfDoesNotExist($formDefinition);

        $this->BEUser->uc['tx_formtodatabase']['listViewStates'][$formDefinition['identifier']] = $field;
        $this->BEUser->writeUC();

        return new RedirectResponse($this->uriBuilder->uriFor(
            'show',
            ['formPersistenceIdentifier' => $formPersistenceIdentifier]
        ));
    }

    /**
     * List all formDefinitions which can be loaded form persistence manager.
     * Enrich this data by the number of results.
     *
     * @param array{
     *     persistenceManager: array{
     *         allowedFileMounts: string[]
     *     }
     * } $formSettings
     * @param string $searchTerm
     * @return array<array-key, array{
     *     persistenceIdentifier: string,
     *     numberOfResults: int,
     *     name: string,
     *     identifier: string
     * }>
     */
    protected function getFormToDatabaseFormDefinitions(array $formSettings, string $searchTerm = '', string $orderField = '', ?string $orderDirection = null): array
    {
        $formResults = $this->formResultDatabaseService->getAllFormResultsForPersistenceIdentifier();
        $availableFormDefinitions = [];
        $searchCriteria = new SearchCriteria(
            searchTerm: $searchTerm !== '' ? $searchTerm : null,
            orderField: $orderField !== '' ? $orderField : null,
            orderDirection: $orderDirection,
        );
        // TYPO3 v14's listForms() returns FormMetadata objects (not arrays); toArray()
        // gives back the array shape the rest of this method (and its callers) rely on.
        foreach ($this->formPersistenceManager->listForms($formSettings, $searchCriteria) as $formMetadata) {
            $formDefinition = $formMetadata->toArray();
            // TYPO3 v14 dropped the $formSettings parameter from load() entirely
            // (persisted separately internally) — identifier-only call in BE usages.
            $form = $this->formPersistenceManager->load($formDefinition['persistenceIdentifier']);
            $finisherInVariant = false;
            if (isset($form['variants'])) {
                foreach ($form['variants'] as $variant) {
                    if (
                        !empty($variant['finishers']) &&
                        in_array('FormToDatabase', array_column($variant['finishers'], 'identifier'), true)
                    ) {
                        $finisherInVariant = true;
                        break;
                    }
                }
            }
            if (
                (
                    !empty($form['finishers']) &&
                    in_array('FormToDatabase', array_column($form['finishers'], 'identifier'), true)
                ) ||
                $finisherInVariant
            ) {
                $formDefinition['numberOfResults'] = $formResults[$formDefinition['persistenceIdentifier']] ?? 0;
                $availableFormDefinitions[] = $formDefinition;
            }
        }
        return $availableFormDefinitions;
    }

    /**
     * List all representations of deleted formDefinitions which can be found in FormResults but not from persistence manager.
     * Enrich this data by a the number of results.
     *
     * @param array<array-key, array{
     *      identifier: string,
     *     persistenceIdentifier?: string
     *  }> $availableFormDefinitions
     * @return array<array-key, array{
     *    persistenceIdentifier: string,
     *     numberOfResults: int
     * }>|array<int, array<string, mixed>>
     * @throws Exception
     */
    protected function getDeletedFormDefinitions(array $availableFormDefinitions): array
    {
        $accessibleDeletedFormDefinitions = [];
        $storageFolders = $this->fileMountStorageAdapter->getAccessibleFormStorageFolders();
        /** @var FileExtensionFilter $filter */
        $filter = GeneralUtility::makeInstance(FileExtensionFilter::class);
        $filter->setAllowedFileExtensions(['deleted']);
        foreach ($storageFolders as $storageFolder) {
            $storageFolder->setFileAndFolderNameFilters([[$filter, 'filterFileList']]);
            $accessibleDeletedFormDefinitions += $storageFolder->getFiles();
        }
        $accessibleDeletedFormDefinitions = array_map(static function ($val): string {
            $val = $val->getCombinedIdentifier();
            return $val;
        }, $accessibleDeletedFormDefinitions, []);
        $persistenceIdentifier = array_column($availableFormDefinitions, 'persistenceIdentifier') ?: [''];

        $webMounts = MiscHelper::getWebMounts();
        //plugins that user currently has access to
        $pluginUids = MiscHelper::getPluginUids($webMounts);
        //site admins
        $siteIdentifiers = MiscHelper::getSiteIdentifiersFromRootPids($webMounts);

        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_formtodatabase_domain_model_formresult');
        $result = $queryBuilder
            ->select('form_persistence_identifier', 'form_identifier')
            ->addSelectLiteral($queryBuilder->expr()->count('form_identifier', 'count'))
            ->from('tx_formtodatabase_domain_model_formresult')
            ->where(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->in(
                        'form_plugin_uid',
                        $queryBuilder->createNamedParameter($pluginUids, Connection::PARAM_STR_ARRAY)
                    ),
                    $queryBuilder->expr()->in(
                        'site_identifier',
                        $queryBuilder->createNamedParameter($siteIdentifiers, Connection::PARAM_STR_ARRAY)
                    ),
                    //Backward compatibility with old data
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->eq('site_identifier', $queryBuilder->createNamedParameter('')),
                        $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT))
                    )
                ),
                $queryBuilder->expr()->notIn(
                    'form_persistence_identifier',
                    $queryBuilder->createNamedParameter($persistenceIdentifier, Connection::PARAM_STR_ARRAY)
                ),
                $queryBuilder->expr()->in(
                    'form_persistence_identifier',
                    $queryBuilder->createNamedParameter($accessibleDeletedFormDefinitions, Connection::PARAM_STR_ARRAY)
                )
            )
            ->groupBy(
                'tx_formtodatabase_domain_model_formresult.form_persistence_identifier',
                'tx_formtodatabase_domain_model_formresult.form_identifier'
            )
            ->executeQuery()
            ->fetchAllAssociative();

        array_walk($result, static function (&$val): void {
            $val['name'] = $val['identifier'] = preg_replace(
                "/.*\/(.*)-([a-z0-9]{13}).form.yaml.deleted/",
                '$1',
                $val['form_persistence_identifier']
            );
            $val['persistenceIdentifier'] = $val['form_persistence_identifier'];
            $val['storageLocation'] = $val['form_persistence_identifier'];
        });

        return array_merge($result, $this->getDeletedDatabaseFormDefinitions($availableFormDefinitions));
    }

    /**
     * Database-storage counterpart to the file-based scan above. form_definition records are
     * soft-deleted by DataHandler (deleted=1) rather than renamed like file-based forms, so the
     * persistence identifier (the record's uid, see TYPO3\CMS\Form\Storage\DatabaseStorageAdapter::supports())
     * never changes on delete.
     *
     * @param array<array-key, array{identifier: string, persistenceIdentifier?: string}> $availableFormDefinitions
     * @return array<int, array<string, mixed>>
     * @throws Exception
     */
    protected function getDeletedDatabaseFormDefinitions(array $availableFormDefinitions): array
    {
        $availablePersistenceIdentifiers = array_column($availableFormDefinitions, 'persistenceIdentifier') ?: [''];

        /** @var QueryBuilder $formResultQueryBuilder */
        $formResultQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_formtodatabase_domain_model_formresult');
        $orphanedResults = $formResultQueryBuilder
            ->select('form_persistence_identifier', 'form_identifier')
            ->addSelectLiteral($formResultQueryBuilder->expr()->count('form_identifier', 'count'))
            ->from('tx_formtodatabase_domain_model_formresult')
            ->where(
                $formResultQueryBuilder->expr()->notIn(
                    'form_persistence_identifier',
                    $formResultQueryBuilder->createNamedParameter($availablePersistenceIdentifiers, Connection::PARAM_STR_ARRAY)
                )
            )
            ->groupBy('form_persistence_identifier', 'form_identifier')
            ->executeQuery()
            ->fetchAllAssociative();

        $databaseStoredOrphans = array_filter(
            $orphanedResults,
            static fn(array $row): bool => FormPersistenceIdentifierUtility::isDatabaseStored($row['form_persistence_identifier'])
        );

        if ($databaseStoredOrphans === []) {
            return [];
        }

        $uids = array_map(static fn(array $row): int => (int)$row['form_persistence_identifier'], $databaseStoredOrphans);

        /** @var QueryBuilder $formDefinitionQueryBuilder */
        $formDefinitionQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::DATABASE_STORAGE_TABLE);
        $formDefinitionQueryBuilder->getRestrictions()->removeByType(DeletedRestriction::class);
        $deletedFormDefinitionRows = $formDefinitionQueryBuilder
            ->select('uid', 'label')
            ->from(self::DATABASE_STORAGE_TABLE)
            ->where(
                $formDefinitionQueryBuilder->expr()->eq('deleted', $formDefinitionQueryBuilder->createNamedParameter(1, Connection::PARAM_INT)),
                $formDefinitionQueryBuilder->expr()->in(
                    'uid',
                    $formDefinitionQueryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)
                )
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $deletedFormDefinitionsByUid = [];
        foreach ($deletedFormDefinitionRows as $row) {
            $deletedFormDefinitionsByUid[(int)$row['uid']] = $row;
        }

        $result = [];
        foreach ($databaseStoredOrphans as $row) {
            $uid = (int)$row['form_persistence_identifier'];
            if (!isset($deletedFormDefinitionsByUid[$uid])) {
                // Orphaned result with no matching soft-deleted form_definition row
                // (e.g. hard-deleted directly by an admin) — nothing to display.
                continue;
            }
            $row['name'] = $row['identifier'] = $deletedFormDefinitionsByUid[$uid]['label'];
            $row['persistenceIdentifier'] = $row['form_persistence_identifier'];
            $row['storageLocation'] = $this->getLanguageService()->sL('LLL:EXT:form/Resources/Private/Language/Database.xlf:formManager.storage.database.label') ?: 'Database';
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Gets a form definition by a persistence form identifier
     *
     * @return array<array-key, mixed>
     * @throws PrototypeNotFoundException
     * @throws TypeDefinitionNotFoundException
     * @throws TypeDefinitionNotValidException
     * @throws \TYPO3\CMS\Form\Exception
     */
    protected function getFormDefinition(
        string $formPersistenceIdentifier,
        bool $useFieldStateDataAsRenderables = false
    ): array {
        $configuration = $this->formPersistenceManager->load($formPersistenceIdentifier);

        $this->hydrateRepeatableFields($configuration);
        $this->enrichFieldStateWithListViewStates($configuration);

        if ($useFieldStateDataAsRenderables) {
            $this->hydrateRenderablesFromFieldState($configuration);
        }

        return $configuration;
    }

    /**
     * hydrateRepeatableFields
     *
     * Creates repeated fields for any fields which could be repeated
     *
     * @param  array<array-key, mixed> $configuration
     */
    protected function hydrateRepeatableFields(array &$configuration): void
    {
        foreach ($configuration['renderables'] as $p => $pages) {
            foreach ($pages['renderables'] ?? [] as $i => $renderable) {
                if (!isset(
                    $renderable['renderables'],
                    $renderable['properties'],
                    $renderable['properties']['maximumCopies']
                )) {
                    continue;
                }

                $childFields = $this->getFieldElements($renderable['renderables']);
                $renderableFields = [];

                for ($x = 0; $x < $renderable['properties']['maximumCopies']; $x++) {
                    foreach ($childFields as $field) {
                        $nestedIdentifier = sprintf('%s.%s.%s', $renderable['identifier'], $x, $field['identifier']);
                        $nestedLabel = sprintf('%s (%s)', $field['label'], ($x + 1));

                        $renderableField = $field;
                        $renderableField['label'] = $nestedLabel;
                        $renderableField['identifier'] = $nestedIdentifier;
                        $renderableFields[] = $renderableField;

                        if (!isset($configuration['renderingOptions']['fieldState'][$field['identifier']])) {
                            continue;
                        }

                        $fieldStateField = $configuration['renderingOptions']['fieldState'][$field['identifier']];
                        $fieldStateField['label'] = $nestedLabel;
                        $fieldStateField['identifier'] = $nestedIdentifier;
                        $configuration['renderingOptions']['fieldState'][$nestedIdentifier] = $fieldStateField;

                        if ($x === ((int)$renderable['properties']['maximumCopies'] - 1)) {
                            unset($configuration['renderingOptions']['fieldState'][$field['identifier']]);
                        }
                    }
                }

                $configuration['renderables'][$p]['renderables'][$i]['renderables'] = $renderableFields;

            }
        }
    }

    /**
     * getFieldElements
     *
     * Flatten any gridrows & fieldsets
     *
     * @param  array<array-key, mixed> $renderables
     * @return array<array-key, mixed>
     */
    protected function getFieldElements(array $renderables): array
    {
        $fields = [];
        foreach ($renderables as $renderable) {
            if (isset($renderable['renderables'])) {
                $fields = array_merge($fields, $this->getFieldElements($renderable['renderables']));
            } else {
                $fields[] = $renderable;
            }
        }
        return $fields;
    }

    /**
     * Replaces the form's renderables with data from the fieldState,
     * while preserving original properties.
     *
     * @param array<array-key, mixed> $configuration The form configuration, passed by reference.
     */
    protected function hydrateRenderablesFromFieldState(array &$configuration): void
    {
        //Ensure that fieldState exists
        /** @var FormDefinitionUtility $formDefinitionUtility */
        $formDefinitionUtility = GeneralUtility::makeInstance(FormDefinitionUtility::class);
        $formDefinitionUtility->addFieldStateIfDoesNotExist($configuration, true);

        // Keep a reference to the original renderables to copy properties from.
        $originalRenderables = $configuration['renderables'][0]['renderables'] ?? [];

        // Use fieldState as the new source for renderables.
        $configuration['renderables'][0]['renderables'] = array_values($configuration['renderingOptions']['fieldState']);
        $configuration['renderables'] = array_intersect_key($configuration['renderables'], [0 => 1]);

        // Create a map of original renderables indexed by identifier for faster lookup.
        $originalRenderablesById = [];
        $this->getOriginalRenderablesById($originalRenderables, $originalRenderablesById);

        //Use properties from the original renderables.
        foreach ($configuration['renderables'][0]['renderables'] as &$fieldState) {
            if (isset($fieldState['identifier'], $originalRenderablesById[$fieldState['identifier']]['properties'])) {
                $fieldState['properties'] = $originalRenderablesById[$fieldState['identifier']]['properties'];
            }
        }

        unset($fieldState);
    }

    /**
     * Create a map of original renderables indexed by identifier for faster lookup.
     *
     * @param array<string, mixed> $originalRenderables The original renderables.
     * @param array<string, mixed> $originalRenderablesById The original renderables indexed by identifier, passed by reference.
     */
    protected function getOriginalRenderablesById(array $originalRenderables, array &$originalRenderablesById): void
    {
        foreach ($originalRenderables as $renderable) {
            if (isset($renderable['identifier'])) {
                $originalRenderablesById[$renderable['identifier']] = $renderable;
            }

            if (isset($renderable['renderables'])) {
                $this->getOriginalRenderablesById($renderable['renderables'], $originalRenderablesById);
            }
        }
    }

    /**
     * Gets a form definition by a persistence form identifier
     *
     * @param string[]|null $excludeFields Defaults to ExtConfUtility::getExcludeFields()
     *
     * @throws PrototypeNotFoundException
     * @throws RenderingException
     * @throws TypeDefinitionNotFoundException
     * @throws TypeDefinitionNotValidException
     * @throws \TYPO3\CMS\Form\Exception
     */
    protected function getFormDefinitionObject(
        string $formPersistenceIdentifier,
        bool $useFieldStateDataAsRenderables = false,
        ?array $excludeFields = null
    ): FormDefinition {
        $excludeFields ??= $this->extConfUtility->getExcludeFields();
        $configuration = $this->getFormDefinition($formPersistenceIdentifier, $useFieldStateDataAsRenderables);

        if (count($excludeFields) > 0 && isset($configuration['renderables']) && !empty($configuration['renderables'])) {
            $this->filterExcludedFormFieldsInConfiguration($configuration['renderables'], $excludeFields);
        }

        /** @var ArrayFormFactory $arrayFormFactory */
        $arrayFormFactory = GeneralUtility::makeInstance(ArrayFormFactory::class);
        return $arrayFormFactory->build($configuration);
    }

    /**
     * @param array<array-key, mixed> $formDefinition
     */
    protected function enrichFieldStateWithListViewStates(array &$formDefinition): void
    {
        // Set listView states from user configuration
        if ($listViewStates = $this->BEUser->uc['tx_formtodatabase']['listViewStates'][$formDefinition['identifier']] ?? false) {
            foreach ($formDefinition['renderingOptions']['fieldState'] ?? [] as $identifier => $field) {
                $formDefinition['renderingOptions']['fieldState'][$identifier]['renderingOptions']['listView'] = ($listViewStates[$field['identifier']] ?? false) ? 1 : 0;
            }
        } else {
            // Prioritize old method of storing listView state, when saved in fieldState. Then return with no changes
            foreach ($formDefinition['renderingOptions']['fieldState'] ?? [] as $identifier => $field) {
                if (isset($field['renderingOptions']['listView'])) {
                    return;
                }
            }
            // New default - if user has not selected field to view in listView, display the first {self::defaultNumberOfColumnsInListView} fields
            $count = 0;
            foreach ($formDefinition['renderingOptions']['fieldState'] ?? [] as $identifier => $field) {
                $listViewEnable = ($field['renderingOptions']['deleted'] ?? 0) == 0 && $count++ < self::defaultNumberOfColumnsInListView;
                $formDefinition['renderingOptions']['fieldState'][$identifier]['renderingOptions']['listView'] = $listViewEnable ? 1 : 0;
            }
        }
    }

    /**
     * Removes excluded renderables from configuration
     *
     * @param array<array-key, mixed> $renderables
     * @param string[]|null $excludeFields Defaults to ExtConfUtility::getExcludeFields()
     */
    protected function filterExcludedFormFieldsInConfiguration(array &$renderables, ?array $excludeFields = null): void
    {
        $excludeFields ??= $this->extConfUtility->getExcludeFields();
        $filtered = [];

        foreach ($renderables as $renderable) {
            if (in_array($renderable['type'], $excludeFields, true)) {
                // Filter and merge in any valid child fields
                if (!empty($renderable['renderables']) && is_array($renderable['renderables'])) {
                    $this->filterExcludedFormFieldsInConfiguration($renderable['renderables'], $excludeFields);
                    foreach ($renderable['renderables'] as $child) {
                        $filtered[] = $child;
                    }
                }
                continue;
            }

            // Process any nested renderables
            if (!empty($renderable['renderables']) && is_array($renderable['renderables'])) {
                $this->filterExcludedFormFieldsInConfiguration($renderable['renderables'], $excludeFields);
            }

            $filtered[] = $renderable;
        }

        $renderables = $filtered;
    }

    /**
     * Gets an array of all form renderables (recursive) by a form definition
     *
     * @return array<string, AbstractFormElement>
     */
    protected function getFormRenderables(FormDefinition $formDefinition, bool $filterFormFields = true): array
    {
        $formRenderables = [];

        /** @var AbstractFormElement $renderable */
        foreach ($formDefinition->getRenderablesRecursively() as $renderable) {
            if ($filterFormFields === false || $renderable instanceof AbstractFormElement) {
                $formRenderables[$renderable->getIdentifier()] = $renderable;
            }
        }

        return $formRenderables;
    }

    /**
     * Generates and returns the csv content by a given formPersistenceIdentifier
     *
     * @throws InvalidQueryException
     * @throws RenderingException
     * @throws \JsonException
     */
    protected function getCsvContent(string $formPersistenceIdentifier, bool $filtered = false): string
    {
        $csvDelimiter = $this->extConfUtility->getConfig('csvDelimiter') ?? ',';
        $csvContent = [];

        $formResults = $this->formResultRepository->findByFormPersistenceIdentifier($formPersistenceIdentifier);
        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier, true);
        $formRenderables = $this->getFormRenderables($formDefinition);

        $displayActiveFieldsOnly = (bool)($this->extConfUtility->getConfig('displayActiveFieldsOnly') ?? false);

        if ($filtered === true || $displayActiveFieldsOnly === true) {
            /** @var AbstractFormElement $renderable */
            foreach ($formRenderables as $i => $renderable) {
                $renderingOptions = $renderable->getRenderingOptions();

                if ($filtered && isset($renderingOptions['listView']) && $renderingOptions['listView'] !== 1) {
                    unset($formRenderables[$i]);
                }

                if ($displayActiveFieldsOnly && $renderingOptions['deleted'] === 1) {
                    unset($formRenderables[$i]);
                }
            }
        }

        $this->eventDispatcher->dispatch(
            new FormResultDownloadCSVActionEvent(
                $formPersistenceIdentifier,
                $formResults,
                $formDefinition,
                $formRenderables
            )
        );

        $header = [
            self::CSV_ENCLOSURE . $this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.crdate') . self::CSV_ENCLOSURE,
        ];

        /** @var AbstractFormElement $renderable */
        foreach ($formRenderables as $renderable) {
            $header[] = self::CSV_ENCLOSURE . $renderable->getLabel() . self::CSV_ENCLOSURE;
        }
        $csvContent[] = implode($csvDelimiter, $header);

        /** @var FormResult $formResult */
        foreach ($formResults as $i => $formResult) {
            $resultsArray = $formResult->getResultAsArray();
            $content = [
                self::CSV_ENCLOSURE . $formResult->getCrdate()->format(FormValueUtility::getDateFormat() . ' ' . FormValueUtility::getTimeFormat()) . self::CSV_ENCLOSURE,
            ];
            foreach ($formRenderables as $renderable) {
                $fieldValue = $resultsArray[$renderable->getIdentifier()] ?? '';
                $convertedFieldValue = FormValueUtility::convertFormValue(
                    $renderable,
                    $fieldValue,
                    FormValueUtility::OUTPUT_TYPE_CSV
                );
                $cleanFieldValue = trim(str_replace(
                    self::CSV_ENCLOSURE,
                    '\\' . self::CSV_ENCLOSURE,
                    $convertedFieldValue
                ));
                $content[] = self::CSV_ENCLOSURE . $cleanFieldValue . self::CSV_ENCLOSURE;
            }
            $csvContent[] = implode($csvDelimiter, $content);
        }

        return implode(self::CSV_LINEBREAK, $csvContent);
    }

    /**
     * Creates and returns the csv filename by a given formPersistenceIdentifier
     *
     * @param string $formPersistenceIdentifier
     * @return string
     * @throws \Exception
     */
    protected function getCsvFilename(string $formPersistenceIdentifier): string
    {
        /** @var LocalDriver $localDriver */
        $localDriver = GeneralUtility::makeInstance(LocalDriver::class);
        $dateTime = new \DateTime(
            'now',
            FormValueUtility::getValidTimezone((string)$GLOBALS['TYPO3_CONF_VARS']['SYS']['phpTimeZone'])
        );
        $filename = $dateTime->format(FormValueUtility::getDateFormat() . ' ' . FormValueUtility::getTimeFormat());
        $filename .= '_' . preg_replace('/\.form\.yaml$/', '', basename($formPersistenceIdentifier)) . '.csv';
        return $localDriver->sanitizeFileName($filename);
    }

    /**
     * @throws FormResultNotFoundException
     */
    protected function getFormResult(int $uid): FormResult
    {
        $formResult = $this->formResultRepository->findOneForBackendUser($uid);
        if ($formResult === null) {
            throw new FormResultNotFoundException(
                sprintf('No form result found for uid "%d"', $uid),
                1731958286873
            );
        }

        return $formResult;
    }

    /**
     * @param string[] $excludeFields
     * @return array<string, mixed>
     * @throws PrototypeNotFoundException
     * @throws RenderingException
     * @throws TypeDefinitionNotFoundException
     * @throws TypeDefinitionNotValidException
     * @throws \TYPO3\CMS\Form\Exception
     * @throws FormResultNotFoundException
     */
    protected function getSingleResultProperties(int $uid, array $excludeFields = []): array
    {
        $formResult = $this->getFormResult($uid);
        $formPersistenceIdentifier = $formResult->getFormPersistenceIdentifier();

        $formDefinition = $this->getFormDefinitionObject($formPersistenceIdentifier, false);
        $formRenderables = $this->getFormRenderables($formDefinition);

        $this->eventDispatcher->dispatch(
            new FormResultSingleResultActionEvent(
                $formPersistenceIdentifier,
                $formResult,
                $formDefinition,
                $formRenderables,
                $this->request->getArgument('action')
            )
        );

        $variables = array_merge(
            $this->getDefaultValuesForAssignment(),
            [
                'formResult' => $formResult,
                'formDefinition' => $formDefinition,
                'formRenderables' => $formRenderables,
                'formPersistenceIdentifier' => $formPersistenceIdentifier,
                'hasPdfAbility' => class_exists(Mpdf::class),
            ]
        );

        if (count($excludeFields) > 0) {
            $variables['formDefinitionAll'] = $this->getFormDefinitionObject($formPersistenceIdentifier, false, $excludeFields);
            $variables['formRenderablesAll'] = $this->getFormRenderables($variables['formDefinitionAll'], false);
        }

        return $variables;
    }

    /**
     * Assigns the default variables
     * @return array{
     *     dateFormat: string,
     *     timeFormat: string,
     *     extConf: array<array-key, mixed>
     * }
     */
    protected function getDefaultValuesForAssignment(): array
    {
        return [
            'dateFormat' => FormValueUtility::getDateFormat(),
            'timeFormat' => FormValueUtility::getTimeFormat(),
            'extConf' => $this->extConfUtility->getFullConfig(),
        ];
    }

    /**
     * Register document header buttons
     *
     * @param string|null $formPersistenceIdentifier
     * @param bool $showCsvDownload
     */
    protected function registerDocheaderButtons(
        ?string $formPersistenceIdentifier = null,
        bool $showCsvDownload = false
    ): void {
        /** @var ButtonBar $buttonBar */
        $buttonBar = $this->moduleTemplate->getDocHeaderComponent()->getButtonBar();
        $currentRequest = $this->request;
        $moduleName = $currentRequest->getPluginName();
        $getVars = $this->request->getArguments();

        if ($this->request->getControllerActionName() === 'show') {
            $backFormButton = $this->componentFactory->createLinkButton()
                ->setHref($this->getModuleUrl('web_FormToDatabaseFormresults'))
                ->setTitle($this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.buttons.backlink'))
                ->setShowLabelText(true)
                ->setIcon($this->iconFactory->getIcon('actions-view-go-back', IconSize::SMALL));
            $buttonBar->addButton($backFormButton, ButtonBar::BUTTON_POSITION_LEFT);

            if ($formPersistenceIdentifier !== null && $showCsvDownload === true) {
                $urlParameters = [
                    'formPersistenceIdentifier' => $formPersistenceIdentifier,
                ];

                // Full list download-button
                $downloadCsvFormButton = $this->componentFactory->createLinkButton()
                    ->setHref($this->uriBuilder->uriFor('downloadCsv', $urlParameters))
                    ->setTitle($this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.buttons.download_csv'))
                    ->setShowLabelText(true)
                    ->setAttributes(['download' => $this->getCsvFilename($formPersistenceIdentifier)])
                    ->setIcon($this->iconFactory->getIcon(
                        'actions-download',
                        IconSize::SMALL
                    ));
                $buttonBar->addButton($downloadCsvFormButton, ButtonBar::BUTTON_POSITION_LEFT, 2);

                // Filtered list download-button
                $urlParameters['filtered'] = true;
                $downloadCsvFormButton = $this->componentFactory->createLinkButton()
                    ->setHref($this->uriBuilder->uriFor('downloadCsv', $urlParameters))
                    ->setTitle($this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.buttons.download_csv_filtered'))
                    ->setShowLabelText(true)
                    ->setAttributes(['download' => $this->getCsvFilename($formPersistenceIdentifier)])
                    ->setIcon($this->iconFactory->getIcon('actions-download', IconSize::SMALL));
                $buttonBar->addButton($downloadCsvFormButton, ButtonBar::BUTTON_POSITION_LEFT, 2);

                // Delete all-button
                $urlParameters['filtered'] = true;
                $deleteAllFormButton = $this->componentFactory->createLinkButton()
                    ->setHref($this->uriBuilder->uriFor('deleteAllFormResult', $urlParameters))
                    ->setTitle($this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.buttons.delete_all'))
                    ->setShowLabelText(true)
                    ->setClasses('t3js-modal-trigger')
                    ->setIcon($this->iconFactory->getIcon('actions-delete', IconSize::SMALL));
                $buttonBar->addButton($deleteAllFormButton, ButtonBar::BUTTON_POSITION_LEFT, 2);
            }
        }

        if ($this->request->getControllerActionName() === 'result') {
            $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);

            $backFormButton = $this->componentFactory->createLinkButton()
                ->setHref((string)$uriBuilder->buildUriFromRoute(
                    'web_FormToDatabaseFormresults',
                    [
                        'formPersistenceIdentifier' => $formPersistenceIdentifier,
                        'action' => 'show',
                        'controller' => 'FormResults',
                    ]
                ))
                ->setTitle($this->getLanguageService()->sL('LLL:EXT:form_to_database/Resources/Private/Language/locallang_be.xlf:show.buttons.backlinkResults'))
                ->setShowLabelText(true)
                ->setIcon($this->iconFactory->getIcon('actions-view-go-back', IconSize::SMALL));
            $buttonBar->addButton($backFormButton, ButtonBar::BUTTON_POSITION_LEFT);
        }

        // Shortcut
        if (count($getVars) === 0) {
            $modulePrefix = strtolower('tx_' . $currentRequest->getControllerExtensionName() . '_' . $moduleName);
            $getVars = ['id', 'route', $modulePrefix];
        }
        $this->moduleTemplate->getDocHeaderComponent()->setShortcutContext(
            routeIdentifier: $moduleName,
            displayName: $this->getLanguageService()->sL('LLL:EXT:form/Resources/Private/Language/Database.xlf:module.shortcut_name'),
            arguments: $getVars,
        );
    }

    /**
     * @param array{
     *     identifier: string
     * }|FormDefinition $formDefinition
     * @return mixed|null
     */
    private function getCurrentBEUserLastViewTime(array|FormDefinition $formDefinition): mixed
    {
        $identifier = ($formDefinition instanceof FormDefinition) ? $formDefinition->getIdentifier() : $formDefinition['identifier'];
        return $this->BEUser->uc['tx_formtodatabase']['lastView'][$identifier] ?? null;
    }

    /**
     * @param array<array-key, array{
     *     identifier: string
     * }> $formDefinitions
     * @throws Exception
     */
    private function enrichFormDefinitionsWithHighestCrDate(array &$formDefinitions): void
    {
        $identifiers = array_column($formDefinitions, 'identifier');
        /** @var ConnectionPool $connectionPool */
        $connectionPool = GeneralUtility::makeInstance(ConnectionPool::class);
        $table = 'tx_formtodatabase_domain_model_formresult';
        $qb = $connectionPool->getQueryBuilderForTable($table);
        $result = $qb->select('form_identifier')
            ->addSelectLiteral(
                $qb->expr()->max('crdate', 'maxcrdate')
            )
            ->from($table)
            ->where(
                $qb->expr()->in(
                    'form_identifier',
                    $qb->createNamedParameter($identifiers, Connection::PARAM_STR_ARRAY)
                )
            )->groupBy('form_identifier')->executeQuery()->fetchAllNumeric();
        $maxCrDates = array_combine(array_column($result, 0), array_column($result, 1));
        foreach ($formDefinitions as &$formDefinition) {
            $formDefinition['maxCrDate'] = $maxCrDates[$formDefinition['identifier']] ?? null;
            $formDefinition['newDataExists'] = $formDefinition['maxCrDate'] > $this->getCurrentBEUserLastViewTime($formDefinition);
        }
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
