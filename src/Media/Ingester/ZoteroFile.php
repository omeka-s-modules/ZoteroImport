<?php
namespace ZoteroImport\Media\Ingester;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Request;
use Omeka\Entity\Media;
use Omeka\File\Downloader;
use Omeka\Media\Ingester\IngesterInterface;
use Omeka\Stdlib\ErrorStore;
use Omeka\Stdlib\Message;
use ZoteroImport\Zotero\Client;
use ZoteroImport\Zotero\ClientFactory;
use ZoteroImport\Zotero\Exception\RequestException;
use ZoteroImport\Zotero\Library;

/**
 * Ingest a file from the Zotero Web API.
 *
 * Zotero rejects API keys passed in the "key" query parameter of file
 * requests, and Omeka's URL ingester can't send headers. So this ingester asks
 * Zotero, through the module's Client, where the file is stored, then
 * downloads it from there with Omeka's Downloader.
 *
 * It stores the file itself, named after the Zotero URL, instead of handing
 * the storage URL to Omeka's URL ingester. Omeka takes a file's extension from
 * its name, and some storage URLs end in the original filename: one ending in
 * "Smith - Vol. 3" would get the extension "%203", and Omeka would reject the
 * file and its item.
 */
class ZoteroFile implements IngesterInterface
{
    /**
     * @var ClientFactory
     */
    protected $clientFactory;

    /**
     * @var Downloader
     */
    protected $downloader;

    /**
     * @param ClientFactory $clientFactory
     * @param Downloader $downloader
     */
    public function __construct(ClientFactory $clientFactory, Downloader $downloader)
    {
        $this->clientFactory = $clientFactory;
        $this->downloader = $downloader;
    }

    public function getLabel()
    {
        return 'Zotero file'; // @translate
    }

    public function getRenderer()
    {
        return 'file';
    }

    /**
     * Ingest a file from the Zotero Web API.
     *
     * Accepts the following non-prefixed keys, all required:
     *
     * + zotero_library_type: "user" or "group"
     * + zotero_library_id: The library's numeric ID
     * + zotero_item_key: The key of the attachment item that has the file
     * + zotero_api_key: A Zotero API key that can read the file. It is not
     *   saved.
     *
     * {@inheritDoc}
     */
    public function ingest(Media $media, Request $request, ErrorStore $errorStore)
    {
        $data = $request->getContent();
        if (!isset($data['zotero_library_type'], $data['zotero_library_id'],
            $data['zotero_item_key'], $data['zotero_api_key'])
        ) {
            $errorStore->addError('error', 'Missing Zotero library, item key, or API key');
            return;
        }
        try {
            $library = new Library($data['zotero_library_type'], $data['zotero_library_id']);
            $fileUrl = Client::itemFileUrl($library, $data['zotero_item_key']);
        } catch (\InvalidArgumentException $e) {
            $errorStore->addError('error', $e->getMessage());
            return;
        }

        $client = $this->clientFactory->build($data['zotero_api_key'], ['attempts' => 3]);
        try {
            $storageUrl = $client->getFileStorageUrl($library, $data['zotero_item_key']);
        } catch (RequestException $e) {
            $errorStore->addError('download', new Message(
                'Error downloading a Zotero file: %s', // @translate
                $e->getMessage()
            ));
            return;
        }

        $tempFile = $this->downloader->download($storageUrl, $errorStore);
        if (!$tempFile) {
            return;
        }
        // Name the file after the Zotero URL; see the class docblock.
        $tempFile->setSourceName(parse_url($fileUrl, PHP_URL_PATH));
        if (!array_key_exists('o:source', $data)) {
            $media->setSource($fileUrl);
        }
        $tempFile->mediaIngestFile($media, $request, $errorStore);
    }

    public function form(PhpRenderer $view, array $options = [])
    {
        // Not offered in the admin media menu. See Module::attachListeners().
        return '';
    }
}
