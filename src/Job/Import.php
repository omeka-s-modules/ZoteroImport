<?php
namespace ZoteroImport\Job;

use DateTime;
use Omeka\Api\Exception\ValidationException;
use Omeka\Job\AbstractJob;
use Omeka\Job\Exception;
use Laminas\Http\Response;
use ZoteroImport\Zotero\Client;
use ZoteroImport\Zotero\ClientFactory;
use ZoteroImport\Zotero\Exception\RequestException;
use ZoteroImport\Zotero\Library;

class Import extends AbstractJob
{
    /**
     * How many files to add before flushing and detaching entities.
     */
    const FILES_PER_FLUSH = 20;

    /**
     * Zotero API client
     *
     * @var Client
     */
    protected $client;

    /**
     * The Zotero library to import
     *
     * @var Library
     */
    protected $library;

    /**
     * The entity manager's identity map before any items were created
     *
     * @var array
     */
    protected $originalIdentityMap;

    /**
     * Vocabularies to cache.
     *
     * @var array
     */
    protected $vocabularies = [
        'dcterms' => 'http://purl.org/dc/terms/',
        'dctype' => 'http://purl.org/dc/dcmitype/',
        'bibo' => 'http://purl.org/ontology/bibo/',
    ];

    /**
     * Cache of selected Omeka resource classes
     *
     * @var array
     */
    protected $resourceClasses = [];

    /**
     * Cache of selected Omeka properties
     *
     * @var array
     */
    protected $properties = [];

    /**
     * Priority map between Zotero item types and Omeka resource classes
     *
     * @var array
     */
    protected $itemTypeMap = [];

    /**
     * Priority map between Zotero item fields and Omeka properties
     *
     * @var array
     */
    protected $itemFieldMap = [];

    /**
     * Priority map between Zotero creator types and Omeka properties
     *
     * @var array
     */
    protected $creatorTypeMap = [];

