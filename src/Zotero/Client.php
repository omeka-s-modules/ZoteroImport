<?php
namespace ZoteroImport\Zotero;

use Laminas\Http\Client\Exception\RuntimeException as NetworkException;
use Laminas\Http\Exception\ExceptionInterface as HttpException;
use Laminas\Http\Header\HeaderInterface;
use Laminas\Http\Response;
use Laminas\Uri\Exception\ExceptionInterface as UriException;
use Laminas\Uri\Http as HttpUri;
use ZoteroImport\Zotero\Exception\RequestException;

/**
 * A client for the Zotero Web API.
 *
 * Built by ClientFactory with an API key and a request policy, none of which
 * change afterwards. Each request names its library. The key goes in a
 * header, and only to the Zotero Web API, also when Zotero redirects. See
 * request() and sendOnce().
 */
class Client
{
    /**
     * Zotero Web API base URL.
     */
    const BASE_URL = 'https://api.zotero.org';

    /**
     * The most redirects to follow for one request.
     */
    const MAX_REDIRECTS = 3;

    /**
     * The longest Retry-After, in seconds, to wait for before trying again.
     */
    const MAX_RETRY_AFTER = 120;

    /**
     * @var \Closure Returns a new Laminas\Http\Client
     */
    protected $httpClientFactory;

    /**
     * @var string|null
     */
    protected $apiKey;

    /**
     * @var int|null Seconds to wait for Zotero, or null for the site's setting
     */
    protected $timeout;

    /**
     * @var int How many times to try a request that fails with a network
     *   error, or that Zotero asks to retry later. See sendOnce().
     */
    protected $attempts;

    /**
     * Use ClientFactory::build() rather than this.
     *
     * @param \Closure $httpClientFactory Returns a new Laminas\Http\Client
     * @param string|null $apiKey
     * @param int|null $timeout
     * @param int $attempts
     */
    public function __construct(\Closure $httpClientFactory,
        #[\SensitiveParameter]
        $apiKey = null,
        $timeout = null,
        $attempts = 1
    ) {
        $this->httpClientFactory = $httpClientFactory;
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
        $this->attempts = $attempts;
    }

    /**
     * Get the Zotero URL of an item's file.
     *
     * @param Library $library
     * @param string $itemKey
     * @return string
     * @throws \InvalidArgumentException For an invalid item key
     */
    public static function itemFileUrl(Library $library, $itemKey)
    {
        return sprintf('%s%s/items/%s/file', self::BASE_URL, $library->getPath(),
            self::checkKey($itemKey));
    }

    /**
     * Get the user ID and access of the API key.
     *
     * @return array
     * @throws RequestException
     */
    public function getCurrentKey()
    {
        if (!$this->apiKey) {
            throw new \LogicException('The client has no API key to check');
        }
        $url = self::BASE_URL . '/keys/current';
        $response = $this->request($url);
        $key = json_decode($response->getBody(), true);
        if (!is_array($key)) {
            throw new RequestException(sprintf(
                'Requested %s, expected JSON', $url
            ), $response->getStatusCode());
        }
        return $key;
    }

    /**
     * Get items in a library.
     *
     * @param Library $library
     * @param array $params Query parameters
     * @return Response A successful response
     * @throws RequestException
     */
    public function getItems(Library $library, array $params = [])
    {
        return $this->request($this->libraryUrl($library, '/items', $params));
    }

    /**
     * Get items in a collection.
     *
     * @param Library $library
     * @param string $collectionKey
     * @param array $params Query parameters
     * @return Response A successful response
     * @throws RequestException
     */
    public function getCollectionItems(Library $library, $collectionKey, array $params = [])
    {
        $path = sprintf('/collections/%s/items', self::checkKey($collectionKey));
        return $this->request($this->libraryUrl($library, $path, $params));
    }

