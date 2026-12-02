<?php
namespace ZoteroImport\Media\Ingester;

use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\Uri\Http as HttpUri;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Request;
use Omeka\Entity\Media;
use Omeka\File\Downloader;
use Omeka\Media\Ingester\IngesterInterface;
use Omeka\Stdlib\ErrorStore;
use Omeka\Stdlib\Message;
use ZoteroImport\Zotero\Url;

/**
 * Ingest a file from the Zotero Web API.
 *
 * Zotero rejects API keys passed in the "key" query parameter of file
 * requests, and Omeka's URL ingester can't send headers. So this ingester asks
 * Zotero, with the key in a header, where the file is stored, then downloads
 * it from there with Omeka's Downloader.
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
     * @var ServiceLocatorInterface
     */
    protected $services;

    /**
     * @var Downloader
     */
    protected $downloader;

    /**
     * @param ServiceLocatorInterface $services
     * @param Downloader $downloader
     */
    public function __construct(ServiceLocatorInterface $services, Downloader $downloader)
    {
        $this->services = $services;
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
     * Accepts the following non-prefixed keys:
     *
     * + ingest_url: (required) The Zotero Web API URL of the file.
     * + zotero_api_key: (required) A Zotero API key that can read the file.
     *   It is not saved.
     *
     * {@inheritDoc}
     */
    public function ingest(Media $media, Request $request, ErrorStore $errorStore)
    {
        $data = $request->getContent();
        // Send the API key to the Zotero Web API only. The trailing slash rules
        // out other hosts and ports, such as https://api.zotero.org.example.com.
        if (!isset($data['ingest_url'], $data['zotero_api_key'])
            || 0 !== strpos($data['ingest_url'], Url::BASE . '/')
        ) {
            $errorStore->addError('ingest_url', 'Invalid Zotero file URL or missing API key');
            return;
        }
        $uri = new HttpUri($data['ingest_url']);

        // Pass the key inside an array so a logged stack trace can't show it.
        $storageUri = $this->getStorageUri($uri, [
            'Zotero-API-Version' => '3',
            'Authorization' => sprintf('Bearer %s', $data['zotero_api_key']),
        ], $errorStore);
        if (!$storageUri) {
            return;
        }

        $tempFile = $this->downloader->download($storageUri, $errorStore);
        if (!$tempFile) {
            return;
        }
        // Name the file after the Zotero URL; see the class docblock.
        $tempFile->setSourceName($uri->getPath());
        if (!array_key_exists('o:source', $data)) {
            $media->setSource($uri);
        }
        $tempFile->mediaIngestFile($media, $request, $errorStore);
    }

    /**
     * Ask Zotero where a file is stored.
     *
     * Zotero answers a file request with a redirect to a full, temporary
     * storage URL, usually on Amazon S3. This doesn't follow the redirect, so
     * the API key goes to Zotero only.
     *
     * @param HttpUri $uri The Zotero file URI
     * @param array $zoteroHeaders
     * @param ErrorStore $errorStore
     * @return HttpUri|false False on error
     */
    protected function getStorageUri(HttpUri $uri, array $zoteroHeaders, ErrorStore $errorStore)
    {
        // Not Omeka\HttpClientNoPrivate, which Omeka 4.0–4.2 lack. The URL is
        // already limited to the Zotero Web API.
        $client = $this->services->get('Omeka\HttpClient');
        $client->setOptions(['maxredirects' => 0]);
        $client->getRequest()->getHeaders()->addHeaders($zoteroHeaders);
        $client->setUri($uri);

        // Attempt three requests before giving up, like Omeka's Downloader.
        $attempt = 0;
        while (true) {
            try {
                $response = $client->send();
                break;
            } catch (\Exception $e) {
                if (++$attempt === 3) {
                    $errorStore->addError('download', new Message(
                        'Error downloading %1$s: %2$s', // @translate
                        (string) $uri, $e->getMessage()
                    ));
                    return false;
                }
            }
        }

        $locationHeader = $response->getHeaders()->get('Location');
        if (!$response->isRedirect() || !$locationHeader) {
            $errorStore->addError('download', new Message(
                'Error downloading %1$s: expected a redirect, got %2$s %3$s', // @translate
                (string) $uri, $response->getStatusCode(), $response->getReasonPhrase()
            ));
            return false;
        }

        $storageUrl = trim($locationHeader->getFieldValue());
        return new HttpUri($storageUrl);
    }

    public function form(PhpRenderer $view, array $options = [])
    {
        // Not offered in the admin media menu. See Module::attachListeners().
        return '';
    }
}