    /**
     * Perform the import.
     *
     * Accepts the following arguments:
     *
     * - itemSet:       The Omeka item set ID (int)
     * - import:        The Omeka Zotero import ID (int)
     * - type:          The Zotero library type (user, group)
     * - id:            The Zotero library ID (int)
     * - collectionKey: The Zotero collection key (string)
     * - apiKey:        The Zotero API key (string)
     * - importFiles:   Whether to import file attachments (bool)
     * - version:       The Zotero Last-Modified-Version of the last import (int)
     * - timestamp:     The Zotero dateAdded timestamp (UTC) to begin importing (int)
     *
     * Roughly follows Zotero's recommended steps for synchronizing a Zotero Web
     * API client with the Zotero server. But for the purposes of this job, a
     * "sync" only imports parent items (and their children) that have been
     * added to Zotero since the passed timestamp.
     *
     * @see https://www.zotero.org/support/dev/web_api/v3/syncing#full-library_syncing
     */
    public function perform()
    {
        // Raise the memory limit to accommodate very large imports.
        ini_set('memory_limit', '500M');

        $api = $this->getServiceLocator()->get('Omeka\ApiManager');

        $itemSet = $api->read('item_sets', $this->getArg('itemSet'))->getContent();

        $this->cacheResourceClasses();
        $this->cacheProperties();

        $this->itemTypeMap = $this->prepareMapping('item_type_map');
        $this->itemFieldMap = $this->prepareMapping('item_field_map');
        $this->creatorTypeMap = $this->prepareMapping('creator_type_map');

        $this->library = new Library($this->getArg('type'), $this->getArg('id'));
        $this->client = $this->getServiceLocator()->get(ClientFactory::class)->build(
            $this->getArg('apiKey'),
            [
                // Decrease the chance of timeout by increasing to 20 seconds,
                // which splits the time between Omeka's default (10) and
                // Zotero's upper limit (30).
                'timeout' => 20,
                'attempts' => 3,
            ]
        );

        $apiVersion = $this->getArg('version', 0);
        $collectionKey = $this->getArg('collectionKey');

        $params = [
            'since' => $apiVersion,
            'format' => 'versions',
            // Sort by ascending date added so items are imported roughly in the
            // same order. This way, if there is an error during an import,
            // users can estimate when to set the "Added after" field.
            'sort' => 'dateAdded',
            'direction' => 'asc',
            // Do not import notes.
            'itemType' => '-note',
        ];
        if ($collectionKey) {
            $response = $this->client->getCollectionItems($this->library, $collectionKey, $params);
        } else {
            $response = $this->client->getItems($this->library, $params);
        }
        $zItemKeys = array_keys($this->getJson($response));

        if (empty($zItemKeys)) {
            return;
        }

        // Cache all Zotero parent and child items.
        $zParentItems = [];
        $zChildItems = [];
        foreach (array_chunk($zItemKeys, 50, true) as $zItemKeysChunk) {
            if ($this->shouldStop()) {
                return;
            }
            // Zotero includes the links.enclosure that mapFile() needs to
            // import a file only when the request carries the API key, which
            // the client sends.
            $response = $this->client->getItems($this->library, [
                'itemKey' => implode(',', $zItemKeysChunk),
            ]);
            $zItems = $this->getJson($response);

            foreach ($zItems as $zItem) {
                $dateAdded = new DateTime($zItem['data']['dateAdded']);
                if ($dateAdded->getTimestamp() < $this->getArg('timestamp', 0)) {
                    // Only import items added since the passed timestamp. Note
                    // that the timezone must be UTC.
                    continue;
                }

                // Unset unneeded data to save memory.
                unset($zItem['library']);
                unset($zItem['version']);
                unset($zItem['meta']);
                unset($zItem['links']['self']);
                unset($zItem['links']['alternate']);

                if (isset($zItem['data']['parentItem'])) {
                    $zChildItems[$zItem['data']['parentItem']][] = $zItem;
                } else {
                    $zParentItems[$zItem['key']] = $zItem;
                }
            }
        }

        // Map Zotero items to Omeka items, and collect the files to add to each
        // item once it exists. Pass by reference so PHP doesn't create a copy
        // of the array, saving memory.
        $oItems = [];
        $zFiles = [];
        foreach ($zParentItems as $zParentItemKey => &$zParentItem) {
            $oItem = [];
            $oItem['o:item_set'] = [['o:id' => $itemSet->id()]];
            $oItem = $this->mapResourceClass($zParentItem, $oItem);
            $oItem = $this->mapNameValues($zParentItem, $oItem);
            $oItem = $this->mapSubjectValues($zParentItem, $oItem);
            $oItem = $this->mapValues($zParentItem, $oItem);
            $oItems[$zParentItemKey] = $oItem;

            // A parent item can itself be an attachment with a file.
            foreach (array_merge([$zParentItem], $zChildItems[$zParentItemKey] ?? []) as $zItem) {
                $zFile = $this->mapFile($zItem);
                if ($zFile) {
                    $zFiles[$zParentItemKey][] = $zFile;
                }
            }
            // Unset unneeded data to save memory.
            unset($zParentItems[$zParentItemKey], $zChildItems[$zParentItemKey]);
        }

        // Create the items first, then add their files, so a file that can't
        // be imported costs only that file and not its item.
        $this->originalIdentityMap = $this->getServiceLocator()->get('Omeka\EntityManager')
            ->getUnitOfWork()->getIdentityMap();
        $itemCount = 0;
        $fileCounts = ['imported' => 0, 'skipped' => 0];
        foreach (array_chunk($oItems, 50, true) as $oItemsChunk) {
            // Check only between batches, so a stopped import ends with every
            // item it created complete, and "Added after" can resume it.
            if ($this->shouldStop()) {
                break;
            }
            $itemIds = $this->createItems($oItemsChunk);
            $itemCount += count($itemIds);
            $this->addFiles($itemIds, $zFiles, $fileCounts);
        }

        $message = sprintf(
            'Imported %1$s of %2$s Zotero items.',
            $itemCount, count($oItems)
        );
        if ($this->importsFiles()) {
            $message .= sprintf(' Files imported: %s.', $fileCounts['imported']);
        }
        if ($fileCounts['skipped']) {
            $message .= sprintf(
                ' Files not imported: %s (see the errors above).',
                $fileCounts['skipped']
            );
        }
        $this->getServiceLocator()->get('Omeka\Logger')->notice($message);
    }

