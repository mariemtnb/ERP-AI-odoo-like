<?php

namespace App\Support;

use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Extracting\Strategies\Strategy;

/**
 * API docs (Scribe): an endpoint without its own @group annotation is filed
 * under the first segment of its path, so /api/v1/einvoices/{id}/send lands in
 * "einvoices" instead of one 400-entry list.
 */
class ScribeGroupByPath extends Strategy
{
    public function __invoke(ExtractedEndpointData $endpointData, array $settings = []): ?array
    {
        if ($endpointData->metadata->groupName && $endpointData->metadata->groupName !== config('scribe.groups.default')) {
            return null;
        }
        $segments = explode('/', preg_replace('#^api/v\d+/#', '', $endpointData->uri));
        $first = $segments[0] === 'admin' && isset($segments[1]) ? 'admin/'.$segments[1] : $segments[0];

        return ['groupName' => $first];
    }
}
