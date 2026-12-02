<?php
namespace ZoteroImport\Service\Zotero;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use ZoteroImport\Zotero\ClientFactory;

class ClientFactoryFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        // Omeka\HttpClient is non-shared, so each call returns a new HTTP
        // client. Not Omeka\HttpClientNoPrivate, which Omeka 4.0–4.2 lack.
        return new ClientFactory(function () use ($services) {
            return $services->get('Omeka\HttpClient');
        });
    }
}
