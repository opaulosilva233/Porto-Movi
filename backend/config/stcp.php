<?php

declare(strict_types=1);

return [
    'gtfs_url' => env('STCP_GTFS_URL'),
    'gtfs_dataset_api_url' => env(
        'STCP_GTFS_DATASET_API_URL',
        'https://dadosabertos.cm-porto.pt/api/3/action/package_show?id=71490e40-9e19-11f1-84ed-6abdb6d5cf34',
    ),
];