    /**
     * Create Omeka items and record them as part of this import.
     *
     * Records them before their files are added, so Undo finds them even if
     * the job fails in between.
     *
     * @param array $oItems Omeka item data, keyed by Zotero item key
     * @return array The IDs of the items created, keyed by Zotero item key
     */
    protected function createItems(array $oItems)
    {
        $api = $this->getServiceLocator()->get('Omeka\ApiManager');
        $response = $api->batchCreate('items', $oItems, [], ['continueOnError' => true]);

        $itemIds = [];
        $importItems = [];
        foreach ($response->getContent() as $zKey => $item) {
            $itemIds[$zKey] = $item->id();
            $importItems[] = [
                'o:item' => ['o:id' => $item->id()],
                'o-module-zotero_import:import' => ['o:id' => $this->getArg('import')],
                'o-module-zotero_import:zotero_key' => $zKey,
            ];
        }
        // The ZoteroImportItem entity cascade detaches items, which saves
        // memory during batch create.
        $api->batchCreate('zotero_import_items', $importItems, [], ['continueOnError' => true]);
        return $itemIds;
    }

    /**
     * Add files to newly created items.
     *
     * Flushes and detaches entities every FILES_PER_FLUSH files, to save
     * memory. See flushClear().
     *
     * @param array $itemIds Omeka item IDs, keyed by Zotero item key
     * @param array $zFiles The files of every item, keyed by Zotero item key
     * @param array $fileCounts Counts of files imported and skipped, updated
     */
    protected function addFiles(array $itemIds, array $zFiles, array &$fileCounts)
    {
        $filesSinceFlush = 0;
        foreach ($itemIds as $zKey => $itemId) {
            foreach ($zFiles[$zKey] ?? [] as $index => $zFile) {
                if ($this->addFile($itemId, $zFile, $index + 1)) {
                    $fileCounts['imported']++;
                } else {
                    $fileCounts['skipped']++;
                }
                $filesSinceFlush++;
                if (self::FILES_PER_FLUSH === $filesSinceFlush) {
                    $this->flushClear();
                    $filesSinceFlush = 0;
                }
            }
        }
        $this->flushClear();
    }

    /**
     * Add a Zotero attachment's file to an Omeka item.
     *
     * Asks Zotero where the file is stored just before Omeka's URL ingester
     * downloads it, because the storage URL expires after 60 seconds. Logs a
     * file that can't be imported, unless the error leaves the entity manager
     * closed, which would make every later file fail too.
     *
     * @param int $itemId
     * @param array $zFile The attachment's key and title, from mapFile()
     * @param int $position The file's position among the item's files
     * @return bool Whether the file was imported
     */
    protected function addFile($itemId, array $zFile, $position)
    {
        $property = $this->properties['dcterms']['title'];
        try {
            $fileUrl = Client::itemFileUrl($this->library, $zFile['key']);
            $storageUrl = $this->client->getFileStorageUrl($this->library, $zFile['key']);
            $this->getServiceLocator()->get('Omeka\ApiManager')->create('media', [
                'o:ingester' => 'url',
                'o:item' => ['o:id' => $itemId],
                'ingest_url' => $storageUrl,
                // Keep the Zotero URL, not the storage URL, which expires.
                'o:source' => $fileUrl,
                // Omeka numbers the files created with an item, but not files
                // added later, and it orders an item's files by position.
                'position' => $position,
                $property->term() => [
                    [
                        '@value' => $zFile['title'],
                        'property_id' => $property->id(),
                        'type' => 'literal',
                    ],
                ],
            ], [], ['responseContent' => 'reference']);
        } catch (\Exception $e) {
            if (!$this->getServiceLocator()->get('Omeka\EntityManager')->isOpen()) {
                throw $e;
            }
            $this->getServiceLocator()->get('Omeka\Logger')->err(sprintf(
                'Cannot import the file of Zotero attachment %s: %s',
                $zFile['key'], $this->getErrorDetails($e)
            ));
            return false;
        }
        return true;
    }

