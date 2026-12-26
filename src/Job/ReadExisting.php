<?php

namespace DigitalSourceType\Job;

use DigitalSourceType\Describer;
use DigitalSourceType\SourceType;
use Omeka\File\Store\Local;
use Omeka\Job\AbstractJob;

/**
 * Reads the pictures that were there before the module, once.
 */
class ReadExisting extends AbstractJob
{
    public function perform()
    {
        $services = $this->getServiceLocator();
        $logger = $services->get('Omeka\Logger');
        $store = $services->get('Omeka\File\Store');
        $describer = new Describer($services);
        if (!$describer->propertyId()) {
            $logger->err('No property is chosen on the page of the module.'); // @translate
            return;
        }
        if (!$store instanceof Local) {
            $logger->err('The original files are not kept on this server, so they cannot be read here.'); // @translate
            return;
        }

        $pictures = $services->get('Omeka\Connection')->fetchAllAssociative(
            "SELECT m.id, CONCAT_WS('.', m.storage_id, m.extension) AS filename FROM media m
            WHERE m.has_original = 1 AND m.media_type LIKE 'image/%'
            AND NOT EXISTS (SELECT 1 FROM value v WHERE v.resource_id = m.id AND v.property_id = ?)
            ORDER BY m.id",
            [$describer->propertyId()]
        );

        $read = $described = 0;
        foreach (array_chunk($pictures, 100) as $some) {
            if ($this->shouldStop()) {
                $logger->warn('Stopped before the end.'); // @translate
                break;
            }

            // Pictures with the same answer are written in one step.
            $types = $media = [];
            foreach ($some as $picture) {
                $read++;
                $type = SourceType::read($store->getLocalPath("original/$picture[filename]"));
                if ($type) {
                    $described++;
                    $types["$type->term $type->foundIn"] = $type;
                    $media["$type->term $type->foundIn"][] = $picture['id'];
                }
            }
            foreach ($types as $answer => $type) {
                $services->get('Omeka\ApiManager')->batchUpdate('media', $media[$answer], $describer->values($type), [
                    'collectionAction' => 'append',
                    'continueOnError' => true,
                ]);
            }
        }
        $logger->info(sprintf('%d pictures read, %d of them say how they were made.', $read, $described)); // @translate
    }
}
