<?php

return [
    'base_url' => 'https://openrouter.ai/api/v1',
    'api_key' => env('OPENROUTER_API_KEY'),

    'models' => [
        'inclusionai/ling-3.2-flash:free',
        'baidu/ernie-5.5-flash-preview:free',
        'liquid/lfm-3-1.7b:free',
        'particle-ai/particle-1:free',
        'recursive/flint-v1.0:free',
    ],
];
