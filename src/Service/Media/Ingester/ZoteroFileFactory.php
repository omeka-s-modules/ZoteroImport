<?php
namespace ZoteroImport\Service\Media\Ingester;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use ZoteroImport\Media\Ingester\ZoteroFile;
use ZoteroImport\Zotero\ClientFactory;

class ZoteroFileFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new ZoteroFile(
            $services->get(ClientFactory::class),
            $services->get('Omeka\File\Downloader')
        );
    }
}
