<?php

namespace DigitalSourceType;

use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Api\Representation\PropertyRepresentation;
use Omeka\Entity\Media;

/**
 * Turns the source type of a picture into values of a media item.
 */
final class Describer
{
    public const PROPERTY_SETTING = 'digital_source_type_property';

    private readonly ?PropertyRepresentation $property;

    private readonly ?PropertyRepresentation $source;

    public function __construct(ServiceLocatorInterface $services)
    {
        $api = $services->get('Omeka\ApiManager');
        $find = fn (array $query) => $api->search('properties', $query)->getContent()[0] ?? null;
        $id = (int) $services->get('Omeka\Settings')->get(self::PROPERTY_SETTING);
        $this->property = $id ? $find(['id' => $id]) : null;
        $this->source = $find(['term' => 'dcterms:source']);
    }

    /** The property that is written to, or null when none is chosen or it was deleted. */
    public function propertyId(): ?int
    {
        return $this->property?->id();
    }

    /** Whether there is a property to write to, and nobody filled it in yet. */
    public function canDescribe(Media $media): bool
    {
        $filled = $media->getValues()->exists(
            fn ($key, $value) => $value->getProperty()->getId() === $this->propertyId()
        );

        return $this->property && !$filled;
    }

    /**
     * The term as a link with its name, and as a note on it where in the file it was found.
     *
     * @return array<string, list<array<string, mixed>>> in the form that the API takes
     */
    public function values(SourceType $type): array
    {
        $value = [
            'type' => 'uri',
            'property_id' => $this->property->id(),
            '@id' => $type->uri(),
            'o:label' => $type->name(),
        ];
        if ($this->source) {
            $value['@annotation'] = ['dcterms:source' => [[
                'type' => 'literal',
                'property_id' => $this->source->id(),
                '@value' => $type->foundIn,
            ]]];
        }

        return [$this->property->term() => [$value]];
    }
}
