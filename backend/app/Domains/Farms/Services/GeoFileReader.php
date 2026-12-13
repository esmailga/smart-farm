<?php

namespace App\Domains\Farms\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads features from GeoJSON, KML and KMZ files (e.g. exported from Google Earth
 * or a GPS app) into plain GeoJSON arrays.
 */
class GeoFileReader
{
    public const EXTENSIONS = ['geojson', 'json', 'kml', 'kmz'];

    /** @return list<array{geometry: array<string, mixed>, properties: array<string, mixed>}> */
    public function read(UploadedFile $file, string $field = 'file'): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $features = match ($extension) {
            'geojson', 'json' => $this->fromGeoJson((string) file_get_contents($file->getRealPath()), $field),
            'kml' => $this->fromKml((string) file_get_contents($file->getRealPath()), $field),
            'kmz' => $this->fromKml($this->kmlFromKmz($file->getRealPath(), $field), $field),
            default => throw ValidationException::withMessages([$field => __('messages.import_unsupported_file')]),
        };

        if ($features === []) {
            throw ValidationException::withMessages([$field => __('messages.import_no_features')]);
        }

        return $features;
    }

    /** @return list<array{geometry: array<string, mixed>, properties: array<string, mixed>}> */
    public function fromGeoJson(string $content, string $field = 'file'): array
    {
        $data = json_decode($this->stripBom($content), true);
        if (! is_array($data) || ! isset($data['type'])) {
            throw ValidationException::withMessages([$field => __('messages.import_unreadable')]);
        }

        $features = match ($data['type']) {
            'FeatureCollection' => is_array($data['features'] ?? null) ? $data['features'] : [],
            'Feature' => [$data],
            default => [['type' => 'Feature', 'geometry' => $data, 'properties' => []]],
        };

        $out = [];
        foreach ($features as $feature) {
            $geometry = is_array($feature['geometry'] ?? null) ? $feature['geometry'] : null;
            if ($geometry === null) {
                continue;
            }
            $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
            foreach ($this->explode($geometry) as $part) {
                $out[] = ['geometry' => $part, 'properties' => $properties];
            }
        }

        return $out;
    }

    /** @return list<array{geometry: array<string, mixed>, properties: array<string, mixed>}> */
    public function fromKml(string $content, string $field = 'file'): array
    {
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch anything over the network while parsing.
        $xml = simplexml_load_string($this->stripBom($content), SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw ValidationException::withMessages([$field => __('messages.import_unreadable')]);
        }

        $out = [];
        foreach ($xml->xpath('//*[local-name()="Placemark"]') ?: [] as $placemark) {
            $properties = ['name' => trim((string) ($placemark->xpath('./*[local-name()="name"]')[0] ?? ''))];
            foreach ($placemark->xpath('.//*[local-name()="Data"]') ?: [] as $data) {
                $properties[(string) $data['name']] = trim((string) ($data->xpath('./*[local-name()="value"]')[0] ?? ''));
            }
            foreach ($placemark->xpath('.//*[local-name()="SimpleData"]') ?: [] as $data) {
                $properties[(string) $data['name']] = trim((string) $data);
            }

            foreach ($placemark->xpath('.//*[local-name()="Point" or local-name()="LineString" or local-name()="Polygon"]') ?: [] as $node) {
                $geometry = $this->kmlGeometry($node);
                if ($geometry !== null) {
                    $out[] = ['geometry' => $geometry, 'properties' => array_filter($properties, fn ($v) => $v !== '')];
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function kmlGeometry(SimpleXMLElement $node): ?array
    {
        $coordinates = fn (?SimpleXMLElement $el): array => $el === null ? [] : array_values(array_filter(array_map(
            function (string $tuple): ?array {
                $parts = explode(',', $tuple);

                return count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])
                    ? [(float) $parts[0], (float) $parts[1]] : null;
            },
            preg_split('/\s+/', trim((string) $el)) ?: [],
        )));

        $first = fn (string $path): ?SimpleXMLElement => $node->xpath($path)[0] ?? null;

        return match ($node->getName()) {
            'Point' => ($c = $coordinates($first('./*[local-name()="coordinates"]'))) ? ['type' => 'Point', 'coordinates' => $c[0]] : null,
            'LineString' => ['type' => 'LineString', 'coordinates' => $coordinates($first('./*[local-name()="coordinates"]'))],
            'Polygon' => ['type' => 'Polygon', 'coordinates' => [
                $coordinates($first('./*[local-name()="outerBoundaryIs"]//*[local-name()="coordinates"]')),
                ...array_map(
                    fn (SimpleXMLElement $c) => $coordinates($c),
                    $node->xpath('./*[local-name()="innerBoundaryIs"]//*[local-name()="coordinates"]') ?: [],
                ),
            ]],
            default => null,
        };
    }

    private function kmlFromKmz(string $path, string $field): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages([$field => __('messages.import_unreadable')]);
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $stat = $zip->statIndex($i);
                // Guard against zip bombs: a farm KML is far below 20 MB.
                if (str_ends_with(strtolower($name), '.kml') && ($stat['size'] ?? 0) < 20 * 1024 * 1024) {
                    return (string) $zip->getFromIndex($i);
                }
            }
        } finally {
            $zip->close();
        }

        throw ValidationException::withMessages([$field => __('messages.import_no_features')]);
    }

    /**
     * Multi-geometries become one feature per part.
     *
     * @param  array<string, mixed>  $geometry
     * @return list<array<string, mixed>>
     */
    private function explode(array $geometry): array
    {
        return match ($geometry['type'] ?? null) {
            'MultiPoint' => array_map(fn ($c) => ['type' => 'Point', 'coordinates' => $c], (array) ($geometry['coordinates'] ?? [])),
            'MultiLineString' => array_map(fn ($c) => ['type' => 'LineString', 'coordinates' => $c], (array) ($geometry['coordinates'] ?? [])),
            'MultiPolygon' => array_map(fn ($c) => ['type' => 'Polygon', 'coordinates' => $c], (array) ($geometry['coordinates'] ?? [])),
            'GeometryCollection' => array_merge(...array_map(fn ($g) => is_array($g) ? $this->explode($g) : [], (array) ($geometry['geometries'] ?? []))),
            default => [$geometry],
        };
    }

    private function stripBom(string $content): string
    {
        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }
}
