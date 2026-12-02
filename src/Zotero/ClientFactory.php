<?php
namespace ZoteroImport\Zotero;

/**
 * Build Zotero Web API clients.
 *
 * A service, as Omeka\File\TempFileFactory is for temp files. It gives each
 * client a way to get a new HTTP client for every request.
 */
class ClientFactory
{
    /**
     * @var \Closure Returns a new Laminas\Http\Client
     */
    protected $httpClientFactory;

    /**
     * @param \Closure $httpClientFactory Returns a new Laminas\Http\Client
     */
    public function __construct(\Closure $httpClientFactory)
    {
        $this->httpClientFactory = $httpClientFactory;
    }

    /**
     * Build a client.
     *
     * Options:
     *
     * + timeout: Seconds to wait for Zotero. Default: the site's setting.
     * + attempts: How many times to try a request that fails with a network
     *   error, or that Zotero asks to retry later with Retry-After. Default: 1,
     *   which never waits.
     *
     * @param string|null $apiKey
     * @param array $options
     * @return Client
     * @throws \InvalidArgumentException For an unknown option
     */
    public function build(
        #[\SensitiveParameter]
        $apiKey = null,
        array $options = []
    ) {
        $unknownOptions = array_diff(array_keys($options), ['timeout', 'attempts']);
        if ($unknownOptions) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown Zotero client option: %s', implode(', ', $unknownOptions)
            ));
        }
        return new Client(
            $this->httpClientFactory,
            $apiKey,
            $options['timeout'] ?? null,
            $options['attempts'] ?? 1
        );
    }
}
