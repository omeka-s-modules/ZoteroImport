<?php
namespace ZoteroImport\Service\Media\Ingester;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use ZoteroImport\Media\Ingester\ZoteroFile;

class ZoteroFileFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        // Pass the service locator because the HTTP client service is
        // non-shared and must be reinstantiated for every request.
        return new ZoteroFile(
            $services,
            $services->get('Omeka\File\Downloader')
        );
    }
}
