<?php
namespace ZoteroImport\Controller;

use DateTime;
use DateTimeZone;
use Omeka\Form\ConfirmForm;
use Omeka\Mvc\Exception\NotFoundException;
use Omeka\Stdlib\Message;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use ZoteroImport\Form\ImportForm;
use ZoteroImport\Job;
use ZoteroImport\Zotero\Client;
use ZoteroImport\Zotero\ClientFactory;
use ZoteroImport\Zotero\Exception\RequestException;
use ZoteroImport\Zotero\Library;

class IndexController extends AbstractActionController
{
    /**
     * @var ClientFactory
     */
    protected $clientFactory;

    public function __construct(ClientFactory $clientFactory)
    {
        $this->clientFactory = $clientFactory;
    }

    public function importAction()
    {
        $form = $this->getForm(ImportForm::class);

        if ($this->getRequest()->isPost()) {
            $data = $this->params()->fromPost();
            $form->setData($data);

            if ($form->isValid()) {
                $data = $form->getData();
                $timestamp = 0;
                if ($data['addedAfter']) {
                    $addedAfter = new DateTime($data['addedAfter'],
                        new DateTimeZone('UTC'));
                    $timestamp = (int) $addedAfter->format('U');
                }
                $args = [
                    'itemSet' => $data['itemSet'],
                    'type' => $data['type'],
                    'id' => $data['id'],
                    'collectionKey' => $data['collectionKey'],
                    'apiKey' => $data['apiKey'],
                    'importFiles' => $data['importFiles'],
                    'version' => 0,
                    'timestamp' => $timestamp,
                ];

                $response = $this->requestLibrary($args);
                if ($response) {
                    $body = json_decode($response->getBody(), true);
                    $import = $this->api()->create('zotero_imports', [
                        'o-module-zotero_import:version' => $response->getHeaders()->get('Last-Modified-Version')->getFieldValue(),
                        'o-module-zotero_import:name' => $body[0]['library']['name'],
                        'o-module-zotero_import:url' => $body[0]['library']['links']['alternate']['href'],
                    ])->getContent();
                    $args['import'] = $import->id();
                    $job = $this->jobDispatcher()->dispatch(Job\Import::class, $args);
                    $this->api()->update('zotero_imports', $import->id(), [
                        'o:job' => ['o:id' => $job->getId()],
                    ]);
                    $message = new Message(
                        'Importing from Zotero. %s', // @translate
                        sprintf(
                            '<a href="%s">%s</a>',
                            htmlspecialchars($this->url()->fromRoute(null, [], true)),
                            $this->translate('Import another?')
                        ));
                    $message->setEscapeHtml(false);
                    $this->messenger()->addSuccess($message);
                    return $this->redirect()->toRoute('admin/zotero-import/default', ['action' => 'browse']);
                }
            } else {
                $this->messenger()->addFormErrors($form);
            }
        }

        $view = new ViewModel;
        $view->setVariable('form', $form);
        return $view;
    }

    public function browseAction()
    {
        $this->setBrowseDefaults('id');
        $response = $this->api()->search('zotero_imports', $this->params()->fromQuery());
        $this->paginator($response->getTotalResults(), $this->params()->fromQuery('page'));

        $view = new ViewModel;
        $view->setVariable('imports', $response->getContent());
        return $view;
    }

    public function showDetailsAction()
    {
        $import = $this->api()
            ->read('zotero_imports', $this->params('import-id'))->getContent();

        $view = new ViewModel;
        $view->setTerminal(true);
        $view->setTemplate('zotero-import/index/show-details');
        $view->setVariable('import', $import);
        return $view;
    }

    public function undoConfirmAction()
    {
        $import = $this->api()
            ->read('zotero_imports', $this->params('import-id'))->getContent();
        if (!$import->canUndo()) {
            throw new NotFoundException;
        }
        $form = $this->getForm(ConfirmForm::class);
        $form->setAttribute('action', $import->url('undo'));

        $view = new ViewModel;
        $view->setTerminal(true);
        $view->setTemplate('zotero-import/index/undo-confirm');
        $view->setVariable('import', $import);
        $view->setVariable('form', $form);
        return $view;
    }

    public function undoAction()
    {
        if ($this->getRequest()->isPost()) {
            $import = $this->api()
                ->read('zotero_imports', $this->params('import-id'))->getContent();
            if ($import->canUndo()) {
                $form = $this->getForm(ConfirmForm::class);
                $form->setData($this->getRequest()->getPost());
                if ($form->isValid()) {
                    $args = ['import' => $import->id()];
                    $job = $this->jobDispatcher()->dispatch(Job\UndoImport::class, $args);
                    $this->api()->update('zotero_imports', $import->id(), [
                        'o-module-zotero_import:undo_job' => ['o:id' => $job->getId()],
                    ]);
                    $this->messenger()->addSuccess('Undoing Zotero import'); // @translate
                } else {
                    $this->messenger()->addFormErrors($form);
                }
            }
        }
        return $this->redirect()->toRoute(null, ['action' => 'browse'], true);
    }

    /**
     * Check the API key and request the library from Zotero.
     *
     * Adds an error message and returns null if either fails.
     *
     * @param array $args
     * @return Response|null
     */
    protected function requestLibrary(array $args)
    {
        // One attempt, with the site's timeout: an administrator is waiting.
        $client = $this->clientFactory->build($args['apiKey']);
        try {
            $library = new Library($args['type'], $args['id']);
            if ($args['apiKey'] && !$this->apiKeyIsValid($client, $library)) {
                $this->messenger()->addError(
                    'Cannot import the Zotero library using the provided API key' // @translate
                );
                return null;
            }
            $response = $this->requestFirstItem($client, $library, $args['collectionKey']);
        } catch (RequestException | \InvalidArgumentException $e) {
            $this->messenger()->addError(new Message(
                'Cannot import the Zotero library: %s', // @translate
                $e->getMessage()
            ));
            return null;
        }
        // The import takes the library's name and link from its first item,
        // and its version from the response's Last-Modified-Version header.
        $body = json_decode($response->getBody(), true);
        if (!isset($body[0]['library'])) {
            $this->messenger()->addError(
                'Cannot import: Zotero returned no items for this library or collection' // @translate
            );
            return null;
        }
        if (!$response->getHeaders()->has('Last-Modified-Version')) {
            $this->messenger()->addError(
                'Cannot import: Zotero did not send the library version' // @translate
            );
            return null;
        }
        return $response;
    }

    /**
     * Check that the API key is valid and can read the library.
     *
     * @param Client $client
     * @param Library $library
     * @return bool
     * @throws RequestException If Zotero can't be reached
     */
    protected function apiKeyIsValid(Client $client, Library $library)
    {
        try {
            $key = $client->getCurrentKey();
        } catch (RequestException $e) {
            // Zotero answers 403 to an invalid key.
            if (403 === $e->getCode()) {
                return false;
            }
            throw $e;
        }
        return $library->isReadableWith($key);
    }

    /**
     * Request the first item of the library or collection, for the library's
     * name, link, and version.
     *
     * @param Client $client
     * @param Library $library
     * @param string|null $collectionKey
     * @return Response
     * @throws RequestException
     */
    protected function requestFirstItem(Client $client, Library $library, $collectionKey)
    {
        $params = ['limit' => 1, 'since' => '0'];
        if ($collectionKey) {
            return $client->getCollectionItems($library, $collectionKey, $params);
        }
        return $client->getItems($library, $params);
    }
}