    /**
     * Get the URL where Zotero stores an item's file.
     *
     * Zotero answers a file request with a redirect to a full, temporary
     * storage URL, usually on Amazon S3. This doesn't follow it, so the API
     * key goes to Zotero only.
     *
     * @param Library $library
     * @param string $itemKey
     * @return string
     * @throws RequestException
     */
    public function getFileStorageUrl(Library $library, $itemKey)
    {
        $url = self::itemFileUrl($library, $itemKey);
        $response = $this->sendOnce($url);
        $location = $this->getLocation($response);
        if (null === $location) {
            throw new RequestException(sprintf(
                'Requested %s, expected a redirect, got "%s"', $url, $response->renderStatusLine()
            ), $response->getStatusCode());
        }
        if ('https' !== strtolower((string) parse_url($location, PHP_URL_SCHEME))) {
            throw new RequestException(sprintf(
                'Requested %s, expected a redirect to an https URL', $url
            ), $response->getStatusCode());
        }
        return $location;
    }

    /**
     * Send a GET request to the Zotero Web API, following its redirects.
     *
     * The HTTP client would drop the headers on some redirects and keep them,
     * whatever the host, on others. So this follows redirects itself, and
     * only within the Zotero Web API.
     *
     * @param string $url
     * @return Response A successful response
     * @throws RequestException
     */
    protected function request($url)
    {
        $redirects = 0;
        while (true) {
            $response = $this->sendOnce($url);
            $location = $this->getLocation($response);
            if (null === $location) {
                break;
            }
            $redirects++;
            if ($redirects > self::MAX_REDIRECTS) {
                throw new RequestException(sprintf(
                    'Requested %s, too many redirects', $url
                ), $response->getStatusCode());
            }
            // Zotero may redirect to a path on its own host. Resolving adds the
            // default port, which normalizing removes.
            try {
                $location = (new HttpUri($location))->resolve($url)->normalize()->toString();
            } catch (UriException $e) {
                throw new RequestException(sprintf(
                    'Requested %s, got an invalid redirect', $url
                ), $response->getStatusCode(), $e);
            }
            if (!$this->isZoteroApiUrl($location)) {
                throw new RequestException(sprintf(
                    'Requested %s, redirected away from the Zotero Web API', $url
                ), $response->getStatusCode());
            }
            $url = $location;
        }
        if (!$response->isSuccess()) {
            throw new RequestException(sprintf(
                'Requested %s, got "%s"', $url, $response->renderStatusLine()
            ), $response->getStatusCode());
        }
        return $response;
    }

    /**
     * Send one GET request to the Zotero Web API, without following redirects.
     *
     * Uses a new HTTP client for every attempt: a Laminas client keeps the
     * cookies a response sets and its last request, API key included.
     * Tries again, up to the client's attempts:
     *
     * + after a network failure, such as a refused connection, a timeout or
     *   an empty response, waiting a second longer each time;
     * + after a 429 or 503 that asks to retry later with Retry-After, once
     *   that wait is over. Zotero rate-limits clients this way.
     *
     * Any other HTTP error, such as a malformed response or an error in the
     * HTTP client's settings, isn't retried.
     *
     * @param string $url
     * @return Response The last response, possibly a 429 or 503
     * @throws RequestException When every attempt fails with a network error,
     *   or on any other HTTP error
     */
    protected function sendOnce($url)
    {
        if (!$this->isZoteroApiUrl($url)) {
            throw new \LogicException('The client only sends requests to the Zotero Web API');
        }
        $headers = ['Zotero-API-Version' => '3'];
        if ($this->apiKey) {
            $headers['Authorization'] = sprintf('Bearer %s', $this->apiKey);
        }
        $options = ['maxredirects' => 0];
        if (null !== $this->timeout) {
            $options['timeout'] = $this->timeout;
        }

        for ($attempt = 1; ; $attempt++) {
            $httpClient = ($this->httpClientFactory)();
            $httpClient->setOptions($options);
            $httpClient->setHeaders($headers);
            $httpClient->setUri($url);
            try {
                $response = $httpClient->send();
            } catch (NetworkException $e) {
                if ($attempt >= $this->attempts) {
                    throw new RequestException(sprintf(
                        'Requested %s, got no response: %s', $url, $e->getMessage()
                    ), 0, $e);
                }
                // A brief network glitch may have passed by then.
                $this->wait($attempt);
                continue;
            } catch (HttpException $e) {
                throw new RequestException(sprintf(
                    'Requested %s, failed: %s', $url, $e->getMessage()
                ), 0, $e);
            }
            $retryAfter = $this->getRetryAfter($response);
            if (null === $retryAfter || $attempt >= $this->attempts) {
                return $response;
            }
            $this->wait($retryAfter);
        }
    }