    /**
     * Describe why a file couldn't be imported.
     *
     * @param \Exception $e
     * @return string
     */
    protected function getErrorDetails(\Exception $e)
    {
        if ($e instanceof ValidationException) {
            return json_encode($e->getErrorStore()->getErrors(), JSON_UNESCAPED_SLASHES);
        }
        if ($e instanceof RequestException) {
            return $e->getMessage();
        }
        return sprintf('%s: %s', get_class($e), $e->getMessage());
    }

    /**
     * Flush the entity manager, then detach the entities loaded or created
     * since the items started being created, to save memory.
     *
     * As Osii's flushClear() does, this detaches them rather than clearing the
     * entity manager, which can cause Doctrine's "A new entity was found"
     * errors. Core's AbstractEntityAdapter::detachAllNewEntities() does the
     * same, but is public only from Omeka 4.2.
     */
    protected function flushClear()
    {
        $entityManager = $this->getServiceLocator()->get('Omeka\EntityManager');
        $entityManager->flush();
        $identityMap = $entityManager->getUnitOfWork()->getIdentityMap();
        foreach ($identityMap as $entityClass => $entities) {
            foreach ($entities as $idHash => $entity) {
                if (!isset($this->originalIdentityMap[$entityClass][$idHash])) {
                    $entityManager->detach($entity);
                }
            }
        }
    }

    /**
     * Get the decoded JSON body of a successful Zotero response.
     *
     * @param Response $response
     * @return array
     * @throws Exception\RuntimeException If the body isn't JSON
     */
    public function getJson(Response $response)
    {
        $json = json_decode($response->getBody(), true);
        if (!is_array($json)) {
            throw new Exception\RuntimeException('Expected JSON from Zotero, got something else.');
        }
        return $json;
    }

    /**
     * Cache selected resource classes.
     */
    public function cacheResourceClasses()
    {
        $api = $this->getServiceLocator()->get('Omeka\ApiManager');
        foreach ($this->vocabularies as $prefix => $namespaceUri) {
            $classes = $api->search('resource_classes', [
                'vocabulary_namespace_uri' => $namespaceUri,
            ])->getContent();
            foreach ($classes as $class) {
                $this->resourceClasses[$prefix][$class->localName()] = $class;
            }
        }
    }

    /**
     * Cache selected properties.
     */
    public function cacheProperties()
    {
        $api = $this->getServiceLocator()->get('Omeka\ApiManager');
        foreach ($this->vocabularies as $prefix => $namespaceUri) {
            $properties = $api->search('properties', [
                'vocabulary_namespace_uri' => $namespaceUri,
            ])->getContent();
            foreach ($properties as $property) {
                $this->properties[$prefix][$property->localName()] = $property;
            }
        }
    }

    /**
     * Convert a mapping with terms into a mapping with prefix and local name.
     *
     * @param string $mapping
     * @return array
     */
    protected function prepareMapping($mapping)
    {
        $map = require dirname(dirname(__DIR__)) . '/data/mapping/' . $mapping . '.php';
        foreach ($map as &$term) {
            if ($term) {
                $value = explode(':', $term);
                $term = [$value[0] => $value[1]];
            } else {
                $term = [];
            }
        }
        return $map;
    }

    /**
     * Map Zotero item type to Omeka resource class.
     *
     * @param array $zoteroItem The Zotero item data
     * @param array $omekaItem The Omeka item data
     * @return array
     */
    public function mapResourceClass(array $zoteroItem, array $omekaItem)
    {
        if (!isset($zoteroItem['data']['itemType'])) {
            return $omekaItem;
        }
        $type = $zoteroItem['data']['itemType'];
        if (!isset($this->itemTypeMap[$type])) {
            return $omekaItem;
        }
        foreach ($this->itemTypeMap[$type] as $prefix => $localName) {
            if (isset($this->resourceClasses[$prefix][$localName])) {
                $class = $this->resourceClasses[$prefix][$localName];
                $omekaItem['o:resource_class'] = ['o:id' => $class->id()];
                return $omekaItem;
            }
        }
        return $omekaItem;
    }

