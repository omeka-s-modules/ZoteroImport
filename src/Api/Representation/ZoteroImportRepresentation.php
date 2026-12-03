<?php
namespace ZoteroImport\Api\Representation;

use Omeka\Api\Representation\AbstractEntityRepresentation;
use ZoteroImport\Zotero\Client;

class ZoteroImportRepresentation extends AbstractEntityRepresentation
{
    /**
     * @var array
     */
    protected $statusLabels = [
        'importing' => 'Importing…', // @translate
        'stopping' => 'Stopping…', // @translate
        'imported' => 'Imported', // @translate
        'stopped' => 'Stopped', // @translate
        'failed' => 'Failed', // @translate
        'undoing' => 'Undoing…', // @translate
        'undo_stopping' => 'Stopping undo…', // @translate
        'undone' => 'Undone', // @translate
        'undo_stopped' => 'Undo stopped', // @translate
        'undo_failed' => 'Undo failed', // @translate
        'unknown' => 'Unknown', // @translate
    ];

    public function getControllerName()
    {
        return 'zotero-import';
    }

    public function getJsonLdType()
    {
        return 'o-module-zotero_import:ZoteroImport';
    }

    public function getJsonLd()
    {
        $job = $this->job();
        $undoJob = $this->undoJob();
        return [
            'o:job' => $job ? $job->getReference() : null,
            'o-module-zotero_import:undo_job' => $undoJob ? $undoJob->getReference() : null,
            'o-module-zotero_import:name' => $this->resource->getName(),
            'o-module-zotero_import:url' => $this->resource->getUrl(),
            'o-module-zotero_import:version' => $this->resource->getVersion(),
        ];
    }

    public function job()
    {
        return $this->getAdapter('jobs')
            ->getRepresentation($this->resource->getJob());
    }

    public function undoJob()
    {
        return $this->getAdapter('jobs')
            ->getRepresentation($this->resource->getUndoJob());
    }

    public function version()
    {
        return $this->resource->getVersion();
    }

    public function name()
    {
        return $this->resource->getName();
    }

    public function libraryUrl()
    {
        return $this->resource->getUrl();
    }

    /**
     * Get the type of the Zotero library imported.
     *
     * @return string|null "user" or "group"
     */
    public function libraryType()
    {
        return $this->jobArg('type');
    }

    /**
     * Get the ID of the Zotero library imported.
     *
     * @return string|null
     */
    public function libraryId()
    {
        return $this->jobArg('id');
    }

    public function importItemCount()
    {
        return $this->resource->getImportItems()->count();
    }

    /**
     * Get the admin URL that lists the items this import created.
     *
     * @return string
     */
    public function itemsUrl()
    {
        $url = $this->getViewHelper('Url');
        return $url(
            'admin/default',
            ['controller' => 'item', 'action' => 'browse'],
            ['query' => ['zotero_import_id' => $this->id()]]
        );
    }

    /**
     * Get the import's status, from its import and undo jobs.
     *
     * An undo, once started, decides the status.
     *
     * @return string One of importing, stopping, imported, stopped, failed,
     *   undoing, undo_stopping, undone, undo_stopped, undo_failed, or unknown
     */
    public function status()
    {
        $undoJob = $this->undoJob();
        if ($undoJob) {
            $statuses = [
                'completed' => 'undone',
                'stopped' => 'undo_stopped',
                'error' => 'undo_failed',
                'stopping' => 'undo_stopping',
            ];
            return $statuses[$undoJob->status()] ?? 'undoing';
        }
        $job = $this->job();
        if (!$job) {
            return 'unknown';
        }
        $statuses = [
            'completed' => 'imported',
            'stopped' => 'stopped',
            'error' => 'failed',
            'stopping' => 'stopping',
        ];
        return $statuses[$job->status()] ?? 'importing';
    }

    /**
     * Get the label of the import's status, untranslated.
     *
     * @return string
     */
    public function statusLabel()
    {
        return $this->statusLabels[$this->status()];
    }

    /**
     * Check whether the import can be undone: its job has ended, and no undo
     * is running or done.
     *
     * @return bool
     */
    public function canUndo()
    {
        $job = $this->job();
        $undoJob = $this->undoJob();
        return $job
            && in_array($job->status(), ['completed', 'stopped', 'error'])
            && (!$undoJob || in_array($undoJob->status(), ['stopped', 'error']));
    }

    /**
     * Get the number of files this import added to its items.
     *
     * Counts only files whose source is a Zotero URL, so files added to the
     * items later aren't counted.
     *
     * @return int
     */
    public function importMediaCount()
    {
        return (int) $this->getServiceLocator()->get('Omeka\EntityManager')
            ->createQuery('SELECT COUNT(m.id)
                FROM Omeka\Entity\Media m
                JOIN ZoteroImport\Entity\ZoteroImportItem zii WITH zii.item = m.item
                WHERE zii.import = :import
                AND m.source LIKE :zoteroUrl')
            ->setParameter('import', $this->resource)
            ->setParameter('zoteroUrl', Client::BASE_URL . '/%')
            ->getSingleScalarResult();
    }

    /**
     * Get the item set the items were imported into.
     *
     * @return \Omeka\Api\Representation\ItemSetRepresentation|null Null if
     *   it no longer exists, or the current user can't see it
     */
    public function itemSet()
    {
        $itemSetId = $this->jobArg('itemSet');
        if (!$itemSetId) {
            return null;
        }
        $itemSets = $this->getServiceLocator()->get('Omeka\ApiManager')
            ->search('item_sets', ['id' => $itemSetId])->getContent();
        return $itemSets ? $itemSets[0] : null;
    }

    /**
     * Get the key of the Zotero collection imported, if any.
     *
     * @return string|null
     */
    public function collectionKey()
    {
        return $this->jobArg('collectionKey');
    }

    /**
     * Get the zotero.org URL of the collection imported, if any.
     *
     * @return string|null
     */
    public function collectionUrl()
    {
        $collectionKey = $this->collectionKey();
        if (!$collectionKey) {
            return null;
        }
        return sprintf('%s/collections/%s', $this->libraryUrl(), rawurlencode($collectionKey));
    }

    /**
     * Get the "Added after" date the import was limited to, if any.
     *
     * @return \DateTime|null
     */
    public function addedAfter()
    {
        $timestamp = $this->jobArg('timestamp');
        if (!$timestamp) {
            return null;
        }
        return new \DateTime('@' . $timestamp);
    }

    /**
     * Check whether the import was asked to import files.
     *
     * @return bool
     */
    public function importsFiles()
    {
        return (bool) $this->jobArg('importFiles');
    }

    /**
     * Get one of the import job's arguments.
     *
     * Protected, like the job's own getArg(), so the API key stays inside.
     *
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    protected function jobArg($name, $default = null)
    {
        $job = $this->job();
        $args = $job ? $job->args() : null;
        return $args[$name] ?? $default;
    }
}