    /**
     * Get how long Zotero asks the client to wait before trying again.
     *
     * @param Response $response
     * @return int|null Seconds, or null if the response isn't a 429 or 503
     *   with a Retry-After of at most MAX_RETRY_AFTER seconds
     */
    protected function getRetryAfter(Response $response)
    {
        if (!in_array($response->getStatusCode(), [429, 503], true)) {
            return null;
        }
        $retryAfterHeader = $response->getHeaders()->get('Retry-After');
        if (!$retryAfterHeader instanceof HeaderInterface) {
            return null;
        }
        // Zotero sends seconds. A date, or a wait longer than the limit,
        // isn't worth holding the import for.
        $retryAfter = trim($retryAfterHeader->getFieldValue());
        if (!ctype_digit($retryAfter) || self::MAX_RETRY_AFTER < (int) $retryAfter) {
            return null;
        }
        return (int) $retryAfter;
    }

    /**
     * Wait before trying a request again.
     *
     * @param int $seconds
     */
    protected function wait($seconds)
    {
        sleep($seconds);
    }

    /**
     * Get where a redirect points.
     *
     * @param Response $response
     * @return string|null Null if the response isn't a redirect with one
     *   Location header
     */
    protected function getLocation(Response $response)
    {
        if (!$response->isRedirect()) {
            return null;
        }
        $locationHeader = $response->getHeaders()->get('Location');
        if (!$locationHeader instanceof HeaderInterface) {
            return null;
        }
        return trim($locationHeader->getFieldValue());
    }

    /**
     * Check whether a URL is on the Zotero Web API.
     *
     * Compares the scheme, host, port, and user rather than the start of the
     * string: a resolved redirect such as https://api.zotero.org:443/users/1
     * counts, and https://api.zotero.org.example.com/ and
     * https://api.zotero.org@example.com/ don't.
     *
     * @param string $url
     * @return bool
     */
    protected function isZoteroApiUrl($url)
    {
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host']) || isset($parts['user'])) {
            return false;
        }
        if (isset($parts['port']) && 443 !== $parts['port']) {
            return false;
        }
        return 'https' === strtolower($parts['scheme'])
            && parse_url(self::BASE_URL, PHP_URL_HOST) === strtolower($parts['host']);
    }

    /**
     * Build a URL in a library.
     *
     * @param Library $library
     * @param string $path
     * @param array $params Query parameters
     * @return string
     * @throws \InvalidArgumentException For a "key" parameter
     */
    protected function libraryUrl(Library $library, $path, array $params = [])
    {
        if (array_key_exists('key', $params)) {
            throw new \InvalidArgumentException('The API key goes in a header, not in the URL');
        }
        $url = self::BASE_URL . $library->getPath() . $path;
        if ($params) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /**
     * Check a collection or item key, which goes into a URL path.
     *
     * @param string $key Letters and digits, such as "JC5IP45K", or an old
     *   numeric collection ID
     * @return string
     * @throws \InvalidArgumentException
     */
    protected static function checkKey($key)
    {
        if (!preg_match('/^[A-Za-z0-9]+$/', (string) $key)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid Zotero collection or item key: "%s"', $key
            ));
        }
        return $key;
    }
}