    /**
     * Map Zotero item data to Omeka item values.
     *
     * @param array $zoteroItem The Zotero item data
     * @param array $omekaItem The Omeka item data
     * @return array
     */
    public function mapValues(array $zoteroItem, array $omekaItem)
    {
        if (!isset($zoteroItem['data'])) {
            return $omekaItem;
        }
        foreach ($zoteroItem['data'] as $key => $value) {
            if (!$value) {
                continue;
            }
            if (!isset($this->itemFieldMap[$key])) {
                continue;
            }
            foreach ($this->itemFieldMap[$key] as $prefix => $localName) {
                if (isset($this->properties[$prefix][$localName])) {
                    $property = $this->properties[$prefix][$localName];
                    $valueObject = [];
                    $valueObject['property_id'] = $property->id();
                    if ('bibo' == $prefix && 'uri' == $localName) {
                        $valueObject['@id'] = $value;
                        $valueObject['type'] = 'uri';
                    } else {
                        $valueObject['@value'] = $value;
                        $valueObject['type'] = 'literal';
                    }
                    $omekaItem[$property->term()][] = $valueObject;
                    continue 2;
                }
            }
        }
        return $omekaItem;
    }

    /**
     * Map Zotero creator names to the Omeka item values.
     *
     * @param array $zoteroItem The Zotero item data
     * @param array $omekaItem The Omeka item data
     * @return array
     */
    public function mapNameValues(array $zoteroItem, array $omekaItem)
    {
        if (!isset($zoteroItem['data']['creators'])) {
            return $omekaItem;
        }
        $creators = $zoteroItem['data']['creators'];
        foreach ($creators as $creator) {
            $creatorType = $creator['creatorType'];
            if (!isset($this->creatorTypeMap[$creatorType])) {
                continue;
            }
            $name = [];
            if (isset($creator['name'])) {
                $name[] = $creator['name'];
            }
            if (isset($creator['firstName'])) {
                $name[] = $creator['firstName'];
            }
            if (isset($creator['lastName'])) {
                $name[] = $creator['lastName'];
            }
            if (!$name) {
                continue;
            }
            $name = implode(' ', $name);
            foreach ($this->creatorTypeMap[$creatorType] as $prefix => $localName) {
                if (isset($this->properties[$prefix][$localName])) {
                    $property = $this->properties[$prefix][$localName];
                    $omekaItem[$property->term()][] = [
                        '@value' => $name,
                        'property_id' => $property->id(),
                        'type' => 'literal',
                    ];
                    continue 2;
                }
            }
        }
        return $omekaItem;
    }

    /**
     * Map Zotero tags to Omeka item values (dcterms:subject).
     *
     * @param array $zoteroItem The Zotero item data
     * @param array $omekaItem The Omeka item data
     * @return array
     */
    public function mapSubjectValues(array $zoteroItem, array $omekaItem)
    {
        if (!isset($zoteroItem['data']['tags'])) {
            return $omekaItem;
        }
        $tags = $zoteroItem['data']['tags'];
        foreach ($tags as $tag) {
            $property = $this->properties['dcterms']['subject'];
            $omekaItem[$property->term()][] = [
                '@value' => $tag['tag'],
                'property_id' => $property->id(),
                'type' => 'literal',
            ];
        }
        return $omekaItem;
    }

    /**
     * Check whether the import was asked to import files.
     *
     * The import form asks for files only with an API key.
     *
     * @return bool
     */
    protected function importsFiles()
    {
        return (bool) $this->getArg('importFiles');
    }

    /**
     * Get an attachment's file to import, if it has one.
     *
     * There are four kinds of Zotero attachments: imported_url, imported_file,
     * linked_url, and linked_file. Only imported_url and imported_file have
     * files, and only when the response includes an enclosure link. For
     * linked_url, the @id URL was already mapped in mapValues(). For
     * linked_file, there is nothing to save.
     *
     * @param array $zoteroItem The Zotero item data
     * @return array|null The attachment's key and title, or null if there's
     *   no file to import
     */
    public function mapFile($zoteroItem)
    {
        if ('attachment' === $zoteroItem['data']['itemType']
            && isset($zoteroItem['links']['enclosure'])
            && $this->importsFiles()
        ) {
            return [
                'key' => $zoteroItem['key'],
                'title' => $zoteroItem['data']['title'],
            ];
        }
        return null;
    }
}
